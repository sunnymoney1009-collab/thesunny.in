#!/bin/bash
# The hr engine of deploy/tools/tenant-backup.sh against the throwaway Postgres 16 cluster of tests/hr/run.sh
# (trust auth, 127.0.0.1:$PGPORT; never the server). ENGINES=hr, so the gst engine (tests/gst) is not run here.
# HR_SQL/HR_DUMP point at the local psql/pg_dump, REPORT at a fake that logs the JSON lines and answers
# --pending-deletes from a file, BACKUP_ROOT and HR_UPLOADS_ROOT at scratch dirs.
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
SCRIPT="$HERE/../../deploy/tools/tenant-backup.sh"
: "${PG_BIN:?run through tests/hr/run.sh}" "${PGPORT:?run through tests/hr/run.sh}"
T=$(mktemp -d "${TMPDIR:-/tmp}/hr-backup-XXXXXX") || exit 1
SLEEPER=""
trap '[ -n "$SLEEPER" ] && kill "$SLEEPER" 2>/dev/null; rm -rf "$T"' EXIT
PASS=0; FAIL=0
ok()  { echo "PASS hr backup: $1"; PASS=$((PASS + 1)); }
bad() { echo "FAIL hr backup: $1"; FAIL=$((FAIL + 1)); }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }

PSQL="$PG_BIN/psql"
q() { "$PSQL" -X -q -At -v ON_ERROR_STOP=1 -h 127.0.0.1 -p "$PGPORT" -U postgres -d "${2:-postgres}" -c "$1" | tr -d '\r'; }
has_db()   { [ "$(q "SELECT count(*) FROM pg_database WHERE datname = '$1'")" = 1 ]; }
has_role() { [ "$(q "SELECT count(*) FROM pg_roles WHERE rolname = '$1'")" = 1 ]; }
newest()   { ls -1 "$1" 2>/dev/null | grep -E "^$2-[0-9]{8}-[0-9]{4}\.sql\.gz$" | sort | tail -1; }
newest_up() { ls -1 "$1" 2>/dev/null | grep -E "^$2-uploads-[0-9]{8}-[0-9]{4}\.tar\.gz$" | sort | tail -1; }
has_marker() { [ -n "$1" ] && gzip -dc "$1" 2>/dev/null | grep -q "$2"; }
trailer()  { gzip -dc "$1" | tail -n 5 | tr -d '\r' | grep -qx -- '-- PostgreSQL database dump complete'; }
tar_has()  { [ -n "$1" ] && gzip -dc "$1" | tar -tf - 2>/dev/null | tr -d '\r' | grep -qx "$2"; }

# fixtures: two tenant databases owned by their own roles, plus hrms_demo (and the built-in postgres)
for id in 1 2; do
  q "CREATE ROLE u${id}_hr LOGIN PASSWORD 'x$id'" && q "CREATE DATABASE t${id}_hr OWNER u${id}_hr" \
    && q "REVOKE CONNECT, TEMP ON DATABASE t${id}_hr FROM PUBLIC" \
    && q "SET ROLE u${id}_hr; CREATE TABLE employees (name text); INSERT INTO employees VALUES ('marker-$id')" "t${id}_hr" || exit 1
done
q "CREATE DATABASE hrms_demo" && q "CREATE TABLE x (a text); INSERT INTO x VALUES ('demo-marker')" hrms_demo || exit 1

U="$T/hr-uploads"
mkdir -p "$U/t1/photos" "$U/t2"
echo up-1 > "$U/t1/photos/a.jpg"; echo up-2 > "$U/t2/doc.pdf"

R="$T/backups"
mkdir -p "$R/t1_hr" "$R/deleted"
for f in t1_hr-20000101-0000.sql.gz t1_hr-uploads-20000101-0000.tar.gz; do printf old | gzip > "$R/t1_hr/$f"; touch -d '15 days ago' "$R/t1_hr/$f"; done
for f in t1_hr-20000102-0000.sql.gz t1_hr-uploads-20000102-0000.tar.gz; do printf recent | gzip > "$R/t1_hr/$f"; touch -d '13 days ago' "$R/t1_hr/$f"; done
for f in t950_hr-20000101-0000.sql.gz t950_hr-uploads-20000101-0000.tar.gz; do printf old | gzip > "$R/deleted/$f"; touch -d '46 days ago' "$R/deleted/$f"; done
for f in t951_hr-20000101-0000.sql.gz t951_hr-uploads-20000101-0000.tar.gz; do printf kept | gzip > "$R/deleted/$f"; touch -d '44 days ago' "$R/deleted/$f"; done

cat > "$T/report.sh" <<'EOF'
if [ "${1:-}" = --pending-deletes ]; then cat "$PENDING_FILE"; exit 0; fi
cat >> "$REPORT_LOG"
EOF
# dump wrapper: the real pg_dump, except it fails for $FAIL_DB and is cut off after 20 lines (exit 0) for $TRUNC_DB
cat > "$T/dump.sh" <<'EOF'
for a; do db=$a; done
if [ -n "${FAIL_DB:-}" ] && [ "$db" = "$FAIL_DB" ]; then echo "dump: simulated failure for $db" >&2; exit 2; fi
if [ -n "${TRUNC_DB:-}" ] && [ "$db" = "$TRUNC_DB" ]; then "$PG_BIN/pg_dump" -h 127.0.0.1 -p "$PGPORT" -U postgres "$@" | head -n 20; exit 0; fi
exec "$PG_BIN/pg_dump" -h 127.0.0.1 -p "$PGPORT" -U postgres "$@"
EOF
export PG_BIN PGPORT PENDING_FILE="$T/pending" REPORT_LOG="$T/report.log"
run_script() {
  : > "$REPORT_LOG"
  ENGINES=hr HR_DUMP="sh '$T/dump.sh'" HR_SQL="'$PSQL' -h 127.0.0.1 -p $PGPORT -U postgres" REPORT="sh '$T/report.sh'" \
    BACKUP_ROOT="$R" HR_UPLOADS_ROOT="$U" bash "$SCRIPT" >"$T/out.log" 2>&1
}

# --- run 1: everything works; t2_hr has a delete request and a session still connected to it
echo t2_hr > "$T/pending"
"$PSQL" -X -q -h 127.0.0.1 -p "$PGPORT" -U u2_hr -d t2_hr -c "SELECT pg_sleep(60)" >/dev/null 2>&1 &
SLEEPER=$!
i=0; until [ "$(q "SELECT count(*) FROM pg_stat_activity WHERE datname = 't2_hr'")" != 0 ] || [ $i -gt 40 ]; do sleep 0.25; i=$((i + 1)); done
run_script; RC=$?
check "run 1 exits 0" '[ $RC -eq 0 ]'; [ $RC -eq 0 ] || cat "$T/out.log"
F1=$(newest "$R/t1_hr" t1_hr); U1=$(newest_up "$R/t1_hr" t1_hr)
check "t1_hr dumped today with its data" '[ -n "$F1" ] && [ "$F1" != t1_hr-20000102-0000.sql.gz ] && has_marker "$R/t1_hr/$F1" marker-1'
check "t1_hr dump ends with the pg_dump completion trailer" 'trailer "$R/t1_hr/$F1"'
check "t1_hr dump has no owner statements" '! gzip -dc "$R/t1_hr/$F1" | grep -q "OWNER TO"'
check "t1 uploads tarred next to the dump" '[ -n "$U1" ] && [ "$U1" != t1_hr-uploads-20000102-0000.tar.gz ] && tar_has "$R/t1_hr/$U1" t1/photos/a.jpg'
probe="$T/probe"; : > "$probe"; chmod 600 "$probe"
if [ "$(stat -c %a "$probe")" = 600 ]; then   # Windows (NTFS) has no unix modes: checked on Linux only
  check "dump and uploads tar mode 600" '[ "$(stat -c %a "$R/t1_hr/$F1")" = 600 ] && [ "$(stat -c %a "$R/t1_hr/$U1")" = 600 ]'
fi
check "dump and uploads tar older than 14 days pruned" '[ ! -e "$R/t1_hr/t1_hr-20000101-0000.sql.gz" ] && [ ! -e "$R/t1_hr/t1_hr-uploads-20000101-0000.tar.gz" ]'
check "dump and uploads tar 13 days old kept" '[ -e "$R/t1_hr/t1_hr-20000102-0000.sql.gz" ] && [ -e "$R/t1_hr/t1_hr-uploads-20000102-0000.tar.gz" ]'
check "hrms_demo and postgres not dumped or reported" '! ls -R "$R" | grep -Eq "hrms_demo|postgres" && ! grep -Eq "hrms_demo|postgres" "$REPORT_LOG"'
FD=$(newest "$R/deleted" t2_hr); UD=$(newest_up "$R/deleted" t2_hr)
check "final dump of t2_hr in deleted/ (complete)" 'has_marker "$R/deleted/$FD" marker-2 && trailer "$R/deleted/$FD"'
check "final uploads tar of t2 in deleted/" 'tar_has "$R/deleted/$UD" t2/doc.pdf'
check "t2_hr dropped despite an open session, u2_hr dropped" '! has_db t2_hr && ! has_role u2_hr'
check "t2 uploads folder and regular t2_hr folder removed" '[ ! -e "$U/t2" ] && [ ! -e "$R/t2_hr" ]'
check "t1_hr, u1_hr, hrms_demo, t1 uploads untouched" 'has_db t1_hr && has_role u1_hr && has_db hrms_demo && [ -e "$U/t1/photos/a.jpg" ]'
check "sizes reported for both tenants" 'grep -Eq "^\{\"db\":\"t1_hr\",\"size_mb\":[0-9.]+,\"backup_at\":[0-9]+\}$" "$REPORT_LOG" && grep -q "\"db\":\"t2_hr\",\"size_mb\"" "$REPORT_LOG"'
check "t2_hr reported deleted" 'grep -qx "{\"db\":\"t2_hr\",\"deleted\":true}" "$REPORT_LOG"'
check "deleted/ files 46 days old pruned, 44 days old kept" '[ ! -e "$R/deleted/t950_hr-20000101-0000.sql.gz" ] && [ ! -e "$R/deleted/t950_hr-uploads-20000101-0000.tar.gz" ] && [ -e "$R/deleted/t951_hr-20000101-0000.sql.gz" ] && [ -e "$R/deleted/t951_hr-uploads-20000101-0000.tar.gz" ]'

# --- run 2: the dump of t1_hr is cut off (exit 0, no trailer) and t1_hr has a delete request; t3_hr is new
q "CREATE ROLE u3_hr LOGIN" && q "CREATE DATABASE t3_hr OWNER u3_hr" && q "SET ROLE u3_hr; CREATE TABLE e (n text); INSERT INTO e VALUES ('marker-3')" t3_hr || exit 1
echo t1_hr > "$T/pending"
before=$(ls -1 "$R/t1_hr" | sort)
TRUNC_DB=t1_hr run_script; RC=$?
check "run 2 (truncated dump) exits non-zero" '[ $RC -ne 0 ]'
check "truncated dump logged as incomplete and FAIL" 'grep -q "dump of t1_hr is incomplete" "$T/out.log" && grep -q "FAIL dump t1_hr" "$T/out.log" && grep -q "FAIL delete t1_hr: final dump failed" "$T/out.log"'
check "truncated dump discarded, nothing new kept for t1_hr" '[ "$(ls -1 "$R/t1_hr" | sort)" = "$before" ] && [ -z "$(newest "$R/deleted" t1_hr)" ]'
check "t1_hr not dropped without a final dump" 'has_db t1_hr && has_role u1_hr && [ -e "$U/t1/photos/a.jpg" ] && ! grep -q t1_hr "$REPORT_LOG"'
F3=$(newest "$R/t3_hr" t3_hr)
check "t3_hr (no uploads folder) still dumped and reported" 'has_marker "$R/t3_hr/$F3" marker-3 && [ -z "$(newest_up "$R/t3_hr" t3_hr)" ] && grep -q "\"db\":\"t3_hr\",\"size_mb\"" "$REPORT_LOG"'
check "no partial files left" '[ -z "$(find "$R" -name "*.part")" ]'

# --- run 3: pg_dump fails outright for t3_hr; the others still run
echo > "$T/pending"
FAIL_DB=t3_hr run_script; RC=$?
check "run 3 (failed dump) exits non-zero, t1_hr still reported" '[ $RC -ne 0 ] && grep -q "FAIL dump t3_hr" "$T/out.log" && grep -q "\"db\":\"t1_hr\",\"size_mb\"" "$REPORT_LOG" && ! grep -q t3_hr "$REPORT_LOG"'

# --- run 4: a pending delete for a database that is already gone (dropped, report lost) is reported again
echo t2_hr > "$T/pending"
run_script; RC=$?
check "run 4 exits 0 and re-reports t2_hr deleted, keeps deleted/ copies" '[ $RC -eq 0 ] && grep -qx "{\"db\":\"t2_hr\",\"deleted\":true}" "$REPORT_LOG" && has_marker "$R/deleted/$FD" marker-2 && [ -e "$R/deleted/$UD" ]'

# --- run 5: bad names in the delete requests are refused one by one, nothing is dropped
printf '%s\n' hrms_demo postgres t1_hrx 't1_hr; DROP DATABASE hrms_demo' 't*_hr' ' t1_hr' u1_hr > "$T/pending"
run_script; RC=$?
check "run 5 (bad names) exits non-zero" '[ $RC -ne 0 ] && [ "$(grep -c "FAIL bad delete request name" "$T/out.log")" = 7 ]'
check "bad names: nothing dropped or reported deleted" 'has_db hrms_demo && has_db t1_hr && has_db t3_hr && has_role u1_hr && ! grep -q deleted "$REPORT_LOG"'

[ -n "$SLEEPER" ] && kill "$SLEEPER" 2>/dev/null; SLEEPER=""
q "DROP DATABASE IF EXISTS t1_hr WITH (FORCE)"; q "DROP DATABASE IF EXISTS t3_hr WITH (FORCE)"; q "DROP DATABASE IF EXISTS hrms_demo WITH (FORCE)"
q "DROP ROLE IF EXISTS u1_hr"; q "DROP ROLE IF EXISTS u3_hr"
echo "hr backup: $PASS passed, $FAIL failed"
[ $FAIL -eq 0 ]
