#!/bin/sh
#
# Restore a backup created by backup.sh.
#
# Usage: restore.sh <backup_dir> [--force]
#
# Environment:
#   DATABASE_URL           postgresql://user:password@host:port/dbname?... (database must exist
#                          and be empty unless --force)
#   KANBAI_STORAGE_DIR     attachments directory to restore into (must be empty unless --force)
#
# Every check (manifest, empty storage, empty database) runs before anything is written.
#   KANBAI_PG_CONTAINER    when set, run pg_restore inside this docker container

set -eu

if [ "$#" -lt 1 ] || [ -z "$1" ]; then
    echo "Usage: $0 <backup_dir> [--force]" >&2
    exit 2
fi
: "${DATABASE_URL:?DATABASE_URL is not set}"
: "${KANBAI_STORAGE_DIR:?KANBAI_STORAGE_DIR is not set}"

FORCE=0
if [ "${2:-}" = "--force" ]; then
    FORCE=1
fi

BACKUP_DIR=$(cd "$1" && pwd)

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

echo "Verifying backup integrity..." >&2
(cd "$BACKUP_DIR" && sha256sum -c MANIFEST.sha256 >&2) || {
    echo "Backup verification failed, nothing was restored." >&2
    exit 1
}
[ -f "$BACKUP_DIR/database.dump" ] || { echo "database.dump missing" >&2; exit 1; }
# sha256sum -c only checks the files the manifest lists: every file of the backup (database.dump
# and files/**) must be listed, otherwise an added or unlisted file would be restored unchecked.
LISTED=$(sed -e 's/^[0-9a-f]\{64\} [ *]//' "$BACKUP_DIR/MANIFEST.sha256" | LC_ALL=C sort)
PRESENT=$(cd "$BACKUP_DIR" && {
    echo database.dump
    if [ -d files ]; then find files -type f; fi
} | LC_ALL=C sort)
if [ "$LISTED" != "$PRESENT" ]; then
    echo "Backup verification failed: the manifest does not list exactly the files of the backup, nothing was restored." >&2
    exit 1
fi

if [ -d "$KANBAI_STORAGE_DIR" ] && [ -n "$(ls -A "$KANBAI_STORAGE_DIR")" ] && [ "$FORCE" -ne 1 ]; then
    echo "Storage directory $KANBAI_STORAGE_DIR is not empty; use --force to override." >&2
    exit 1
fi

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
trap remove_pgpass EXIT
trap 'exit 1' INT TERM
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

# The target database must be empty (freshly created) unless --force: pg_restore --clean only
# drops the objects of the dump, it would silently overwrite live data and keep extra tables.
COUNT_TABLES="SELECT count(*) FROM pg_tables WHERE schemaname NOT IN ('pg_catalog', 'information_schema')"
if [ -n "${KANBAI_PG_CONTAINER:-}" ]; then
    TABLES=$(docker exec -i -e "PGPASSFILE=$CONTAINER_PASS_FILE" "$KANBAI_PG_CONTAINER" \
        psql -h localhost -U "$PGUSER_" -d "$dbname" --set=ON_ERROR_STOP=1 -At -c "$COUNT_TABLES" </dev/null)
else
    TABLES=$(PGPASSFILE=$PASS_FILE psql -h "$PGHOST_" -p "$PGPORT_" -U "$PGUSER_" -d "$dbname" \
        --set=ON_ERROR_STOP=1 -At -c "$COUNT_TABLES" </dev/null)
fi
case "$TABLES" in
    '' | *[!0-9]*) echo "Cannot inspect database $dbname, nothing was restored." >&2; exit 1 ;;
esac
if [ "$TABLES" -ne 0 ] && [ "$FORCE" -ne 1 ]; then
    echo "Database $dbname is not empty ($TABLES tables); use --force to override." >&2
    exit 1
fi

echo "Restoring database $dbname..." >&2
if [ -n "${KANBAI_PG_CONTAINER:-}" ]; then
    docker exec -i -e "PGPASSFILE=$CONTAINER_PASS_FILE" "$KANBAI_PG_CONTAINER" \
        pg_restore -h localhost -U "$PGUSER_" -d "$dbname" \
        --clean --if-exists --no-owner --no-privileges --exit-on-error < "$BACKUP_DIR/database.dump"
else
    PGPASSFILE=$PASS_FILE pg_restore -h "$PGHOST_" -p "$PGPORT_" -U "$PGUSER_" -d "$dbname" \
        --clean --if-exists --no-owner --no-privileges --exit-on-error < "$BACKUP_DIR/database.dump"
fi

echo "Restoring files..." >&2
mkdir -p "$KANBAI_STORAGE_DIR"
if [ -d "$BACKUP_DIR/files" ]; then
    cp -R "$BACKUP_DIR/files/." "$KANBAI_STORAGE_DIR/"
fi

echo "Restore complete from $BACKUP_DIR" >&2
