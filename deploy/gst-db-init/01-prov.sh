#!/bin/bash
# thesunny-gst-db first start only (docker-entrypoint-initdb.d runs this once, on an empty datadir).
# Creates gst_prov, the account the GST Bill real app uses to provision tenants (demos/gst-bill/app/inc/tenant.php):
# ALL on the `t%` databases WITH GRANT OPTION (create t<id>_gst, grant it to u<id>_gst) + CREATE USER.
# The entrypoint sources this file (it is not executable), so docker_process_sql runs as root over the socket
# with the root password from MARIADB_ROOT_PASSWORD_FILE. The password itself comes from the secret file and is
# never echoed; it must be plain hex/alnum (openssl rand -hex 32) so it is safe inside the SQL string literal.
gst_prov_pass="$(cat /run/secrets/gst-prov.pass)"
gst_prov_pass="${gst_prov_pass//[$'\r\n ']/}"
if ! [[ $gst_prov_pass =~ ^[A-Za-z0-9]{32,}$ ]]; then
  echo "01-prov.sh: /run/secrets/gst-prov.pass must be 32+ letters/digits" >&2
  exit 1
fi
if ! declare -F docker_process_sql >/dev/null; then   # run, not sourced (file copied with the exec bit)
  docker_process_sql() { MYSQL_PWD="$(cat /run/secrets/gst-db-root.pass)" mariadb --protocol=socket -uroot -hlocalhost "$@"; }
fi
docker_process_sql <<SQL
CREATE USER IF NOT EXISTS 'gst_prov'@'%' IDENTIFIED BY '$gst_prov_pass';
GRANT ALL ON \`t%\`.* TO 'gst_prov'@'%' WITH GRANT OPTION;
GRANT CREATE USER ON *.* TO 'gst_prov'@'%';
SQL
unset gst_prov_pass
echo "01-prov.sh: gst_prov created"
