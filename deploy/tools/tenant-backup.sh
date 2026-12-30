#!/bin/bash
# Nightly tenant backups for the real apps (host cron on Oracle, as root):
#   30 2 * * * /opt/thesunny/tools/tenant-backup.sh >> /var/log/thesunny-tenant-backup.log 2>&1
# Three engines, same steps:
#   gst: GST Bill databases t<id>_gst in thesunny-gst-db (MariaDB)
#   tv:  TVIEW Receivables databases t<id>_tv in thesunny-tv-db (MariaDB), same as gst
#   hr:  HRMS databases t<id>_hr in thesunny-hr-db (Postgres 16), plus the tenant's uploads folder
#        /opt/thesunny/hr-uploads/t<id> (compose mounts ./hr-uploads as the app's upload dir)
# 1. lists the tenant databases of each engine; every other database (hrms_demo, postgres, ...) is ignored
# 2. dumps each (gzip, mode 600) to <root>/<db>/<db>-YYYYmmdd-HHMM.sql.gz; for hr also tars the uploads folder to
#    <root>/<db>/<db>-uploads-YYYYmmdd-HHMM.tar.gz
# 3. prunes that tenant's dumps (and uploads tars) older than 14 days (only once a newer one exists)
# 4. reads each database size
# 5. reports {"db","size_mb","backup_at"} lines to thesunny.in (api/tools/tenant-report.php)
# 6. for each admin-confirmed delete request: final dump (and for hr the final uploads tar) to <root>/deleted/,
#    then DROP DATABASE + DROP USER (gst) or DROP DATABASE ... WITH (FORCE) + DROP ROLE (hr), removes that tenant's
#    regular dumps and folder (and for hr its uploads folder), then reports {"db","deleted":true}.
#    Nothing is dropped unless its final dump is written and complete (valid gzip with the dump tool's completion
#    trailer: mariadb-dump's "-- Dump completed" as the last line; pg_dump's "-- PostgreSQL database dump complete"
#    within the last 5 lines, since pg_dump >= 16.10 appends a \unrestrict line after it). Files in deleted/ are
#    kept 45 days (owner ruling R10).
# One failing database (or engine) never stops the others; the exit code is 1 if anything failed.
#
# DUMP, SQL, TV_DUMP, TV_SQL, HR_DUMP, HR_SQL and REPORT are shell command prefixes (the script appends the arguments); the defaults
# run inside the containers. The root passwords stay inside their database containers: each is read there from the
# mounted secret file (into MYSQL_PWD / PGPASSWORD), so it is never on a command line (ps) or on the host's
# environment. Overriding them, BACKUP_ROOT, HR_UPLOADS_ROOT and ENGINES is for the local tests
# (tests/gst/backup_script_test.sh, tests/tv/backup_script_test.sh, tests/hr/backup_script_test.sh).
set -euo pipefail
umask 077

ROOT_PW_CMD='export MYSQL_PWD="$(cat /run/secrets/gst-db-root.pass)"'
DUMP=${DUMP:-"docker exec thesunny-gst-db sh -c '$ROOT_PW_CMD; exec mariadb-dump -uroot \"\$@\"' mariadb-dump"}
SQL=${SQL:-"docker exec thesunny-gst-db sh -c '$ROOT_PW_CMD; exec mariadb -uroot \"\$@\"' mariadb"}
TV_PW_CMD='export MYSQL_PWD="$(cat /run/secrets/tv-db-root.pass)"'
TV_DUMP=${TV_DUMP:-"docker exec thesunny-tv-db sh -c '$TV_PW_CMD; exec mariadb-dump -uroot \"\$@\"' mariadb-dump"}
TV_SQL=${TV_SQL:-"docker exec thesunny-tv-db sh -c '$TV_PW_CMD; exec mariadb -uroot \"\$@\"' mariadb"}
HR_PW_CMD='export PGPASSWORD="$(cat /run/secrets/hr-db-root.pass)"'
HR_DUMP=${HR_DUMP:-"docker exec thesunny-hr-db sh -c '$HR_PW_CMD; exec pg_dump -U postgres \"\$@\"' pg_dump"}
HR_SQL=${HR_SQL:-"docker exec thesunny-hr-db sh -c '$HR_PW_CMD; exec psql -U postgres \"\$@\"' psql"}
REPORT=${REPORT:-"docker exec -i -u www-data thesunny-php php /var/www/api/tools/tenant-report.php"}
BACKUP_ROOT=${BACKUP_ROOT:-/opt/thesunny/backups/tenants}
HR_UPLOADS_ROOT=${HR_UPLOADS_ROOT:-/opt/thesunny/hr-uploads}
ENGINES=${ENGINES:-"gst hr tv"}
KEEP_MIN=$((14 * 24 * 60))
KEEP_DELETED_MIN=$((45 * 24 * 60))
DB_RE='^t[0-9]{1,9}_gst$'
HR_DB_RE='^t[0-9]{1,9}_hr$'
TV_DB_RE='^t[0-9]{1,9}_tv$'

log() { echo "$(date '+%F %T') $*"; }
engine_on() { [[ " $ENGINES " == *" $1 "* ]]; }
sql() { eval "$SQL -N -B -e \"\$1\"" | tr -d '\r'; }
tv_sql() { eval "$TV_SQL -N -B -e \"\$1\"" | tr -d '\r'; }
dump() { eval "$DUMP --single-transaction --routines --triggers --hex-blob \"\$1\""; }
tv_dump() { eval "$TV_DUMP --single-transaction --routines --triggers --hex-blob \"\$1\""; }
# one statement per call (DROP DATABASE cannot run inside the implicit transaction of a multi-statement -c)
hr_sql() { eval "$HR_SQL -X -q -A -t -v ON_ERROR_STOP=1 -d postgres -c \"\$1\"" | tr -d '\r'; }
hr_dump() { eval "$HR_DUMP --no-owner \"\$1\""; }
report() { eval "$REPORT \"\$@\""; }

# trailer checks on a gzip file: did the dump tool finish writing?
gst_complete() { gzip -dc "$1" | tail -n 1 | grep -q '^-- Dump completed'; }
tv_complete() { gst_complete "$1"; }
hr_complete() { local t; t=$(gzip -dc "$1" | tail -n 5 | tr -d '\r') && grep -qx -- '-- PostgreSQL database dump complete' <<<"$t"; }

# dump_to <engine> <db> <dir>: writes <dir>/<db>-<stamp>.sql.gz via a .part file and prints the path. The file is
# kept only if the dump command exited 0, the gzip is valid (gzip -t) and it has the engine's completion trailer
# (an empty or cut-off dump never counts, whatever exit code reached us).
dump_to() {
  local engine=$1 db=$2 dir=$3 f part
  f="$dir/$db-$(date +%Y%m%d-%H%M).sql.gz"; part="$f.part"
  mkdir -p "$dir" && chmod 700 "$dir" || return 1
  if [ "$engine" = hr ]; then
    if ! hr_dump "$db" | gzip -6 > "$part"; then rm -f "$part"; return 1; fi
  elif [ "$engine" = tv ]; then
    if ! tv_dump "$db" | gzip -6 > "$part"; then rm -f "$part"; return 1; fi
  else
    if ! dump "$db" | gzip -6 > "$part"; then rm -f "$part"; return 1; fi
  fi
  if ! gzip -t "$part"; then rm -f "$part"; return 1; fi
  if ! "${engine}_complete" "$part"; then
    echo "$(date '+%F %T') dump of $db is incomplete (no completion trailer)" >&2; rm -f "$part"; return 1
  fi
  chmod 600 "$part" && mv -f "$part" "$f" || { rm -f "$part"; return 1; }
  echo "$f"
}

# uploads_to <db> <dir>: tars $HR_UPLOADS_ROOT/t<id> to <dir>/<db>-uploads-<stamp>.tar.gz (mode 600) and prints the
# path; prints nothing if the tenant has no uploads folder. The archive holds the relative path t<id>/...
uploads_to() {
  local db=$1 dir=$2 u f part
  u="${db%_hr}"
  [ -d "$HR_UPLOADS_ROOT/$u" ] || return 0
  f="$dir/$db-uploads-$(date +%Y%m%d-%H%M).tar.gz"; part="$f.part"
  mkdir -p "$dir" && chmod 700 "$dir" || return 1
  if ! tar -C "$HR_UPLOADS_ROOT" -cf - "$u" | gzip -6 > "$part"; then rm -f "$part"; return 1; fi
  if ! gzip -t "$part"; then rm -f "$part"; return 1; fi
  chmod 600 "$part" && mv -f "$part" "$f" || { rm -f "$part"; return 1; }
  echo "$f"
}

# prune <db> <glob>: delete that tenant's <db><glob> files older than 14 days, but only while one younger
# than 14 days exists (so days of failing dumps never empty the folder). Called right after a successful dump.
# The hr uploads tars (<db>-uploads-*.tar.gz) never match the dump pattern (<db>-*.sql.gz) and vice versa.
prune() {
  local dir="$BACKUP_ROOT/$1" pat="$1$2"
  [ -n "$(find "$dir" -maxdepth 1 -type f -name "$pat" -mmin -$KEEP_MIN | head -1)" ] || return 0
  find "$dir" -maxdepth 1 -type f -name "$pat" -mmin +$KEEP_MIN -delete
}

# size_mb <db> [sql function]: the function defaults to sql (gst); tv passes tv_sql
size_mb() {
  ${2:-sql} "SELECT COALESCE(ROUND(SUM(data_length + index_length) / 1048576, 2), 0) FROM information_schema.tables WHERE table_schema = '$1'"
}
hr_size_mb() { hr_sql "SELECT round(pg_database_size('$1') / 1048576.0, 2)"; }

mkdir -p "$BACKUP_ROOT" && chmod 700 "$BACKUP_ROOT"
if command -v flock >/dev/null 2>&1; then
  exec 9>"$BACKUP_ROOT/.lock"
  flock -n 9 || { log "another run is still going"; exit 1; }
fi

failed=0
lines=""

if engine_on gst; then
  if ! all=$(sql 'SHOW DATABASES'); then log "FAIL gst: cannot list databases"; failed=1; all=""; fi
  dbs=$(grep -E "$DB_RE" <<<"$all" || true)
  log "start gst: $(echo $dbs | wc -w) tenant databases"
  for db in $dbs; do
    if ! f=$(dump_to gst "$db" "$BACKUP_ROOT/$db"); then log "FAIL dump $db"; failed=1; continue; fi
    prune "$db" '-*.sql.gz' || { log "FAIL prune $db"; failed=1; }
    at=$(date +%s)
    if ! mb=$(size_mb "$db") || ! [[ $mb =~ ^[0-9]+(\.[0-9]+)?$ ]]; then log "FAIL size $db"; failed=1; continue; fi
    lines+="{\"db\":\"$db\",\"size_mb\":$mb,\"backup_at\":$at}"$'\n'
    log "ok $db ${mb} MB -> $(basename "$f")"
  done
fi

if engine_on tv; then
  if ! all=$(tv_sql 'SHOW DATABASES'); then log "FAIL tv: cannot list databases"; failed=1; all=""; fi
  dbs=$(grep -E "$TV_DB_RE" <<<"$all" || true)
  log "start tv: $(echo $dbs | wc -w) tenant databases"
  for db in $dbs; do
    if ! f=$(dump_to tv "$db" "$BACKUP_ROOT/$db"); then log "FAIL dump $db"; failed=1; continue; fi
    prune "$db" '-*.sql.gz' || { log "FAIL prune $db"; failed=1; }
    at=$(date +%s)
    if ! mb=$(size_mb "$db" tv_sql) || ! [[ $mb =~ ^[0-9]+(\.[0-9]+)?$ ]]; then log "FAIL size $db"; failed=1; continue; fi
    lines+="{\"db\":\"$db\",\"size_mb\":$mb,\"backup_at\":$at}"$'\n'
    log "ok $db ${mb} MB -> $(basename "$f")"
  done
fi

if engine_on hr; then
  if ! all=$(hr_sql 'SELECT datname FROM pg_database'); then log "FAIL hr: cannot list databases"; failed=1; all=""; fi
  dbs=$(grep -E "$HR_DB_RE" <<<"$all" || true)
  log "start hr: $(echo $dbs | wc -w) tenant databases"
  for db in $dbs; do
    if ! f=$(dump_to hr "$db" "$BACKUP_ROOT/$db"); then log "FAIL dump $db"; failed=1; continue; fi
    prune "$db" '-*.sql.gz' || { log "FAIL prune $db"; failed=1; }
    if ! uf=$(uploads_to "$db" "$BACKUP_ROOT/$db"); then log "FAIL uploads $db"; failed=1
    elif [ -n "$uf" ]; then prune "$db" '-uploads-*.tar.gz' || { log "FAIL prune uploads $db"; failed=1; }
    fi
    at=$(date +%s)
    if ! mb=$(hr_size_mb "$db") || ! [[ $mb =~ ^[0-9]+(\.[0-9]+)?$ ]]; then log "FAIL size $db"; failed=1; continue; fi
    lines+="{\"db\":\"$db\",\"size_mb\":$mb,\"backup_at\":$at}"$'\n'
    log "ok $db ${mb} MB -> $(basename "$f")${uf:+ + $(basename "$uf")}"
  done
fi

if [ -n "$lines" ]; then
  if out=$(printf '%s' "$lines" | report); then log "report: $out"; else log "FAIL report sizes"; failed=1; fi
fi

# delete requests (status delete_requested on thesunny.in, confirmed twice by the admin)
# final dumps (and hr uploads tars) of deleted tenants are kept 45 days on Oracle (R10)
if [ -d "$BACKUP_ROOT/deleted" ]; then
  find "$BACKUP_ROOT/deleted" -maxdepth 1 -type f \( -name 't*_gst-*.sql.gz' -o -name 't*_tv-*.sql.gz' -o -name 't*_hr-*.sql.gz' -o -name 't*_hr-uploads-*.tar.gz' \) \
    -mmin +$KEEP_DELETED_MIN -delete || { log "FAIL prune deleted/"; failed=1; }
fi

# removes the regular dumps (files named <db>-*) and folder of a dropped tenant, once a final dump of it is in
# deleted/ (kept 45 days)
remove_regular() {
  local db=$1
  if [ -d "$BACKUP_ROOT/$db" ] && [ -n "$(find "$BACKUP_ROOT/deleted" -maxdepth 1 -type f -name "$db-*.sql.gz" 2>/dev/null | head -1)" ]; then
    { find "$BACKUP_ROOT/$db" -maxdepth 1 -type f -name "$db-*" -delete && rmdir "$BACKUP_ROOT/$db"; } \
      || { log "FAIL remove regular dumps of $db"; return 1; }
  fi
}

# MariaDB engines (gst, tv): $1 is the engine, $2 the database
delete_maria() {
  local engine=$1 db=$2 user="u${2:1}" n f q=sql
  [ "$engine" = tv ] && q=tv_sql
  if ! n=$($q "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$db'"); then
    log "FAIL delete $db: cannot check it"; return 1
  fi
  if [ "$n" != 0 ] && [ "$n" != 1 ]; then log "FAIL delete $db: unexpected existence check result"; return 1; fi
  if [ "$n" = 1 ]; then
    if ! f=$(dump_to "$engine" "$db" "$BACKUP_ROOT/deleted"); then log "FAIL delete $db: final dump failed, not dropped"; return 1; fi
    log "final dump $db -> deleted/$(basename "$f")"
    $q "DROP DATABASE \`$db\`" || { log "FAIL drop database $db"; return 1; }
  fi
  $q "DROP USER IF EXISTS '$user'@'%'" || { log "FAIL drop user $user"; return 1; }
  remove_regular "$db"
}
delete_gst() { delete_maria gst "$1"; }
delete_tv() { delete_maria tv "$1"; }

delete_hr() {
  local db=$1 role="u${1:1}" u="${1%_hr}" n f uf
  if ! n=$(hr_sql "SELECT count(*) FROM pg_database WHERE datname = '$db'"); then
    log "FAIL delete $db: cannot check it"; return 1
  fi
  if [ "$n" != 0 ] && [ "$n" != 1 ]; then log "FAIL delete $db: unexpected existence check result"; return 1; fi
  if [ "$n" = 1 ]; then
    if ! f=$(dump_to hr "$db" "$BACKUP_ROOT/deleted"); then log "FAIL delete $db: final dump failed, not dropped"; return 1; fi
    log "final dump $db -> deleted/$(basename "$f")"
  fi
  # the uploads go the same way: final tar in deleted/ first, nothing dropped or removed if that fails
  if ! uf=$(uploads_to "$db" "$BACKUP_ROOT/deleted"); then log "FAIL delete $db: final uploads tar failed, not dropped"; return 1; fi
  [ -z "$uf" ] || log "final uploads $db -> deleted/$(basename "$uf")"
  if [ "$n" = 1 ]; then
    # FORCE ends sessions still connected (an open HRMS pool); they then fail instead of reaching any other database
    hr_sql "DROP DATABASE IF EXISTS \"$db\" WITH (FORCE)" >/dev/null || { log "FAIL drop database $db"; return 1; }
  fi
  hr_sql "DROP ROLE IF EXISTS \"$role\"" >/dev/null || { log "FAIL drop role $role"; return 1; }
  if [ -n "$uf" ]; then rm -rf -- "${HR_UPLOADS_ROOT:?}/$u" || { log "FAIL remove uploads of $db"; return 1; }; fi
  remove_regular "$db"
}

if ! pending=$(report --pending-deletes </dev/null | tr -d '\r'); then log "FAIL reading delete requests"; exit 1; fi
# one name per line, read whole (no word splitting, no globbing); fd 3 keeps the loop's stdin free for report
while IFS= read -r db <&3; do
  [ -n "$db" ] || continue
  if [[ $db =~ $DB_RE ]]; then engine=gst
  elif [[ $db =~ $TV_DB_RE ]]; then engine=tv
  elif [[ $db =~ $HR_DB_RE ]]; then engine=hr
  else log "FAIL bad delete request name"; failed=1; continue
  fi
  engine_on "$engine" || { log "skip delete $db ($engine engine not run)"; continue; }
  "delete_$engine" "$db" || { failed=1; continue; }
  echo "{\"db\":\"$db\",\"deleted\":true}" | report >/dev/null || { log "FAIL report deleted $db"; failed=1; continue; }
  log "deleted $db"
done 3<<<"$pending"

log "done (failed=$failed)"
exit $failed
