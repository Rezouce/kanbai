#!/bin/sh
#
# Restore a backup created by backup.sh.
#
# Usage: restore.sh <backup_dir> [--force]
#
# Environment:
#   DATABASE_URL           postgresql://user:password@host:port/dbname?... (database must exist)
#   KANBAI_STORAGE_DIR     attachments directory to restore into (must be empty unless --force)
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
PGPASSWORD_=${userinfo#*:}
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

if [ -d "$KANBAI_STORAGE_DIR" ] && [ -n "$(ls -A "$KANBAI_STORAGE_DIR")" ] && [ "$FORCE" -ne 1 ]; then
    echo "Storage directory $KANBAI_STORAGE_DIR is not empty; use --force to override." >&2
    exit 1
fi

echo "Restoring database $dbname..." >&2
if [ -n "${KANBAI_PG_CONTAINER:-}" ]; then
    docker exec -i -e "PGPASSWORD=$PGPASSWORD_" "$KANBAI_PG_CONTAINER" \
        pg_restore -h localhost -U "$PGUSER_" -d "$dbname" \
        --clean --if-exists --no-owner --no-privileges --exit-on-error < "$BACKUP_DIR/database.dump"
else
    PGPASSWORD=$PGPASSWORD_ pg_restore -h "$PGHOST_" -p "$PGPORT_" -U "$PGUSER_" -d "$dbname" \
        --clean --if-exists --no-owner --no-privileges --exit-on-error < "$BACKUP_DIR/database.dump"
fi

echo "Restoring files..." >&2
mkdir -p "$KANBAI_STORAGE_DIR"
if [ -d "$BACKUP_DIR/files" ]; then
    cp -R "$BACKUP_DIR/files/." "$KANBAI_STORAGE_DIR/"
fi

echo "Restore complete from $BACKUP_DIR" >&2
