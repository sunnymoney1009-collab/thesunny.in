#!/bin/bash
# EILHO weekly pull of the customer tenant backups from Oracle into D:/thesunny-tenant-backups/ (Git Bash).
# Copies only files named t<id>_gst-YYYYmmdd-HHMM.sql.gz, t<id>_tv-YYYYmmdd-HHMM.sql.gz, t<id>_hr-YYYYmmdd-HHMM.sql.gz and t<id>_hr-uploads-YYYYmmdd-HHMM.tar.gz:
# from /opt/thesunny/backups/tenants/t<id>_gst/, t<id>_tv/ and t<id>_hr/ the last 7 days, from /opt/thesunny/backups/tenants/deleted/
# the last 30 days. No other path is read or written. The file-name rules live server-side in deploy/tools/tenant-pull-export.sh.
# The dumps are root-only (mode 600) on the server, so a dedicated key (~/.ssh/thesunny_backup_pull) is allowed to run only
# one forced command there (deploy/tools/tenant-pull-export.sh, via sudo), which streams them as one tar; tar -x here.
# Runs weekly from the Windows scheduled task "thesunny tenant backup pull" (owner OK 2026-12-26); it appends to pull.log in the destination folder.
set -euo pipefail
K=~/.ssh/thesunny_backup_pull; H=ubuntu@137.23.55.233
DEST=D:/thesunny-tenant-backups

mkdir -p "$DEST"
# the pull key is restricted on the server to one forced command (deploy/tools/tenant-pull-export.sh), which writes the tar
ssh -i "$K" -o BatchMode=yes -o IdentitiesOnly=yes "$H" pull \
  | (cd "$DEST" && tar -xf - --no-same-owner --no-same-permissions)
# keep the EILHO copies 30 days (owner decision 2026-12-26); tar keeps the server mtime, so age = dump age
find "$DEST" -type f \( -name 't*_gst-*.sql.gz' -o -name 't*_tv-*.sql.gz' -o -name 't*_hr-*.sql.gz' -o -name 't*_hr-uploads-*.tar.gz' \) -mtime +30 -delete
find "$DEST" -mindepth 1 -type d -empty -delete
n=$(find "$DEST" -type f \( -name 't*_gst-*.sql.gz' -o -name 't*_tv-*.sql.gz' -o -name 't*_hr-*.sql.gz' \) -mtime -7 | wc -l)
u=$(find "$DEST" -type f -name 't*_hr-uploads-*.tar.gz' -mtime -7 | wc -l)
echo "$(date '+%F %T') pulled; $n tenant dumps and $u HRMS uploads archives from the last 7 days in $DEST (copies older than 30 days removed)"
