#!/bin/sh
# GST Bill real-mode tests against a throwaway local MariaDB (EILHO, Windows + Git Bash).
# Starts mariadbd on 127.0.0.1:3317 with a scratch datadir outside the repo, creates gst_prov with random
# passwords in a scratch secrets dir, runs tests/gst/run.php [filter] and (without a filter) the tenant backup
# script test tests/gst/backup_script_test.sh, then stops only the server it started.
# Usage: sh tests/gst/run.sh [test-name-filter]
set -u
BIN="${MARIADB_BIN:-C:/Program Files/MariaDB 12.3/bin}"
PORT=3317
HERE=$(cd "$(dirname "$0")" && pwd)
SCRATCH=$(mktemp -d "${TMPDIR:-/tmp}/gst-test-XXXXXX") || exit 1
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
printf '%s' "$PROVPW" > "$SCRATCH/secrets/gst-prov.pass"
rand > "$SCRATCH/secrets/gst-master.key"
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

"$BIN/mariadb.exe" --defaults-extra-file="$W/root.cnf" <<SQL || { echo "could not create gst_prov" >&2; exit 1; }
CREATE USER 'gst_prov'@'%' IDENTIFIED BY '$PROVPW';
GRANT ALL ON \`t%\`.* TO 'gst_prov'@'%' WITH GRANT OPTION;
GRANT CREATE USER ON *.* TO 'gst_prov'@'%';
SQL

GST_MODE=real GST_DB_HOST=127.0.0.1 GST_DB_PORT=$PORT GST_SECRETS_DIR="$W/secrets" \
  php -d extension_dir=C:/php/ext -d extension=pdo_mysql -d extension=openssl -d extension=mbstring \
      -d session.save_path="$W/sess" "$HERE/run.php" "$@"
RC=$?
if [ $# -eq 0 ] || [ "$1" = backup ]; then
  BIN="$BIN" ROOT_CNF="$W/root.cnf" bash "$HERE/backup_script_test.sh" || RC=1
fi
exit $RC
