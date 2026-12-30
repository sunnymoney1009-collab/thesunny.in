#!/bin/sh
# HRMS real-mode tests against a throwaway Postgres 16 cluster.
# initdb into a fresh temp dir, port 55433, trust auth, listening on 127.0.0.1 only; the cluster is
# stopped and deleted on exit. It never touches an installed Postgres service or its data directory.
set -eu

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
SERVER="$ROOT/demos/hrms/server"
PORT=55433

# Postgres 16 binaries: PG_BIN, else the local Windows install, else whatever is on PATH.
if [ -n "${PG_BIN:-}" ]; then :
elif [ -x "C:/Program Files/PostgreSQL/16/bin/initdb.exe" ]; then PG_BIN="C:/Program Files/PostgreSQL/16/bin"
else PG_BIN=$(dirname "$(command -v initdb)")
fi

TMP=$(mktemp -d)
DATA="$TMP/data"
SECRETS="$TMP/secrets"
STARTED=0

cleanup() {
  if [ "$STARTED" = 1 ]; then "$PG_BIN/pg_ctl" -D "$DATA" -m fast -w stop >/dev/null 2>&1 || true; fi
  rm -rf "$TMP"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

"$PG_BIN/initdb" -U postgres -A trust -E UTF8 --locale=C -D "$DATA" >"$TMP/initdb.log" 2>&1 || { cat "$TMP/initdb.log"; exit 1; }
{
  echo "listen_addresses = '127.0.0.1'"
  echo "unix_socket_directories = ''"
  echo "fsync = off"
} >>"$DATA/postgresql.conf"
STARTED=1
"$PG_BIN/pg_ctl" -D "$DATA" -o "-p $PORT" -l "$TMP/pg.log" -w start >/dev/null || { cat "$TMP/pg.log"; exit 1; }

# Test secrets (65 bytes each: 64 hex + newline, as in production). Never printed.
mkdir -p "$SECRETS"
for f in hr-master.key hr-prov.pass sso-hrms.key; do
  node -e "process.stdout.write(require('crypto').randomBytes(32).toString('hex') + '\n')" >"$SECRETS/$f"
done

# hr_prov, created by the same init script Docker's postgres entrypoint runs on Oracle. That script reads only
# /run/secrets/hr-prov.pass (no env hook under deploy/), so a temp copy points that one path at the scratch secrets.
PG_PATH=$PG_BIN; command -v cygpath >/dev/null 2>&1 && PG_PATH=$(cygpath -u "$PG_BIN")
sed "s#/run/secrets/hr-prov\.pass#$SECRETS/hr-prov.pass#" "$ROOT/deploy/hr-db-init/01-prov.sh" >"$TMP/01-prov.sh"
grep -q "$SECRETS/hr-prov.pass" "$TMP/01-prov.sh" || { echo "01-prov.sh: secret path not found" >&2; exit 1; }
PATH="$PG_PATH:$PATH" PGHOST=127.0.0.1 PGPORT=$PORT POSTGRES_USER=postgres sh "$TMP/01-prov.sh" >/dev/null

[ -d "$SERVER/node_modules" ] || (cd "$SERVER" && npm ci --no-audit --no-fund)

# pg_dump (tenant export) is spawned from PATH
export DB_HOST=127.0.0.1 DB_PORT=$PORT HR_SECRETS_DIR="$SECRETS" PG_BIN PATH="$PG_PATH:$PATH"
unset HRMS_MODE DB_NAME DB_USER DB_PASSWORD || true
cd "$ROOT"
RC=0
node --test "tests/hr/*.test.js" || RC=1
# the hr engine of the nightly tenant backup script (deploy/tools/tenant-backup.sh) against the same cluster
PG_BIN="$PG_BIN" PGPORT=$PORT bash "$ROOT/tests/hr/backup_script_test.sh" || RC=1
exit $RC
