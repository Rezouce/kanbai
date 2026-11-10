#!/bin/sh
#
# Back up the PostgreSQL database and the attachment storage directory.
#
# Usage: backup.sh <backup_root>
#
# Environment:
#   DATABASE_URL                  postgresql://user:password@host:port/dbname?...
#   KANBAI_STORAGE_DIR            attachments directory (absolute path)
#   KANBAI_BACKUP_RETENTION_DAYS  days to keep old backups (default 30)
#   KANBAI_PG_CONTAINER           when set, run pg_dump inside this docker container
#   KANBAI_BACKUP_AFTER_DUMP_HOOK shell command run after the dump, before the files are
#                                 copied (test seam to simulate concurrent changes)
#
# Prints the absolute path of the new backup directory as the last stdout line.

set -eu

if [ "$#" -lt 1 ] || [ -z "$1" ]; then
    echo "Usage: $0 <backup_root>" >&2
    exit 2
fi
: "${DATABASE_URL:?DATABASE_URL is not set}"
: "${KANBAI_STORAGE_DIR:?KANBAI_STORAGE_DIR is not set}"

RETENTION_DAYS=${KANBAI_BACKUP_RETENTION_DAYS:-30}
case "$RETENTION_DAYS" in
    '' | *[!0-9]*) echo "Invalid KANBAI_BACKUP_RETENTION_DAYS: $RETENTION_DAYS" >&2; exit 2 ;;
esac

# Parse DATABASE_URL.
rest=${DATABASE_URL#*://}
userinfo=${rest%@*}
hostpart=${rest##*@}
PGUSER_=${userinfo%%:*}
DB_PW=${userinfo#*:}
hostport=${hostpart%%/*}
dbname=${hostpart#*/}
dbname=${dbname%%\?*}
PGHOST_=${hostport%%:*}
case "$hostport" in
    *:*) PGPORT_=${hostport##*:} ;;
    *) PGPORT_=5432 ;;
esac

mkdir -p "$1"
BACKUP_ROOT=$(cd "$1" && pwd)
BACKUP_DIR="$BACKUP_ROOT/$(date -u +%Y%m%dT%H%M%SZ)"
OK=0

cleanup() {
    remove_pgpass
    if [ "$OK" -ne 1 ]; then
        rm -rf "$BACKUP_DIR"
    fi
}
trap cleanup EXIT
trap 'exit 1' INT TERM

mkdir "$BACKUP_DIR"

# The database password never goes on a command line (visible in `ps`) nor in the environment
# of a child process: it is written to a temporary .pgpass file (mode 0600) that the PostgreSQL
# tools read through PGPASSFILE. In container mode the file is created inside the container
# (content sent on stdin, only its path is an argument) and removed after use.
PASS_FILE=
CONTAINER_PASS_FILE=
remove_pgpass() {
    if [ -n "$PASS_FILE" ]; then
        rm -f "$PASS_FILE"
    fi
    if [ -n "$CONTAINER_PASS_FILE" ]; then
        docker exec "$KANBAI_PG_CONTAINER" rm -f "$CONTAINER_PASS_FILE" >/dev/null 2>&1 || true
    fi
}
# .pgpass fields are host:port:database:user:password; "\" and ":" must be escaped.
DB_PW_ESC=$(printf '%s' "$DB_PW" | sed -e 's/[\\:]/\\&/g')
if [ -n "${KANBAI_PG_CONTAINER:-}" ]; then
    CONTAINER_PASS_FILE="/tmp/.kanbai-pgpass.$$"
    printf '*:*:*:%s:%s\n' "$PGUSER_" "$DB_PW_ESC" \
        | docker exec -i "$KANBAI_PG_CONTAINER" sh -c 'umask 077; cat > "$1"' sh "$CONTAINER_PASS_FILE"
else
    PASS_FILE=$(umask 077 && mktemp)
    (umask 077; printf '*:*:*:%s:%s\n' "$PGUSER_" "$DB_PW_ESC" > "$PASS_FILE")
fi
DB_PW=
DB_PW_ESC=

echo "Dumping database $dbname..." >&2
if [ -n "${KANBAI_PG_CONTAINER:-}" ]; then
    docker exec -i -e "PGPASSFILE=$CONTAINER_PASS_FILE" "$KANBAI_PG_CONTAINER" \
        pg_dump -h localhost -U "$PGUSER_" -d "$dbname" \
        --format=custom --no-owner --no-privileges > "$BACKUP_DIR/database.dump"
else
    PGPASSFILE=$PASS_FILE pg_dump -h "$PGHOST_" -p "$PGPORT_" -U "$PGUSER_" -d "$dbname" \
        --format=custom --no-owner --no-privileges > "$BACKUP_DIR/database.dump"
fi

if [ -n "${KANBAI_BACKUP_AFTER_DUMP_HOOK:-}" ]; then
    sh -c "$KANBAI_BACKUP_AFTER_DUMP_HOOK"
fi

echo "Copying files..." >&2
mkdir "$BACKUP_DIR/files"
if [ -d "$KANBAI_STORAGE_DIR" ]; then
    cp -R "$KANBAI_STORAGE_DIR/." "$BACKUP_DIR/files/"
fi

echo "Verifying that every file referenced by the dump was copied..." >&2
DATA_SQL="$BACKUP_DIR/data.sql.tmp"
if [ -n "${KANBAI_PG_CONTAINER:-}" ]; then
    docker exec -i "$KANBAI_PG_CONTAINER" pg_restore --data-only -f - < "$BACKUP_DIR/database.dump" > "$DATA_SQL"
else
    pg_restore --data-only -f - "$BACKUP_DIR/database.dump" > "$DATA_SQL"
fi
# attachment.storage_key is "<2 chars><rest>" stored as <2 chars>/<key>;
# developer.avatar is stored as avatars/<2 chars>/<key>.
REFERENCED=$(awk -F '\t' '
    /^COPY / {
        col = 0
        table = $0; sub(/^COPY /, "", table); sub(/ .*/, "", table); sub(/.*\./, "", table); gsub(/"/, "", table)
        want = (table == "attachment") ? "storage_key" : ((table == "developer") ? "avatar" : "")
        if (want != "") {
            cols = $0; sub(/^[^(]*\(/, "", cols); sub(/\).*$/, "", cols)
            n = split(cols, names, ", ")
            for (i = 1; i <= n; i++) { gsub(/"/, "", names[i]); if (names[i] == want) col = i }
        }
        next
    }
    /^\\\.$/ { col = 0; next }
    col > 0 {
        v = $col
        # Same pattern as AvatarStorage::KEY_PATTERN (^[0-9a-f]{32}$): ignore anything else.
        if (length(v) != 32 || v ~ /[^0-9a-f]/) next
        if (want == "storage_key") print substr(v, 1, 2) "/" v
        else print "avatars/" substr(v, 1, 2) "/" v
    }
' "$DATA_SQL")
rm -f "$DATA_SQL"
MISSING=0
while IFS= read -r f; do
    [ -n "$f" ] || continue
    if [ ! -f "$BACKUP_DIR/files/$f" ]; then
        echo "Inconsistent backup: $f is referenced by the database but missing from the storage" >&2
        MISSING=1
    fi
done <<EOF
$REFERENCED
EOF
if [ "$MISSING" -ne 0 ]; then
    exit 1
fi

echo "Writing manifest..." >&2
(
    cd "$BACKUP_DIR"
    {
        sha256sum database.dump
        find files -type f -exec sha256sum {} +
    } | LC_ALL=C sort -k2 > MANIFEST.sha256
)

echo "Pruning backups older than $RETENTION_DAYS days..." >&2
CUTOFF=$(date -u -d "-$RETENTION_DAYS days" +%Y%m%d)
for entry in "$BACKUP_ROOT"/*; do
    [ -d "$entry" ] || continue
    name=$(basename "$entry")
    case "$name" in
        [0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]T[0-9][0-9][0-9][0-9][0-9][0-9]Z) ;;
        *) continue ;;
    esac
    [ "$entry" = "$BACKUP_DIR" ] && continue
    day=${name%%T*}
    if [ "$day" -lt "$CUTOFF" ]; then
        echo "Removing old backup $name" >&2
        rm -rf "$entry"
    fi
done

OK=1
echo "Backup complete: $BACKUP_DIR" >&2
echo "$BACKUP_DIR"
