#!/bin/sh
# TVIEW real-mode tests against a throwaway local MariaDB (EILHO, Windows + Git Bash).
# Starts mariadbd on 127.0.0.1:3318 (the GST suite uses 3317) with a scratch datadir outside the repo and a random
# root password in <scratch>/root.pass, creates tv_prov by running a copy of deploy/tv-db-init/01-prov.sh, writes random secrets
# (tv-prov.pass, tv-master.key, sso.key) to a scratch secrets dir, runs tests/tv/run.php [filter], then stops only
# the mariadbd it started and removes only its own scratch dir.
# Usage: sh tests/tv/run.sh [test-name-filter]  (then tests/tv/agent_test.sh, unless the filter names other tests)
set -u
BIN="${MARIADB_BIN:-C:/Program Files/MariaDB 12.3/bin}"
PORT=3318
HERE=$(cd "$(dirname "$0")" && pwd)
SCRATCH=$(mktemp -d "${TMPDIR:-/tmp}/tv-test-XXXXXX") || exit 1
W=$(cygpath -m "$SCRATCH" 2>/dev/null || echo "$SCRATCH")
PID=""

cleanup() {
  if [ -n "$PID" ] && kill -0 "$PID" 2>/dev/null; then
    "$BIN/mariadb-admin.exe" --defaults-extra-file="$W/root.cnf" --connect-timeout=5 shutdown >/dev/null 2>&1
    i=0; while kill -0 "$PID" 2>/dev/null && [ $i -lt 40 ]; do sleep 0.25; i=$((i + 1)); done
    kill "$PID" 2>/dev/null
    wait "$PID" 2>/dev/null
  fi
  rm -rf "$SCRATCH"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

rand() { php -r 'echo bin2hex(random_bytes(24));'; }
mkdir -p "$SCRATCH/secrets" "$SCRATCH/sess" && chmod 700 "$SCRATCH/secrets"
ROOTPW=$(rand); PROVPW=$(rand)
printf '%s' "$ROOTPW" > "$SCRATCH/root.pass"
printf '%s' "$PROVPW" > "$SCRATCH/secrets/tv-prov.pass"
rand > "$SCRATCH/secrets/tv-master.key"
rand > "$SCRATCH/secrets/sso.key"
printf '[client]\nuser=root\npassword=%s\nhost=127.0.0.1\nport=%s\n' "$ROOTPW" "$PORT" > "$SCRATCH/root.cnf"

if "$BIN/mariadb-admin.exe" --no-defaults -h127.0.0.1 -P$PORT --connect-timeout=2 ping >/dev/null 2>&1; then
  echo "port $PORT is already in use - stop that server first" >&2; exit 1
fi
"$BIN/mariadb-install-db.exe" --datadir="$W/data" --port=$PORT --password="$ROOTPW" --silent >"$SCRATCH/install.log" 2>&1 \
  || { echo "mariadb-install-db failed:" >&2; cat "$SCRATCH/install.log" >&2; exit 1; }
"$BIN/mariadbd.exe" --no-defaults --datadir="$W/data" --port=$PORT --bind-address=127.0.0.1 --console >"$SCRATCH/server.log" 2>&1 &
PID=$!

i=0
until "$BIN/mariadb.exe" --defaults-extra-file="$W/root.cnf" -e 'SELECT 1' >/dev/null 2>&1; do
  i=$((i + 1))
  if [ $i -gt 120 ] || ! kill -0 "$PID" 2>/dev/null; then echo "mariadbd did not start:" >&2; tail -20 "$SCRATCH/server.log" >&2; exit 1; fi
  sleep 0.25
done

# tv_prov, created by the same init script Docker's mariadb entrypoint runs on Oracle (deploy/tv-db-init/01-prov.sh).
# It reads only /run/secrets/tv-prov.pass (no env hook under deploy/), so a temp copy points that one path at the
# scratch secrets; docker_process_sql (defined by the entrypoint on Oracle) is a root client on the test server.
sed "s#/run/secrets/tv-prov\.pass#$W/secrets/tv-prov.pass#" "$HERE/../../deploy/tv-db-init/01-prov.sh" >"$SCRATCH/01-prov.sh"
grep -q "$W/secrets/tv-prov.pass" "$SCRATCH/01-prov.sh" || { echo "01-prov.sh: secret path not found" >&2; exit 1; }
cat >"$SCRATCH/run-init.sh" <<INIT
docker_process_sql() { "$BIN/mariadb.exe" --defaults-extra-file="$W/root.cnf" "\$@"; }
. "$W/01-prov.sh"
INIT
bash "$SCRATCH/run-init.sh" >/dev/null || { echo "could not create tv_prov (deploy/tv-db-init/01-prov.sh)" >&2; exit 1; }

TVIEW_MODE=real TV_DB_HOST=127.0.0.1 TV_DB_PORT=$PORT TV_SECRETS_DIR="$W/secrets" TV_TEST_SCRATCH="$W" \
  php -d extension_dir=C:/php/ext -d extension=pdo_mysql -d extension=openssl -d extension=mbstring \
      -d session.save_path="$W/sess" "$HERE/run.php" "$@"
RC=$?

# The tv engine of the nightly tenant backup script, against the same server
if [ $# -eq 0 ] || [ "$1" = backup ]; then
  BIN="$BIN" ROOT_CNF="$W/root.cnf" bash "$HERE/backup_script_test.sh" || RC=1
fi

# The Tally Connector agent (Windows PowerShell + fake Tally): skipped only when a filter names other tests.
case "${1:-agent}" in
  *agent*)
    TVIEW_MODE=real TV_DB_HOST=127.0.0.1 TV_DB_PORT=$PORT TV_SECRETS_DIR="$W/secrets" TV_TEST_SCRATCH="$W" \
      sh "$HERE/agent_test.sh" || RC=1
    ;;
esac
exit $RC
