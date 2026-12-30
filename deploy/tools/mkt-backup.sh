#!/bin/sh
# Nightly copy of the AI Marketing Agent database (root cron 02:35). VACUUM INTO gives a consistent copy while the
# worker runs. Keeps 14 days in /opt/thesunny/backups/marketing (root only). Media files are not copied (re-renderable).
set -eu
DIR=/opt/thesunny/backups/marketing
mkdir -p "$DIR"; chmod 700 "$DIR"
D=$(date +%Y%m%d)
docker exec thesunny-php php -r '$f="/var/www/data/mkt-backup.sqlite"; @unlink($f); $d=new PDO("sqlite:/var/www/data/marketing.sqlite"); $d->exec("VACUUM INTO \"$f\"");'
mv /opt/thesunny/data/mkt-backup.sqlite "$DIR/marketing-$D.sqlite"
chmod 600 "$DIR/marketing-$D.sqlite"
find "$DIR" -name 'marketing-*.sqlite' -mtime +14 -delete
echo "$(date '+%F %T') marketing backup ok $(wc -c < "$DIR/marketing-$D.sqlite") bytes"
