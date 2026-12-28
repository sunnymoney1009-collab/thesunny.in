#!/bin/sh
# Nightly copy of the AI Marketing Agent databases (root cron 02:35): the owner's marketing.sqlite and every member
# workspace data/mkt/w<N>.sqlite. VACUUM INTO gives a consistent copy while the worker runs.
# Keeps 14 days in /opt/thesunny/backups/marketing (root only). Media files are not copied (re-renderable).
set -eu
DIR=/opt/thesunny/backups/marketing
mkdir -p "$DIR"; chmod 700 "$DIR"
D=$(date +%Y%m%d)
# $1 = source path inside the php container, $2 = backup name
copy_db() {
  docker exec thesunny-php php -r '$f="/var/www/data/mkt-backup.sqlite"; @unlink($f); $d=new PDO("sqlite:".$argv[1]); $d->exec("VACUUM INTO \"$f\"");' "$1"
  mv /opt/thesunny/data/mkt-backup.sqlite "$DIR/$2-$D.sqlite"
  chmod 600 "$DIR/$2-$D.sqlite"
}
copy_db /var/www/data/marketing.sqlite marketing
for f in /opt/thesunny/data/mkt/w*.sqlite; do
  [ -e "$f" ] || continue
  n=$(basename "$f" .sqlite)
  copy_db "/var/www/data/mkt/$n.sqlite" "marketing-$n"
done
find "$DIR" -name 'marketing-*.sqlite' -mtime +14 -delete
echo "$(date '+%F %T') marketing backup ok $(wc -c < "$DIR/marketing-$D.sqlite") bytes"
