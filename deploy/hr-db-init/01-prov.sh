#!/bin/sh
# thesunny-hr-db first start only (docker-entrypoint-initdb.d runs this once, on an empty datadir, as the postgres
# superuser with psql available; sourced when not executable, so it never calls `set` and only exits on failure).
# Creates hr_prov, the account the HRMS real app uses to provision tenants (demos/hrms/server/src/tenant/provision.js):
# LOGIN CREATEDB CREATEROLE, and createrole_self_grant = 'set, inherit' so it may SET ROLE to the u<id>_hr roles it
# creates (needed for CREATE DATABASE ... OWNER on PG16).
# The password comes from the secret file and is never echoed: it is passed as a psql variable and quoted by :'pw'.
# The secret path is fixed (no env hook under deploy/); tests/hr/run.sh runs a copy with that one path rewritten.
hr_prov_pass="$(tr -d '\r\n ' <"/run/secrets/hr-prov.pass" 2>/dev/null)"
if ! printf '%s' "$hr_prov_pass" | grep -Eq '^[A-Za-z0-9]{32,}$'; then
  unset hr_prov_pass
  echo "01-prov.sh: hr-prov.pass must be 32+ letters/digits" >&2
  exit 1
fi
psql -q -X -v ON_ERROR_STOP=1 --no-password --username "${POSTGRES_USER:-postgres}" --dbname postgres \
  -v pw="$hr_prov_pass" <<'SQL' || { unset hr_prov_pass; echo "01-prov.sh: creating hr_prov failed" >&2; exit 1; }
SELECT 'CREATE ROLE hr_prov' WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'hr_prov') \gexec
ALTER ROLE hr_prov LOGIN CREATEDB CREATEROLE PASSWORD :'pw';
ALTER ROLE hr_prov SET createrole_self_grant = 'set, inherit';
SQL
unset hr_prov_pass
echo "01-prov.sh: hr_prov created"
