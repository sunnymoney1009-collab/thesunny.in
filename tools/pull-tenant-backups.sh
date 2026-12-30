#!/bin/bash
# EILHO weekly pull of the customer tenant dumps from Oracle into D:/thesunny-tenant-backups/ (Git Bash).
# Copies only files named t<id>_gst-YYYYmmdd-HHMM.sql.gz: from /opt/thesunny/backups/tenants/t<id>_gst/ the last
# 7 days, from /opt/thesunny/backups/tenants/deleted/ the last 30 days. No other path is read or written.
# The dumps are root-only (mode 600) on the server, so instead of a plain scp the selected files are streamed
# over the same ssh key as one tar (sudo find | sudo tar on the server, tar -x here); nothing is staged on the server.
# Registering this as a Windows scheduled task needs the owner's OK.
set -euo pipefail
K=~/.ssh/endolite_oracle_mail; H=ubuntu@137.23.55.233
DEST=D:/thesunny-tenant-backups

mkdir -p "$DEST"
ssh -i "$K" -o BatchMode=yes "$H" 'set -e; cd /opt/thesunny/backups/tenants
  { sudo find . -mindepth 2 -maxdepth 2 -type f -regextype posix-extended -mtime -7 \
      -regex "\./t[0-9]{1,9}_gst/t[0-9]{1,9}_gst-[0-9]{8}-[0-9]{4}\.sql\.gz" -print0
    sudo find . -mindepth 2 -maxdepth 2 -type f -regextype posix-extended -mtime -30 \
      -regex "\./deleted/t[0-9]{1,9}_gst-[0-9]{8}-[0-9]{4}\.sql\.gz" -print0
  } | sudo tar -cf - --null --no-recursion -T -' \
  | (cd "$DEST" && tar -xf - --no-same-owner --no-same-permissions)
n=$(find "$DEST" -type f -name 't*_gst-*.sql.gz' -mtime -7 | wc -l)
echo "$(date '+%F %T') pulled; $n tenant dumps from the last 7 days in $DEST"
