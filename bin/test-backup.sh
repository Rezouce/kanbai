#!/bin/sh
#
# Restore test for TASK 076: backup -> simulated incident -> restore -> comparison.
#
# Uses a dedicated database (kanbai_restore_test) and a temporary storage directory,
# never the dev database nor the real KANBAI_STORAGE_DIR. The PostgreSQL server is the
# docker compose "database" service (host port 5433); its tools run inside the container
# through KANBAI_PG_CONTAINER (default: kanbai-database-1), see bin/backup.sh.
#
# Usage: sh bin/test-backup.sh
# Exit code 0 when every check passes, non-zero otherwise.

set -eu

ROOT=$(cd "$(dirname "$0")/.." && pwd)
CONTAINER=${KANBAI_PG_CONTAINER:-kanbai-database-1}
DB=kanbai_restore_test
DATABASE_URL="postgresql://app:!ChangeMe!@127.0.0.1:5433/${DB}?serverVersion=16&charset=utf8"
WORK=$(mktemp -d)
STORAGE="$WORK/storage"
BACKUPS="$WORK/backups"

export DATABASE_URL KANBAI_STORAGE_DIR="$STORAGE" KANBAI_PG_CONTAINER="$CONTAINER"

fail() {
    echo "FAIL: $*" >&2
    exit 1
}

psql_db() {
    docker exec -i "$CONTAINER" psql -U app -d "$1" -v ON_ERROR_STOP=1 -At -c "$2"
}

recreate_db() {
    docker exec -i "$CONTAINER" psql -U app -d postgres -v ON_ERROR_STOP=1 \
        -c "DROP DATABASE IF EXISTS $DB" -c "CREATE DATABASE $DB" >/dev/null
}

drop_db() {
    docker exec -i "$CONTAINER" psql -U app -d postgres -v ON_ERROR_STOP=1 \
        -c "DROP DATABASE IF EXISTS $DB" >/dev/null
}

db_state() {
    psql_db "$DB" "SELECT name || ':' || archived FROM team ORDER BY id"
}

files_state() {
    (cd "$STORAGE" && find . -type f | sort | while read -r f; do sha256sum "$f"; done)
}

cleanup() {
    drop_db || true
    rm -rf "$WORK"
}
trap cleanup EXIT

echo "== 1. Prepare the database, migrations and seed data"
recreate_db
(cd "$ROOT" && php bin/console doctrine:migrations:migrate --no-interaction --env=dev >/dev/null) \
    || fail "migrations on $DB"
# An archived team: historical data that must survive the restore.
psql_db "$DB" "INSERT INTO team (name, archived, created_at, updated_at) VALUES ('restore-probe', true, now(), now())" >/dev/null

mkdir -p "$STORAGE/ab" "$STORAGE/cd"
printf 'attachment-content-1' > "$STORAGE/ab/ab0123456789abcdef0123456789abcd"
printf 'attachment-content-2' > "$STORAGE/cd/cd0123456789abcdef0123456789abcd"

DB_BEFORE=$(db_state)
FILES_BEFORE=$(files_state)
[ -n "$DB_BEFORE" ] || fail "seed data not inserted"

echo "== 2. Back up"
BACKUP=$(sh "$ROOT/bin/backup.sh" "$BACKUPS") || fail "bin/backup.sh failed"
BACKUP=$(printf '%s\n' "$BACKUP" | tail -n 1)
[ -f "$BACKUP/database.dump" ] || fail "database.dump missing in $BACKUP"
[ -f "$BACKUP/MANIFEST.sha256" ] || fail "MANIFEST.sha256 missing in $BACKUP"
[ -f "$BACKUP/files/ab/ab0123456789abcdef0123456789abcd" ] || fail "attachment file not in backup"
[ -f "$BACKUP/files/cd/cd0123456789abcdef0123456789abcd" ] || fail "attachment file not in backup"

echo "== 3. Tampered backup must be refused before anything is restored"
TAMPERED="$WORK/tampered"
cp -R "$BACKUP" "$TAMPERED"
printf 'x' >> "$TAMPERED/files/ab/ab0123456789abcdef0123456789abcd"
recreate_db
if sh "$ROOT/bin/restore.sh" "$TAMPERED" >/dev/null 2>&1; then
    fail "restore.sh accepted a tampered backup"
fi
[ -z "$(db_state)" ] || fail "tampered restore modified the database"

echo "== 4. Simulated incident: database and attachment files lost"
drop_db
rm -rf "$STORAGE"

echo "== 5. Restore"
recreate_db
sh "$ROOT/bin/restore.sh" "$BACKUP" >/dev/null || fail "bin/restore.sh failed"

DB_AFTER=$(db_state)
FILES_AFTER=$(files_state)
[ "$DB_BEFORE" = "$DB_AFTER" ] || fail "database content differs after restore"
[ "$FILES_BEFORE" = "$FILES_AFTER" ] || fail "attachment files differ after restore"

echo "== 6. Retention: old backups are pruned, recent and unrelated entries are kept"
OLD="$BACKUPS/20000101T000000Z"
mkdir -p "$OLD" "$BACKUPS/not-a-backup"
KANBAI_BACKUP_RETENTION_DAYS=30 sh "$ROOT/bin/backup.sh" "$BACKUPS" >/dev/null || fail "second backup failed"
[ ! -e "$OLD" ] || fail "backup older than the retention period was kept"
[ -d "$BACKUP" ] || fail "recent backup was pruned"
[ -d "$BACKUPS/not-a-backup" ] || fail "unrelated directory was pruned"

echo "OK: backup and restore round-trip verified"
