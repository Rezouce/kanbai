#!/bin/sh
#
# Restore test for TASK 076 / TASK 109: backup -> simulated incident -> restore -> comparison,
# then consistency of a backup taken while an attachment is deleted concurrently.
#
# Uses a dedicated database (kanbai_restore_test, or KANBAI_RESTORE_TEST_DB to run several
# instances side by side) and a temporary storage directory,
# never the dev database nor the real KANBAI_STORAGE_DIR. The PostgreSQL server is the
# docker compose "database" service (host port 5433); its tools run inside the container
# through KANBAI_PG_CONTAINER (default: kanbai-database-1), see bin/backup.sh.
#
# Concurrency is simulated through the KANBAI_BACKUP_AFTER_DUMP_HOOK seam of bin/backup.sh:
# a shell command run by backup.sh after the database dump and before the files are copied.
#
# Usage: sh bin/test-backup.sh
# Exit code 0 when every check passes, non-zero otherwise.

set -eu

ROOT=$(cd "$(dirname "$0")/.." && pwd)
CONTAINER=${KANBAI_PG_CONTAINER:-kanbai-database-1}
DB=${KANBAI_RESTORE_TEST_DB:-kanbai_restore_test}
case "$DB" in
    "" | *[!a-z0-9_]*) echo "Invalid KANBAI_RESTORE_TEST_DB: $DB" >&2; exit 2 ;;
esac
DATABASE_URL="postgresql://app:${KANBAI_DB_PASSWORD:?set KANBAI_DB_PASSWORD}@127.0.0.1:5433/${DB}?serverVersion=16&charset=utf8"
WORK=$(mktemp -d)
STORAGE="$WORK/storage"
BACKUPS="$WORK/backups"

KEY_AB=ab0123456789abcdef0123456789abcd
KEY_CD=cd0123456789abcdef0123456789abcd
KEY_AVATAR=ef0123456789abcdef0123456789abcd
KEY_CONCURRENT=9a0123456789abcdef0123456789abcd
KEY_BROKEN=7b0123456789abcdef0123456789abcd

export DATABASE_URL KANBAI_STORAGE_DIR="$STORAGE" KANBAI_PG_CONTAINER="$CONTAINER"
unset KANBAI_BACKUP_AFTER_DUMP_HOOK || true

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

# Historical data that must survive a restore: archived team, archived task,
# attachment rows and developer avatar reference.
db_state() {
    psql_db "$DB" "SELECT 'team:' || name || ':' || archived FROM team ORDER BY id"
    psql_db "$DB" "SELECT 'task:' || title || ':' || (archived_at IS NOT NULL) FROM task ORDER BY id"
    psql_db "$DB" "SELECT 'attachment:' || storage_key || ':' || original_name FROM attachment ORDER BY id"
    psql_db "$DB" "SELECT 'avatar:' || COALESCE(avatar, '') FROM developer ORDER BY id"
}

files_state() {
    (cd "$STORAGE" && find . -type f | sort | while read -r f; do sha256sum "$f"; done)
}

# Paths (relative to a storage root) of every file referenced by the database.
referenced_files() {
    psql_db "$DB" "SELECT substr(storage_key, 1, 2) || '/' || storage_key FROM attachment ORDER BY 1"
    psql_db "$DB" "SELECT 'avatars/' || substr(avatar, 1, 2) || '/' || avatar FROM developer WHERE avatar IS NOT NULL ORDER BY 1"
}

backup_dirs() {
    find "$BACKUPS" -mindepth 1 -maxdepth 1 -type d -name '[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]T[0-9][0-9][0-9][0-9][0-9][0-9]Z' | sort
}

insert_attachment() {
    # $1 id, $2 storage key, $3 original name
    psql_db "$DB" "INSERT INTO attachment (id, context, original_name, mime_type, size, storage_key, created_at, task_id, comment_id, uploaded_by_id)
        VALUES ($1, 'task', '$3', 'text/plain', 20, '$2', now(), 9001, NULL, 9001)" >/dev/null
}

store_file() {
    # $1 storage key, $2 content
    mkdir -p "$STORAGE/$(printf '%s' "$1" | cut -c1-2)"
    printf '%s' "$2" > "$STORAGE/$(printf '%s' "$1" | cut -c1-2)/$1"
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
psql_db "$DB" "INSERT INTO developer (id, email, name, password, avatar, active, created_at, updated_at)
    VALUES (9001, 'restore-probe@example.com', 'Restore Probe', 'x', '$KEY_AVATAR', true, now(), now())" >/dev/null
# An archived team: historical data that must survive the restore.
psql_db "$DB" "INSERT INTO team (id, name, archived, created_at, updated_at) VALUES (9001, 'restore-probe', true, now(), now())" >/dev/null
psql_db "$DB" "INSERT INTO project (id, name, archived, created_at, updated_at) VALUES (9001, 'restore-probe-project', false, now(), now())" >/dev/null
psql_db "$DB" "INSERT INTO task_type (id, name, created_at, updated_at) VALUES (9001, 'restore-probe-type', now(), now())" >/dev/null
# An archived task and an active one.
psql_db "$DB" "INSERT INTO task (id, title, status, backlog_position, blocked, created_at, updated_at, archived_at, project_id, team_id, type_id, creator_id)
    VALUES (9001, 'restore-archived-task', 'done', 0, false, now(), now(), now(), 9001, 9001, 9001, 9001),
           (9002, 'restore-active-task', 'todo', 1, false, now(), now(), NULL, 9001, 9001, 9001, 9001)" >/dev/null

store_file "$KEY_AB" 'attachment-content-1'
store_file "$KEY_CD" 'attachment-content-2'
mkdir -p "$STORAGE/avatars/ef"
printf 'avatar-content' > "$STORAGE/avatars/ef/$KEY_AVATAR"
insert_attachment 9001 "$KEY_AB" 'first.txt'
insert_attachment 9002 "$KEY_CD" 'second.txt'

DB_BEFORE=$(db_state)
FILES_BEFORE=$(files_state)
[ -n "$DB_BEFORE" ] || fail "seed data not inserted"
printf '%s\n' "$DB_BEFORE" | grep -qx 'task:restore-archived-task:true' || fail "archived task not seeded"

echo "== 2. Back up"
BACKUP=$(sh "$ROOT/bin/backup.sh" "$BACKUPS") || fail "bin/backup.sh failed"
BACKUP=$(printf '%s\n' "$BACKUP" | tail -n 1)
[ -f "$BACKUP/database.dump" ] || fail "database.dump missing in $BACKUP"
[ -f "$BACKUP/MANIFEST.sha256" ] || fail "MANIFEST.sha256 missing in $BACKUP"
[ -f "$BACKUP/files/ab/$KEY_AB" ] || fail "attachment file not in backup"
[ -f "$BACKUP/files/cd/$KEY_CD" ] || fail "attachment file not in backup"
[ -f "$BACKUP/files/avatars/ef/$KEY_AVATAR" ] || fail "avatar file not in backup"

echo "== 3. Tampered backup must be refused before anything is restored"
TAMPERED="$WORK/tampered"
cp -R "$BACKUP" "$TAMPERED"
printf 'x' >> "$TAMPERED/files/ab/$KEY_AB"
recreate_db
if sh "$ROOT/bin/restore.sh" "$TAMPERED" >/dev/null 2>&1; then
    fail "restore.sh accepted a tampered backup"
fi
[ -z "$(psql_db "$DB" "SELECT 1 FROM pg_tables WHERE tablename = 'team'")" ] \
    || fail "tampered restore modified the database"

echo "== 3b. Files missing from the manifest must be refused before anything is restored"
# A file added to the backup but not listed in MANIFEST.sha256 would be restored unchecked.
EXTRA="$WORK/extra-file"
cp -R "$BACKUP" "$EXTRA"
mkdir -p "$EXTRA/files/zz"
printf 'unlisted' > "$EXTRA/files/zz/unlisted"
recreate_db
if KANBAI_STORAGE_DIR="$WORK/storage-extra" sh "$ROOT/bin/restore.sh" "$EXTRA" >/dev/null 2>&1; then
    fail "restore.sh accepted a backup containing a file not listed in the manifest"
fi
[ -z "$(psql_db "$DB" "SELECT 1 FROM pg_tables WHERE tablename = 'team'")" ] \
    || fail "restore of a backup with an unlisted file modified the database"
[ ! -e "$WORK/storage-extra/zz/unlisted" ] || fail "restore of a backup with an unlisted file wrote files"
# database.dump itself must be covered by the manifest.
UNLISTED_DUMP="$WORK/unlisted-dump"
cp -R "$BACKUP" "$UNLISTED_DUMP"
grep -v '[ *]database.dump$' "$BACKUP/MANIFEST.sha256" > "$UNLISTED_DUMP/MANIFEST.sha256"
if KANBAI_STORAGE_DIR="$WORK/storage-unlisted" sh "$ROOT/bin/restore.sh" "$UNLISTED_DUMP" >/dev/null 2>&1; then
    fail "restore.sh accepted a backup whose database.dump is not listed in the manifest"
fi
[ -z "$(psql_db "$DB" "SELECT 1 FROM pg_tables WHERE tablename = 'team'")" ] \
    || fail "restore of a backup with an unlisted database.dump modified the database"

echo "== 3c. A non-empty target database must be refused without --force"
recreate_db
KANBAI_STORAGE_DIR="$WORK/storage-first" sh "$ROOT/bin/restore.sh" "$BACKUP" >/dev/null \
    || fail "restore into an empty database failed"
psql_db "$DB" "UPDATE team SET name = 'changed-after-restore' WHERE id = 9001" >/dev/null
if KANBAI_STORAGE_DIR="$WORK/storage-second" sh "$ROOT/bin/restore.sh" "$BACKUP" >/dev/null 2>"$WORK/nonempty.err"; then
    fail "restore.sh overwrote a non-empty database without --force"
fi
grep -qi 'not empty' "$WORK/nonempty.err" || fail "refusal of a non-empty database is not explained: $(cat "$WORK/nonempty.err")"
[ "$(psql_db "$DB" "SELECT name FROM team WHERE id = 9001")" = 'changed-after-restore' ] \
    || fail "refused restore modified the non-empty database"
[ ! -e "$WORK/storage-second" ] || fail "refused restore wrote files"
KANBAI_STORAGE_DIR="$WORK/storage-second" sh "$ROOT/bin/restore.sh" "$BACKUP" --force >/dev/null \
    || fail "restore.sh --force into a non-empty database failed"
[ "$(psql_db "$DB" "SELECT name FROM team WHERE id = 9001")" = 'restore-probe' ] \
    || fail "restore.sh --force did not restore the database content"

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
printf '%s\n' "$DB_AFTER" | grep -qx 'team:restore-probe:true' || fail "archived team not restored"
printf '%s\n' "$DB_AFTER" | grep -qx 'task:restore-archived-task:true' || fail "archived task not restored"

echo "== 6. Retention: old backups are pruned, recent and unrelated entries are kept"
OLD="$BACKUPS/20000101T000000Z"
mkdir -p "$OLD" "$BACKUPS/not-a-backup"
sleep 1
KANBAI_BACKUP_RETENTION_DAYS=30 sh "$ROOT/bin/backup.sh" "$BACKUPS" >/dev/null || fail "second backup failed"
[ ! -e "$OLD" ] || fail "backup older than the retention period was kept"
[ -d "$BACKUP" ] || fail "recent backup was pruned"
[ -d "$BACKUPS/not-a-backup" ] || fail "unrelated directory was pruned"

echo "== 7. Concurrent deletion: an attachment (row and file) is deleted after the dump"
store_file "$KEY_CONCURRENT" 'attachment-content-concurrent'
insert_attachment 9003 "$KEY_CONCURRENT" 'concurrent.txt'
MARKER="$WORK/hook-ran"
HOOK="$WORK/hook-concurrent-delete.sh"
cat > "$HOOK" <<EOF
#!/bin/sh
touch "$MARKER"
docker exec -i "$CONTAINER" psql -U app -d "$DB" -v ON_ERROR_STOP=1 -At \
    -c "DELETE FROM attachment WHERE storage_key = '$KEY_CONCURRENT'" >/dev/null
rm -f "$STORAGE/9a/$KEY_CONCURRENT"
EOF
DIRS_BEFORE=$(backup_dirs)
sleep 1
if CONCURRENT=$(KANBAI_BACKUP_AFTER_DUMP_HOOK="sh $HOOK" sh "$ROOT/bin/backup.sh" "$BACKUPS" 2>"$WORK/concurrent.err"); then
    [ -f "$MARKER" ] || fail "KANBAI_BACKUP_AFTER_DUMP_HOOK was not run by bin/backup.sh"
    CONCURRENT=$(printf '%s\n' "$CONCURRENT" | tail -n 1)
    [ -f "$CONCURRENT/database.dump" ] || fail "database.dump missing in $CONCURRENT"
    # Every file referenced by the backed up database must be in the backup.
    CHECK_STORAGE="$WORK/storage-check"
    recreate_db
    KANBAI_STORAGE_DIR="$CHECK_STORAGE" sh "$ROOT/bin/restore.sh" "$CONCURRENT" >/dev/null \
        || fail "restore of the backup taken during a concurrent deletion failed"
    REFERENCED=$(referenced_files)
    [ -n "$REFERENCED" ] || fail "no file referenced by the restored database"
    for f in $REFERENCED; do
        [ -f "$CONCURRENT/files/$f" ] || fail "inconsistent backup: $f referenced by the database but missing from the backup"
        [ -f "$CHECK_STORAGE/$f" ] || fail "inconsistent restore: $f referenced by the database but missing after restore"
    done
    psql_db "$DB" "SELECT title FROM task WHERE archived_at IS NOT NULL" | grep -qx 'restore-archived-task' \
        || fail "archived task missing from the backup taken during a concurrent deletion"
    # Back to a database matching $STORAGE for the next step.
    psql_db "$DB" "DELETE FROM attachment WHERE storage_key = '$KEY_CONCURRENT'" >/dev/null
else
    # Refusing to produce the backup is acceptable, as long as it is explicit and leaves nothing behind.
    [ -f "$MARKER" ] || fail "KANBAI_BACKUP_AFTER_DUMP_HOOK was not run by bin/backup.sh (backup failed: $(cat "$WORK/concurrent.err"))"
    [ -s "$WORK/concurrent.err" ] || fail "backup failed during a concurrent deletion without an explanation"
    [ "$DIRS_BEFORE" = "$(backup_dirs)" ] || fail "a failed backup left a partial backup directory behind"
fi

echo "== 8. Broken consistency: a file referenced by the database disappears after the dump"
store_file "$KEY_BROKEN" 'attachment-content-broken'
insert_attachment 9004 "$KEY_BROKEN" 'broken.txt'
rm -f "$MARKER"
HOOK="$WORK/hook-lose-file.sh"
cat > "$HOOK" <<EOF
#!/bin/sh
touch "$MARKER"
rm -f "$STORAGE/7b/$KEY_BROKEN"
EOF
DIRS_BEFORE=$(backup_dirs)
sleep 1
if KANBAI_BACKUP_AFTER_DUMP_HOOK="sh $HOOK" sh "$ROOT/bin/backup.sh" "$BACKUPS" >"$WORK/broken.out" 2>"$WORK/broken.err"; then
    fail "bin/backup.sh succeeded although $KEY_BROKEN is referenced by the database and missing from the storage"
fi
[ -f "$MARKER" ] || fail "KANBAI_BACKUP_AFTER_DUMP_HOOK was not run by bin/backup.sh (backup failed: $(cat "$WORK/broken.err"))"
grep -q "$KEY_BROKEN" "$WORK/broken.err" \
    || fail "the consistency failure does not name the missing file $KEY_BROKEN: $(cat "$WORK/broken.err")"
[ "$DIRS_BEFORE" = "$(backup_dirs)" ] || fail "a failed backup left a partial backup directory behind"

echo "OK: backup and restore round-trip verified, backups are consistent with concurrent deletions"
