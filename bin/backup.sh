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
PGPASSWORD_=${userinfo#*:}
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
    if [ "$OK" -ne 1 ]; then
        rm -rf "$BACKUP_DIR"
    fi
}
trap cleanup EXIT
trap 'exit 1' INT TERM

mkdir "$BACKUP_DIR"

echo "Dumping database $dbname..." >&2
if [ -n "${KANBAI_PG_CONTAINER:-}" ]; then
    docker exec -i -e "PGPASSWORD=$PGPASSWORD_" "$KANBAI_PG_CONTAINER" \
        pg_dump -h localhost -U "$PGUSER_" -d "$dbname" \
        --format=custom --no-owner --no-privileges > "$BACKUP_DIR/database.dump"
else
    PGPASSWORD=$PGPASSWORD_ pg_dump -h "$PGHOST_" -p "$PGPORT_" -U "$PGUSER_" -d "$dbname" \
        --format=custom --no-owner --no-privileges > "$BACKUP_DIR/database.dump"
fi

echo "Copying files..." >&2
mkdir "$BACKUP_DIR/files"
if [ -d "$KANBAI_STORAGE_DIR" ]; then
    cp -R "$KANBAI_STORAGE_DIR/." "$BACKUP_DIR/files/"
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
