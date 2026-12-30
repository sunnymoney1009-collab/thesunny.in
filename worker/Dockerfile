# thesunny-mkt: AI Marketing Agent worker (ARM64 Oracle server, next to Mailcow). Polls the agent mailbox,
# runs the job queue (AI planning, posters, videos, approval mails) and posts approved content to Instagram, Facebook and YouTube (publish job).
#
# Build from the REPO ROOT (needs site/fonts and worker/; worker/Dockerfile.dockerignore trims the context):
#   docker build -f worker/Dockerfile -t thesunny-mkt:1 .
#
# api/lib is NOT copied: it is bind-mounted read-only so web and worker always share one copy. Volumes:
#   ./data                -> /var/www/data              (marketing.sqlite rw; app.sqlite is opened read-only)
#   ./mkt-media           -> /var/www/mkt-media         (rendered media, rw)
#   ./uploads             -> /var/www/uploads:ro        (project screenshots)
#   ./secret/mkt.key      -> /var/www/secret/mkt.key:ro (AES key for stored API keys)
#   ./api/lib             -> /app/api/lib:ro            (shared mkt_* libs)
# Env: MKT_IMAP_PASS (env file, never in git/logs), optional MKT_IMAP_HOST / MKT_IMAP_USER / MKT_IMAP_VERIFY,
#      TS_MKT_DB, TS_MKT_MEDIA, TS_MKT_KEY, TS_APP_DB, TS_UPLOADS (defaults match the paths above).
FROM composer:2 AS composer

FROM php:8.3-cli-alpine

# Runtime tools + fonts (Noto incl. Devanagari for Hindi posters/subtitles). font-inter is in Alpine community;
# if this Alpine lacks it, the repo's site/fonts/inter.woff2 is installed below instead.
RUN apk add --no-cache chromium ffmpeg poppler-utils fontconfig ttf-dejavu font-noto font-noto-devanagari tini tzdata \
      freetype libpng libjpeg-turbo libzip \
 && (apk add --no-cache font-inter || echo "font-inter not available: falling back to site/fonts/inter.woff2")

# PHP extensions: gd (freetype/png/jpeg), pcntl (SIGTERM), zip (webklex/php-imap requires ext-zip).
# pdo_sqlite, mbstring, curl, openssl, iconv, fileinfo are built into the official image (checked below).
RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS freetype-dev libpng-dev libjpeg-turbo-dev libzip-dev linux-headers \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install -j"$(nproc)" gd pcntl zip \
 && apk del .build-deps \
 && for e in pdo_sqlite mbstring curl openssl iconv fileinfo gd pcntl zip; do php -m | grep -qix "$e" || { echo "missing PHP extension $e"; exit 1; }; done

# Chromium's binary is /usr/bin/chromium-browser on older Alpine and /usr/bin/chromium on newer: link whichever exists.
RUN for b in /usr/bin/chromium-browser /usr/bin/chromium; do if [ -x "$b" ]; then ln -sf "$b" /usr/local/bin/mkt-chrome; break; fi; done \
 && test -x /usr/local/bin/mkt-chrome && (/usr/local/bin/mkt-chrome --version || true)

COPY site/fonts/ /app/fonts/
RUN if ! fc-list | grep -qi 'inter'; then mkdir -p /usr/share/fonts/inter && cp /app/fonts/inter.woff2 /usr/share/fonts/inter/; fi \
 && fc-cache -f

# Composer deps (anthropic-ai/sdk, webklex/php-imap) into /app/worker/vendor; composer itself is not kept.
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY worker/composer.json /app/worker/composer.json
RUN cd /app/worker \
 && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction --no-progress \
 && rm -rf /root/.composer /usr/local/bin/composer
COPY worker/ /app/worker/

ENV MKT_CHROME=/usr/local/bin/mkt-chrome \
    MKT_FONTS=/app/fonts \
    MKT_API_LIB=/app/api/lib \
    TZ=Asia/Kolkata \
    HOME=/tmp \
    XDG_CACHE_HOME=/tmp/.cache

# uid 82 = www-data in the official Alpine PHP images, so files in the shared data / mkt-media dirs match thesunny-php.
USER 82
WORKDIR /app/worker
ENTRYPOINT ["/sbin/tini", "--"]
CMD ["php", "/app/worker/run.php"]
