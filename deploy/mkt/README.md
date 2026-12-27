# AI Marketing Agent — server deploy (Oracle, next to Mailcow)

What runs where:
- `thesunny-php` (image `thesunny-php:3`, adds ext-zip): dashboard API `/api/mkt/*`, approval page API `/api/mkt/act`.
  Mounts `secret/mkt.key` (AES key for API keys stored in Settings) and `mkt-media`.
- `thesunny-mkt` (image `thesunny-mkt:1`, built from `/opt/thesunny/mkt-src` = repo copy of `worker/` + `site/fonts/`):
  polls `marketing-agent@thesunny.in` over IMAP (dovecot-mailcow:993), runs the job queue, renders media, sends approval mail.
  It never publishes to social media.
- `thesunny-web` serves `/mkt-media/` read-only (noindex, no listing, `music/` hidden).
- Mailcow `thesunny.conf`: approval-link URLs are not access-logged; music upload allows 16 MB.

Secrets (never in git): `secret/mkt-imap.env` (`MKT_IMAP_PASS=…`, root:82 440), `secret/mkt.key` (32 random bytes, root:82 440).
The mailbox was created with the Mailcow API; `marketing-agent@thesunny.in` is also an OCI Email Delivery approved sender.

Deploy / update:
```sh
# from the repo (local)
git archive HEAD api site worker deploy | gzip > /tmp/mkt-deploy.tgz   # copy to the server
# on the server, in /opt/thesunny (after a rollback tarball)
rsync -a --delete <x>/api/ api/          # api is bind-mounted; sync contents, never replace the dir
rsync -a <x>/site/ www/                  # same for www
rsync -a --delete <x>/worker/ mkt-src/worker/; rsync -a --delete <x>/site/fonts/ mkt-src/site/fonts/
cp <x>/deploy/docker-compose.yml <x>/deploy/nginx.conf . ; cp <x>/deploy/php/Dockerfile php/   # cp (same inode); never install/mv: single-file mounts keep the old inode
# after changing nginx.conf: docker exec thesunny-web nginx -t && docker restart thesunny-web
docker compose build php mkt && docker compose up -d php web mkt
cp <x>/deploy/thesunny.conf /opt/mailcow-dockerized/data/conf/nginx/ && docker exec $(docker ps -qf name=nginx-mailcow) nginx -t && docker exec $(docker ps -qf name=nginx-mailcow) nginx -s reload
```
Checks: `docker exec thesunny-mkt php /app/worker/tests/render_test.php` (all PASS); `docker logs thesunny-mkt`.
Backup: root cron 02:30 also copies `data/marketing.sqlite` (VACUUM INTO) to `backups/marketing-YYYYMMDD.sqlite`, 14 kept.
Owner command address(es): dashboard → Settings → Owner emails.
