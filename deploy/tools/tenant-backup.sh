#!/bin/bash
# Nightly tenant backups for the GST Bill real app (host cron on Oracle, as root):
#   30 2 * * * /opt/thesunny/tools/tenant-backup.sh >> /var/log/thesunny-tenant-backup.log 2>&1
# 1. lists the tenant databases (t<id>_gst) in thesunny-gst-db; every other database is ignored
# 2. dumps each (mariadb-dump --single-transaction, gzip, mode 600) to <root>/<db>/<db>-YYYYmmdd-HHMM.sql.gz
# 3. prunes that tenant's dumps older than 14 days (only once a newer dump exists)
# 4. reads each size from information_schema
# 5. reports {"db","size_mb","backup_at"} lines to thesunny.in (api/tools/tenant-report.php)
# 6. for each admin-confirmed delete request: final dump to <root>/deleted/, DROP DATABASE + DROP USER,
#    removes that tenant's regular dumps and folder, then reports {"db","deleted":true}.
#    Nothing is dropped unless its final dump is written and complete
#    (valid gzip whose last line is mariadb-dump's "-- Dump completed" trailer). Final dumps in deleted/ are kept
#    45 days (owner ruling R10).
# One failing database never stops the others; the exit code is 1 if anything failed.
#
# DUMP, SQL and REPORT are shell command prefixes (the script appends the arguments); the defaults run inside
# the containers. The root password stays inside thesunny-gst-db: it is read there from the mounted secret
# file into MYSQL_PWD, so it is never on a command line (ps) or on the host's environment.
# Overriding them, and BACKUP_ROOT, is for the local test (tests/gst/backup_script_test.sh).
set -euo pipefail
umask 077

ROOT_PW_CMD='export MYSQL_PWD="$(cat /run/secrets/gst-db-root.pass)"'
DUMP=${DUMP:-"docker exec thesunny-gst-db sh -c '$ROOT_PW_CMD; exec mariadb-dump -uroot \"\$@\"' mariadb-dump"}
SQL=${SQL:-"docker exec thesunny-gst-db sh -c '$ROOT_PW_CMD; exec mariadb -uroot \"\$@\"' mariadb"}
REPORT=${REPORT:-"docker exec -i -u www-data thesunny-php php /var/www/api/tools/tenant-report.php"}
BACKUP_ROOT=${BACKUP_ROOT:-/opt/thesunny/backups/tenants}
KEEP_MIN=$((14 * 24 * 60))
KEEP_DELETED_MIN=$((45 * 24 * 60))
DB_RE='^t[0-9]{1,9}_gst$'

log() { echo "$(date '+%F %T') $*"; }
sql() { eval "$SQL -N -B -e \"\$1\"" | tr -d '\r'; }
dump() { eval "$DUMP --single-transaction --routines --triggers --hex-blob \"\$1\""; }
report() { eval "$REPORT \"\$@\""; }

# dump_to <db> <dir>: writes <dir>/<db>-<stamp>.sql.gz via a .part file and prints the path. The file is kept only
# if the dump command exited 0, the gzip is valid (gzip -t) and its last line is mariadb-dump's
# "-- Dump completed" trailer (an empty or cut-off dump never counts, whatever exit code reached us).
dump_to() {
  local db=$1 dir=$2 f part
  f="$dir/$db-$(date +%Y%m%d-%H%M).sql.gz"; part="$f.part"
  mkdir -p "$dir" && chmod 700 "$dir" || return 1
  if ! dump "$db" | gzip -6 > "$part"; then rm -f "$part"; return 1; fi
  if ! gzip -t "$part"; then rm -f "$part"; return 1; fi
  if ! gzip -dc "$part" | tail -n 1 | grep -q '^-- Dump completed'; then
    echo "$(date '+%F %T') dump of $db is incomplete (no completion trailer)" >&2; rm -f "$part"; return 1
  fi
  chmod 600 "$part" && mv -f "$part" "$f" || { rm -f "$part"; return 1; }
  echo "$f"
}

# prune <db>: delete that tenant's dumps older than 14 days, but only while a dump younger than 14 days exists
# (so days of failing dumps never empty the folder). Called right after a successful dump.
prune() {
  local dir="$BACKUP_ROOT/$1"
  [ -n "$(find "$dir" -maxdepth 1 -type f -name "$1-*.sql.gz" -mmin -$KEEP_MIN | head -1)" ] || return 0
  find "$dir" -maxdepth 1 -type f -name "$1-*.sql.gz" -mmin +$KEEP_MIN -delete
}

size_mb() {
  sql "SELECT COALESCE(ROUND(SUM(data_length + index_length) / 1048576, 2), 0) FROM information_schema.tables WHERE table_schema = '$1'"
}

mkdir -p "$BACKUP_ROOT" && chmod 700 "$BACKUP_ROOT"
if command -v flock >/dev/null 2>&1; then
  exec 9>"$BACKUP_ROOT/.lock"
  flock -n 9 || { log "another run is still going"; exit 1; }
fi

failed=0
lines=""
if ! all=$(sql 'SHOW DATABASES'); then log "FAIL cannot list databases"; exit 1; fi
dbs=$(grep -E "$DB_RE" <<<"$all" || true)
log "start: $(echo $dbs | wc -w) tenant databases"

for db in $dbs; do
  if ! f=$(dump_to "$db" "$BACKUP_ROOT/$db"); then log "FAIL dump $db"; failed=1; continue; fi
  prune "$db" || { log "FAIL prune $db"; failed=1; }
  at=$(date +%s)
  if ! mb=$(size_mb "$db") || ! [[ $mb =~ ^[0-9]+(\.[0-9]+)?$ ]]; then log "FAIL size $db"; failed=1; continue; fi
  lines+="{\"db\":\"$db\",\"size_mb\":$mb,\"backup_at\":$at}"$'\n'
  log "ok $db ${mb} MB -> $(basename "$f")"
done

if [ -n "$lines" ]; then
  if out=$(printf '%s' "$lines" | report); then log "report: $out"; else log "FAIL report sizes"; failed=1; fi
fi

# delete requests (status delete_requested on thesunny.in, confirmed twice by the admin)
# final dumps of deleted tenants are kept 45 days on Oracle (R10)
if [ -d "$BACKUP_ROOT/deleted" ]; then
  find "$BACKUP_ROOT/deleted" -maxdepth 1 -type f -name 't*_gst-*.sql.gz' -mmin +$KEEP_DELETED_MIN -delete \
    || { log "FAIL prune deleted/"; failed=1; }
fi

if ! pending=$(report --pending-deletes </dev/null | tr -d '\r'); then log "FAIL reading delete requests"; exit 1; fi
# one name per line, read whole (no word splitting, no globbing); fd 3 keeps the loop's stdin free for report
while IFS= read -r db <&3; do
  [ -n "$db" ] || continue
  if ! [[ $db =~ $DB_RE ]]; then log "FAIL bad delete request name"; failed=1; continue; fi
  user="u${db:1}"
  if ! n=$(sql "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$db'"); then
    log "FAIL delete $db: cannot check it"; failed=1; continue
  fi
  if [ "$n" != 0 ] && [ "$n" != 1 ]; then log "FAIL delete $db: unexpected existence check result"; failed=1; continue; fi
  if [ "$n" = 1 ]; then
    if ! f=$(dump_to "$db" "$BACKUP_ROOT/deleted"); then log "FAIL delete $db: final dump failed, not dropped"; failed=1; continue; fi
    log "final dump $db -> deleted/$(basename "$f")"
    sql "DROP DATABASE \`$db\`" || { log "FAIL drop database $db"; failed=1; continue; }
  fi
  sql "DROP USER IF EXISTS '$user'@'%'" || { log "FAIL drop user $user"; failed=1; continue; }
  # the database is gone: its regular dumps go too, once the final dump in deleted/ (kept 45 days) is there
  if [ -d "$BACKUP_ROOT/$db" ] && [ -n "$(find "$BACKUP_ROOT/deleted" -maxdepth 1 -type f -name "$db-*.sql.gz" 2>/dev/null | head -1)" ]; then
    { find "$BACKUP_ROOT/$db" -maxdepth 1 -type f -name "$db-*.sql.gz" -delete && rmdir "$BACKUP_ROOT/$db"; } \
      || { log "FAIL remove regular dumps of $db"; failed=1; }
  fi
  echo "{\"db\":\"$db\",\"deleted\":true}" | report >/dev/null || { log "FAIL report deleted $db"; failed=1; continue; }
  log "deleted $db"
done 3<<<"$pending"

log "done (failed=$failed)"
exit $failed
