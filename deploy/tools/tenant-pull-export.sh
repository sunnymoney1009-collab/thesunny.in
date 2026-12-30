#!/bin/bash
# Oracle side of the EILHO weekly pull (tools/pull-tenant-backups.sh). Installed root 700 as /opt/thesunny/tools/tenant-pull-export.sh
# It is the only thing the dedicated pull key can run: authorized_keys line for ubuntu is
#   restrict,command="sudo /opt/thesunny/tools/tenant-pull-export.sh" ssh-ed25519 ... thesunny-backup-pull
# Writes to stdout one tar of the customer tenant backups: t<id>_gst/, t<id>_tv/ and t<id>_hr/ from the last 7 days, deleted/
# from the last 30 days. Files: t<id>_gst-YYYYmmdd-HHMM.sql.gz, t<id>_tv-YYYYmmdd-HHMM.sql.gz, t<id>_hr-YYYYmmdd-HHMM.sql.gz and the HRMS uploads
# t<id>_hr-uploads-YYYYmmdd-HHMM.tar.gz. It reads no other path and takes no input (SSH_ORIGINAL_COMMAND is ignored).
set -euo pipefail
B=/opt/thesunny/backups/tenants
{ find "$B" -mindepth 2 -maxdepth 2 -type f -regextype posix-extended -mtime -7 \
    -regex "$B/t[0-9]{1,9}_(gst|hr|tv)/t[0-9]{1,9}_(gst|hr|tv)-[0-9]{8}-[0-9]{4}\.sql\.gz" -printf "%P\0"
  find "$B" -mindepth 2 -maxdepth 2 -type f -regextype posix-extended -mtime -7 \
    -regex "$B/t[0-9]{1,9}_hr/t[0-9]{1,9}_hr-uploads-[0-9]{8}-[0-9]{4}\.tar\.gz" -printf "%P\0"
  find "$B" -mindepth 2 -maxdepth 2 -type f -regextype posix-extended -mtime -30 \
    -regex "$B/deleted/t[0-9]{1,9}_(gst|hr|tv)-[0-9]{8}-[0-9]{4}\.sql\.gz" -printf "%P\0"
  find "$B" -mindepth 2 -maxdepth 2 -type f -regextype posix-extended -mtime -30 \
    -regex "$B/deleted/t[0-9]{1,9}_hr-uploads-[0-9]{8}-[0-9]{4}\.tar\.gz" -printf "%P\0"
} | tar -C "$B" -cf - --null --no-recursion -T -
