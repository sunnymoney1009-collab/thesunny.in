#!/bin/bash
# deploy/tools/tenant-backup.sh against the throwaway MariaDB of tests/tv/run.sh (never the server).
# run.sh supplies BIN (MariaDB bin dir) and ROOT_CNF (root client defaults file). DUMP/SQL point at the local
# client binaries, REPORT at a fake that logs the JSON lines and answers --pending-deletes from a file,
# BACKUP_ROOT at a scratch dir. ENGINES=tv, with DUMP/SQL (the gst engine) set to `false` so any use of them fails: the gst and hr engines have their own tests.
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
SCRIPT="$HERE/../../deploy/tools/tenant-backup.sh"
: "${BIN:?run through tests/tv/run.sh}" "${ROOT_CNF:?run through tests/tv/run.sh}"
T=$(mktemp -d "${TMPDIR:-/tmp}/tv-backup-XXXXXX") || exit 1
trap 'rm -rf "$T"' EXIT
PASS=0; FAIL=0
ok()  { echo "PASS backup: $1"; PASS=$((PASS + 1)); }
bad() { echo "FAIL backup: $1"; FAIL=$((FAIL + 1)); }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }

sqlr() { "$BIN/mariadb.exe" --defaults-extra-file="$ROOT_CNF" -N -B -e "$1" | tr -d '\r'; }
has_db()   { [ "$(sqlr "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '$1'")" = 1 ]; }
has_user() { [ "$(sqlr "SELECT COUNT(*) FROM mysql.user WHERE user = '$1'")" = 1 ]; }
newest()   { ls -1 "$1" 2>/dev/null | grep -E "^$2-[0-9]{8}-[0-9]{4}\.sql\.gz$" | sort | tail -1; }
has_marker() { [ -n "$1" ] && gzip -dc "$1" 2>/dev/null | grep -q "$2"; }

# fixtures: two tenant DBs with users, one non-tenant DB
for id in 901 902; do
  sqlr "CREATE DATABASE t${id}_tv; CREATE TABLE t${id}_tv.parties (name VARCHAR(40));
        INSERT INTO t${id}_tv.parties VALUES ('marker-$id');
        CREATE USER 'u${id}_tv'@'%' IDENTIFIED BY 'x$id'; GRANT ALL ON \`t${id}\\_tv\`.* TO 'u${id}_tv'@'%'" || exit 1
done
sqlr "CREATE DATABASE t905_gst; CREATE TABLE t905_gst.x (a INT)" || exit 1
sqlr "CREATE DATABASE endolite; CREATE TABLE endolite.x (a INT)" || exit 1

R="$T/backups"
mkdir -p "$R/t901_tv"
printf 'old' | gzip > "$R/t901_tv/t901_tv-20000101-0000.sql.gz"; touch -d '15 days ago' "$R/t901_tv/t901_tv-20000101-0000.sql.gz"
printf 'recent' | gzip > "$R/t901_tv/t901_tv-20000102-0000.sql.gz"; touch -d '13 days ago' "$R/t901_tv/t901_tv-20000102-0000.sql.gz"
# final dumps of deleted tenants: kept 45 days (R10)
mkdir -p "$R/deleted"
printf 'old' | gzip > "$R/deleted/t950_tv-20000101-0000.sql.gz"; touch -d '46 days ago' "$R/deleted/t950_tv-20000101-0000.sql.gz"
printf 'kept' | gzip > "$R/deleted/t951_tv-20000101-0000.sql.gz"; touch -d '44 days ago' "$R/deleted/t951_tv-20000101-0000.sql.gz"

cat > "$T/report.sh" <<'EOF'
if [ "${1:-}" = --pending-deletes ]; then cat "$PENDING_FILE"; exit 0; fi
cat >> "$REPORT_LOG"
EOF
# dump wrapper: the real mariadb-dump, except it fails for $FAIL_DB and exits 0 with no output for $EMPTY_DB
cat > "$T/dump.sh" <<'EOF'
for a; do db=$a; done
if [ -n "${FAIL_DB:-}" ] && [ "$db" = "$FAIL_DB" ]; then echo "dump: simulated failure for $db" >&2; exit 2; fi
if [ -n "${EMPTY_DB:-}" ] && [ "$db" = "$EMPTY_DB" ]; then exit 0; fi
exec "$BIN/mariadb-dump.exe" --defaults-extra-file="$ROOT_CNF" "$@"
EOF
export BIN ROOT_CNF PENDING_FILE="$T/pending" REPORT_LOG="$T/report.log"
run_script() {
  : > "$REPORT_LOG"
  ENGINES=tv TV_DUMP="sh '$T/dump.sh'" TV_SQL="'$BIN/mariadb.exe' --defaults-extra-file='$ROOT_CNF'" DUMP=false SQL=false REPORT="sh '$T/report.sh'" \
    BACKUP_ROOT="$R" bash "$SCRIPT" >"$T/out.log" 2>&1
}

# --- run 1: everything works; t902 has a delete request
echo t902_tv > "$T/pending"
run_script; RC=$?
check "run 1 exits 0" '[ $RC -eq 0 ]'; [ $RC -eq 0 ] || cat "$T/out.log"
F1=$(newest "$R/t901_tv" t901_tv); F2=$(newest "$R/t902_tv" t902_tv)
check "t901_tv dumped today" '[ -n "$F1" ] && [ "$F1" != t901_tv-20000102-0000.sql.gz ] && has_marker "$R/t901_tv/$F1" marker-901'
check "t902_tv regular dumps and folder removed after its delete" '[ -z "$F2" ] && [ ! -e "$R/t902_tv" ]'
check "a t<id>_gst database is not dumped by the tv engine" '[ ! -e "$R/t905_gst" ]'
check "endolite not dumped" '[ ! -e "$R/endolite" ] && ! ls -R "$R" | grep -q endolite'
check "file older than 14 days pruned" '[ ! -e "$R/t901_tv/t901_tv-20000101-0000.sql.gz" ]'
check "file 13 days old kept" '[ -e "$R/t901_tv/t901_tv-20000102-0000.sql.gz" ]'
probe="$T/probe"; : > "$probe"; chmod 600 "$probe"
if [ "$(stat -c %a "$probe")" = 600 ]; then   # Windows (NTFS) has no unix modes: checked on Linux only
  check "dump mode 600" '[ "$(stat -c %a "$R/t901_tv/$F1")" = 600 ]'
fi
FD=$(newest "$R/deleted" t902_tv)
check "final dump of t902_tv in deleted/ (the last copy)" 'has_marker "$R/deleted/$FD" marker-902'
check "t902_tv and u902_tv dropped" '! has_db t902_tv && ! has_user u902_tv'
check "t901_tv, u901_tv, endolite untouched" 'has_db t901_tv && has_user u901_tv && has_db endolite'
check "sizes reported for both tenants" 'grep -Eq "^\{\"db\":\"t901_tv\",\"size_mb\":[0-9.]+,\"backup_at\":[0-9]+\}$" "$REPORT_LOG" && grep -q "\"db\":\"t902_tv\",\"size_mb\"" "$REPORT_LOG"'
check "t902_tv reported deleted" 'grep -qx "{\"db\":\"t902_tv\",\"deleted\":true}" "$REPORT_LOG"'
check "endolite not reported" '! grep -q endolite "$REPORT_LOG"'

# --- run 2: dumps of t901 fail and t901 has a delete request; t903 is new
sqlr "CREATE DATABASE t903_tv; CREATE TABLE t903_tv.parties (name VARCHAR(40)); INSERT INTO t903_tv.parties VALUES ('marker-903')" || exit 1
echo t901_tv > "$T/pending"
FAIL_DB=t901_tv run_script; RC=$?
check "run 2 exits non-zero" '[ $RC -ne 0 ]'
F3=$(newest "$R/t903_tv" t903_tv)
check "t903_tv still dumped after t901_tv failed" 'has_marker "$R/t903_tv/$F3" marker-903'
check "t903_tv reported, t901_tv not" 'grep -q "\"db\":\"t903_tv\",\"size_mb\"" "$REPORT_LOG" && ! grep -q t901_tv "$REPORT_LOG"'
check "t901_tv not dropped without a final dump" 'has_db t901_tv && has_user u901_tv && [ -z "$(newest "$R/deleted" t901_tv)" ]'
check "no partial files left" '[ -z "$(find "$R" -name "*.part")" ]'

# --- run 3: a pending delete for a database that is already gone (dropped, report lost) is reported again
echo t902_tv > "$T/pending"
mkdir -p "$R/t902_tv"; printf 'stale' | gzip > "$R/t902_tv/t902_tv-20000103-0000.sql.gz"   # left by a run cut off after the drop
run_script; RC=$?
check "run 3 exits 0 and re-reports t902_tv deleted" '[ $RC -eq 0 ] && grep -qx "{\"db\":\"t902_tv\",\"deleted\":true}" "$REPORT_LOG"'
check "run 3 removes leftover t902_tv dumps, keeps the deleted/ final dump" '[ ! -e "$R/t902_tv" ] && has_marker "$R/deleted/$FD" marker-902'

# --- run 4: the dump "succeeds" (exit 0) but writes nothing; t901 has a delete request
echo t901_tv > "$T/pending"
EMPTY_DB=t901_tv run_script; RC=$?
check "run 4 (empty dump) exits non-zero" '[ $RC -ne 0 ]'
check "empty dump logged as FAIL" 'grep -q "FAIL delete t901_tv: final dump failed" "$T/out.log" && grep -q "FAIL dump t901_tv" "$T/out.log"'
check "empty dump: t901_tv not dropped, nothing kept" 'has_db t901_tv && has_user u901_tv && [ -z "$(newest "$R/deleted" t901_tv)" ] && ! grep -q t901_tv "$REPORT_LOG"'
check "deleted/ final dump 46 days old pruned, 44 days old kept" '[ ! -e "$R/deleted/t950_tv-20000101-0000.sql.gz" ] && [ -e "$R/deleted/t951_tv-20000101-0000.sql.gz" ]'

# --- run 5: bad names in the delete requests are refused one by one, nothing is dropped
printf '%s\n' endolite 't1_tv; DROP DATABASE endolite' 't9*_tv' 't90?_tv' ' t901_tv' > "$T/pending"
run_script; RC=$?
check "run 5 (bad names) exits non-zero" '[ $RC -ne 0 ] && [ "$(grep -c "FAIL bad delete request name" "$T/out.log")" = 5 ]'
check "bad names: nothing dropped or reported deleted" 'has_db endolite && has_db t901_tv && has_db t903_tv && has_user u901_tv && ! grep -q deleted "$REPORT_LOG"'

sqlr "DROP DATABASE IF EXISTS t901_tv; DROP DATABASE IF EXISTS t903_tv; DROP DATABASE IF EXISTS endolite; DROP DATABASE IF EXISTS t905_gst; DROP USER IF EXISTS 'u901_tv'@'%'"
echo "backup: $PASS passed, $FAIL failed"
[ $FAIL -eq 0 ]
