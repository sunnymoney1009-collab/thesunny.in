const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs'), path = require('path');
const DIR = path.join(__dirname, '..', 'deploy');

// nginx treats an unquoted { } inside a regex as a block delimiter, so such regexes must be quoted.
test('regex locations with braces are quoted', () => {
  const bad = [];
  for (const f of fs.readdirSync(DIR).filter(f => f.endsWith('.conf')))
    fs.readFileSync(path.join(DIR, f), 'utf8').split('\n').forEach((line, i) => {
      const m = line.match(/^\s*location\s+~\*?\s+(.*)$/);
      if (!m) return;
      const arg = m[1];
      if (/^["']/.test(arg)) return;
      const pattern = arg.split(/\s+\{/)[0]; // text before the block-opening brace
      if (/[{}]/.test(pattern)) bad.push(`${f}:${i + 1}: ${line.trim()}`);
    });
  assert.deepEqual(bad, []);
});

const read = f => fs.readFileSync(path.join(DIR, f), 'utf8');
// text of one service in docker-compose.yml (from "  name:" to the next two-space key)
function service(name) {
  const m = read('docker-compose.yml').match(new RegExp(`\n  ${name}:\n((?:    .*\n|\s*#.*\n)*)`));
  assert.ok(m, `service ${name} exists`);
  return m[1];
}
// text of the nginx server block that contains `marker`
function serverBlock(text, marker) {
  const i = text.indexOf(marker);
  assert.ok(i >= 0, `server with ${marker}`);
  const start = text.lastIndexOf('server {', i);
  let depth = 0;
  for (let j = start; j < text.length; j++) {
    if (text[j] === '{') depth++;
    if (text[j] === '}' && --depth === 0) return text.slice(start, j + 1);
  }
  assert.fail('unbalanced braces');
}

test('dev-only env hooks never appear under deploy/', () => {
  const hooks = ['TS_SSO_KEY_DIR', 'GST_CENTRAL_URL', 'GST_DB_HOST', 'GST_DB_PORT', 'GST_SECRETS_DIR', 'GST_MAIL_FAKE_DIR', 'TS_SSO_HOST_GST', 'TS_TEST'];
  const found = [];
  const walk = d => {
    for (const e of fs.readdirSync(d, { withFileTypes: true })) {
      const p = path.join(d, e.name);
      if (e.isDirectory()) walk(p);
      else if (!/\.(tgz|gz|zip|png|jpg|webp)$/.test(e.name)) {
        const t = fs.readFileSync(p, 'utf8');
        for (const h of hooks) if (t.includes(h)) found.push(`${path.relative(DIR, p)}: ${h}`);
      }
    }
  };
  walk(DIR);
  assert.deepEqual(found, []);
});

test('Mailcow confs resolve upstreams at request time (resolver + variable, never a bare host)', () => {
  for (const f of fs.readdirSync(DIR).filter(f => /^thesunny.*\.conf$/.test(f))) {
    const t = read(f);
    assert.match(t, /resolver 127\.0\.0\.11 /, `${f} has the docker resolver`);
    for (const m of t.matchAll(/\b(proxy_pass|fastcgi_pass)\s+([^;]+);/g))
      assert.match(m[2], /^(http:\/\/)?\$[a-z_]+/, `${f}: ${m[0]}`);
  }
});

test('compose: gst-php and gst-db as specified, thesunny-php gets the gst SSO key', () => {
  const php = service('gst-php');
  assert.match(php, /image: thesunny-bill-php:1\n/);
  assert.match(php, /container_name: thesunny-gst-php\n/);
  assert.match(php, /"GST_MODE=real"/);
  for (const v of ['./bill:/var/www/bill-root:ro', './secret/gst-master.key:/run/secrets/gst-master.key:ro',
    './secret/gst-prov.pass:/run/secrets/gst-prov.pass:ro', './secret/sso-gst-bill.key:/run/secrets/sso.key:ro'])
    assert.ok(php.includes(`"${v}"`), `gst-php mounts ${v}`);
  assert.match(php, /networks: \[mailcow, gst\]\n/);
  assert.doesNotMatch(php, /gst-db-root\.pass/, 'the app never sees the DB root password');

  const db = service('gst-db');
  assert.match(db, /image: mariadb:11\.4\n/);
  assert.match(db, /container_name: thesunny-gst-db\n/);
  assert.match(db, /"MARIADB_ROOT_PASSWORD_FILE=\/run\/secrets\/gst-db-root\.pass"/);
  for (const v of ['./gst-db:/var/lib/mysql', './gst-db-init:/docker-entrypoint-initdb.d:ro', './secret/gst-db-root.pass:/run/secrets/gst-db-root.pass:ro', './secret/gst-prov.pass:/run/secrets/gst-prov.pass:ro'])
    assert.ok(db.includes(`"${v}"`), `gst-db mounts ${v}`);
  assert.match(db, /networks: \[gst\]\n/);
  assert.match(read('docker-compose.yml'), /\n  gst:\n    internal: true\n/);

  assert.ok(service('php').includes('"./secret/sso-gst-bill.key:/run/secrets/sso-gst-bill.key:ro"'));
});

test('nginx.conf: gst server on 8090 with the bill deny rules, no auth_request', () => {
  const s = serverBlock(read('nginx.conf'), 'listen 8090;');
  assert.match(s, /root \/var\/www\/bill-root\/app;/);
  assert.match(s, /location ~ \/\\. \{ return 404; \}/);
  assert.match(s, /location \^~ \/inc\/ \{ return 404; \}/);
  assert.match(s, /location = \/config\.php \{ return 404; \}/);
  assert.match(s, /resolver 127\.0\.0\.11 /);
  assert.match(s, /set \$gst_php thesunny-gst-php:9000;/);
  assert.match(s, /fastcgi_pass \$gst_php;/);
  assert.doesNotMatch(s, /auth_request/);
});

test('Mailcow: gst.thesunny.in proxies to thesunny-web:8090; /api/sso/ is 404 from the internet', () => {
  const g = serverBlock(read('thesunny-gst.conf'), 'listen 443 ssl;');
  assert.match(g, /server_name gst\.thesunny\.in;/);
  assert.match(g, /ssl_certificate \/etc\/ssl\/mail\/cert\.pem;/);
  assert.match(g, /set \$ts_gst thesunny-web:8090;/);
  assert.match(g, /proxy_pass http:\/\/\$ts_gst;/);
  assert.match(g, /client_max_body_size 12m;/);
  assert.doesNotMatch(g, /auth_request/);

  const t = serverBlock(read('thesunny.conf'), 'server_name thesunny.in;');
  assert.match(t, /location \^~ \/api\/sso\/ \{ return 404; \}/);
});

test('gst-db init creates gst_prov with the provisioning grants only', () => {
  const s = read('gst-db-init/01-prov.sh');
  assert.match(s, /\/run\/secrets\/gst-prov\.pass/);
  assert.match(s, /CREATE USER IF NOT EXISTS 'gst_prov'@'%'/);
  assert.ok(s.includes("GRANT ALL ON \\`t%\\`.* TO 'gst_prov'@'%' WITH GRANT OPTION;"));
  assert.match(s, /GRANT CREATE USER ON \*\.\* TO 'gst_prov'@'%';/);
  assert.equal((s.match(/^GRANT /gm) || []).length, 2);
});

test('tenant-backup.sh: strict mode, docker exec defaults, backup root', () => {
  const s = read('tools/tenant-backup.sh');
  assert.match(s, /^set -euo pipefail$/m);
  assert.ok(s.includes('REPORT=${REPORT:-"docker exec -i -u www-data thesunny-php php /var/www/api/tools/tenant-report.php"}'));
  assert.match(s, /DUMP=\$\{DUMP:-"docker exec thesunny-gst-db /);
  assert.match(s, /SQL=\$\{SQL:-"docker exec thesunny-gst-db /);
  assert.match(s, /--single-transaction/);
  assert.ok(s.includes('BACKUP_ROOT=${BACKUP_ROOT:-/opt/thesunny/backups/tenants}'));
  assert.doesNotMatch(s, /-p\$|--password/, 'no password on a command line');
});

test('pull-tenant-backups.sh touches only the tenant backup dirs', () => {
  const s = fs.readFileSync(path.join(__dirname, '..', 'tools', 'pull-tenant-backups.sh'), 'utf8');
  const local = [...s.matchAll(/\b[A-Z]:\/[^\s'";]*/g)].map(m => m[0]);
  assert.ok(local.length && local.every(p => /^D:\/thesunny-tenant-backups\/?$/.test(p)), local.join(' '));
  assert.match(s, /^DEST=D:\/thesunny-tenant-backups$/m);
  assert.match(s, /^K=~\/\.ssh\/thesunny_backup_pull;/m, 'uses the restricted pull key, not the admin key');
  assert.doesNotMatch(s, /endolite_oracle_mail/);
  assert.match(s, /-o IdentitiesOnly=yes/);
  const x = fs.readFileSync(path.join(__dirname, '..', 'deploy', 'tools', 'tenant-pull-export.sh'), 'utf8');
  const remote = [...x.matchAll(/\/opt\/[^\s'";]*/g)].map(m => m[0]);
  assert.ok(remote.length && remote.every(p => /^\/opt\/thesunny\/(backups\/tenants(\/|$)|tools\/tenant-pull-export\.sh$)/.test(p)), remote.join(' '));
  assert.match(x, /^B=\/opt\/thesunny\/backups\/tenants$/m);
  assert.match(x, /-mtime -7/);
  assert.match(x, /-mtime -30/);
  assert.doesNotMatch(x, /SSH_ORIGINAL_COMMAND\b(?!.*ignored)/);
});

// ---- Phase 5: HRMS real app (hr.thesunny.in)

test('dev-only HRMS hooks never appear under deploy/', () => {
  const hooks = ['HR_CENTRAL_URL', 'HR_SECRETS_DIR', 'HR_PROV_HOST', 'HR_PROV_PORT', 'HR_MAIL_FAKE_DIR', 'TS_SSO_HOST_HR', 'HR_ALIVE_TEST_SEC'];
  const found = [];
  const walk = d => {
    for (const e of fs.readdirSync(d, { withFileTypes: true })) {
      const p = path.join(d, e.name);
      if (e.isDirectory()) walk(p);
      else if (!/\.(tgz|gz|zip|png|jpg|webp)$/.test(e.name)) {
        const t = fs.readFileSync(p, 'utf8');
        for (const h of hooks) if (t.includes(h)) found.push(`${path.relative(DIR, p)}: ${h}`);
      }
    }
  };
  walk(DIR);
  assert.deepEqual(found, []);
});

test('compose: hr (real HRMS) and hr-db as specified, thesunny-php gets the hrms SSO key', () => {
  const hr = service('hr');
  assert.match(hr, /image: thesunny-hrms:1\n/);
  assert.doesNotMatch(hr, /build:/, 'reuses the demo image');
  assert.match(hr, /container_name: thesunny-hr\n/);
  assert.match(hr, /env_file: \[\.\/secret\/hr\.env\]\n/);
  for (const e of ['HRMS_MODE=real', 'DEMO_MODE=0', 'NODE_ENV=production', 'DB_HOST=thesunny-hr-db',
    'CLIENT_URL=https://hr.thesunny.in', 'SMTP_HOST=postfix-mailcow', 'SMTP_PORT=25'])
    assert.ok(hr.includes(`"${e}"`), `hr env ${e}`);
  for (const v of ['./hr-uploads:/srv/server/uploads', './secret/hr-prov.pass:/run/secrets/hr-prov.pass:ro',
    './secret/hr-master.key:/run/secrets/hr-master.key:ro', './secret/hr/sso-hrms.key:/run/secrets/sso-hrms.key:ro'])
    assert.ok(hr.includes(`"${v}"`), `hr mounts ${v}`);
  assert.doesNotMatch(hr, /hr-db-root\.pass|hrms\.env|DB_NAME|DB_USER|DB_PASSWORD/, 'no root password, no demo env, no default database');
  assert.match(hr, /networks: \[mailcow, hr\]\n/);
  assert.match(hr, /mem_limit: 512m\n/);

  const db = service('hr-db');
  assert.match(db, /image: postgres:16-alpine\n/);
  assert.match(db, /container_name: thesunny-hr-db\n/);
  assert.match(db, /command: \["postgres", "-c", "max_connections=250"\]\n/);
  assert.match(db, /"POSTGRES_PASSWORD_FILE=\/run\/secrets\/hr-db-root\.pass"/);
  for (const v of ['./hr-db:/var/lib/postgresql/data', './hr-db-init:/docker-entrypoint-initdb.d:ro',
    './secret/hr-db-root.pass:/run/secrets/hr-db-root.pass:ro', './secret/hr-prov.pass:/run/secrets/hr-prov.pass:ro'])
    assert.ok(db.includes(`"${v}"`), `hr-db mounts ${v}`);
  assert.doesNotMatch(db, /env_file|hrms\.env/);
  assert.match(db, /mem_limit: 512m\n/);
  assert.match(db, /networks: \[hr\]\n/);
  assert.match(read('docker-compose.yml'), /\n  hr:\n    internal: true\n/);

  assert.ok(service('php').includes('"./secret/sso-hrms.key:/run/secrets/sso-hrms.key:ro"'));
  assert.ok(service('php').includes('"./secret/sso-gst-bill.key:/run/secrets/sso-gst-bill.key:ro"'));
});

test('compose: the HRMS demo services are byte-identical to master', () => {
  const demo = [
    '  hrms:',
    '    build: ./hrms',
    '    image: thesunny-hrms:1',
    '    container_name: thesunny-hrms',
    '    restart: unless-stopped',
    '    env_file: [./secret/hrms.env]',
    '    environment: ["DB_HOST=thesunny-hrms-db", "DB_NAME=hrms_demo", "DB_USER=hrms_demo", "CLIENT_URL=https://hrms.thesunny.in"]',
    '    volumes: ["./hrms-uploads:/srv/server/uploads"]',
    '    depends_on: [hrms-db]',
    '    mem_limit: 512m',
    '    networks: [mailcow, hrms]',
    '  hrms-db:',
    '    image: postgres:16-alpine',
    '    container_name: thesunny-hrms-db',
    '    restart: unless-stopped',
    '    env_file: [./secret/hrms.env]',
    '    environment: ["POSTGRES_DB=hrms_demo", "POSTGRES_USER=hrms_demo", "POSTGRES_INITDB_ARGS=--locale=C --encoding=UTF8"]',
    '    volumes: ["./hrms-db:/var/lib/postgresql/data"]',
    '    mem_limit: 512m',
    '    networks: [hrms]',
  ].join('\n') + '\n';
  assert.ok(read('docker-compose.yml').includes('\n' + demo), 'hrms + hrms-db unchanged');
  assert.match(read('docker-compose.yml'), /\n  hrms:\n    internal: true\n/);
});

test('Mailcow: hr.thesunny.in redirects 80 to https and proxies 443 to thesunny-hr:4000 via resolver + variable', () => {
  const t = read('thesunny-hr.conf');
  const http = serverBlock(t, 'listen 80;');
  assert.match(http, /server_name hr\.thesunny\.in;/);
  assert.match(http, /return 301 https:\/\/\$host\$request_uri;/);
  const s = serverBlock(t, 'listen 443 ssl;');
  assert.match(s, /server_name hr\.thesunny\.in;/);
  assert.match(s, /ssl_certificate \/etc\/ssl\/mail\/cert\.pem;/);
  assert.match(s, /ssl_certificate_key \/etc\/ssl\/mail\/key\.pem;/);
  assert.match(s, /resolver 127\.0\.0\.11 /);
  assert.match(s, /set \$ts_hr thesunny-hr:4000;/);
  assert.match(s, /proxy_pass http:\/\/\$ts_hr;/);
  assert.doesNotMatch(s, /auth_request/);
  assert.equal((t.match(/proxy_pass/g) || []).length, 1);
});

test('hr-db init creates hr_prov from /run/secrets/hr-prov.pass, no test hook', () => {
  const s = read('hr-db-init/01-prov.sh');
  assert.ok(s.includes('"/run/secrets/hr-prov.pass"'), 'production secret path');
  assert.match(s, /ALTER ROLE hr_prov LOGIN CREATEDB CREATEROLE PASSWORD :'pw';/);
  assert.doesNotMatch(s, /SUPERUSER/);
});

test('tenant-backup.sh: hr engine runs in thesunny-hr-db with the root password read inside the container', () => {
  const s = read('tools/tenant-backup.sh');
  assert.match(s, /HR_DUMP=\$\{HR_DUMP:-"docker exec thesunny-hr-db /);
  assert.match(s, /HR_SQL=\$\{HR_SQL:-"docker exec thesunny-hr-db /);
  assert.ok(s.includes('PGPASSWORD="$(cat /run/secrets/hr-db-root.pass)"'));
  assert.ok(s.includes("HR_DB_RE='^t[0-9]{1,9}_hr$'"));
  assert.ok(s.includes('HR_UPLOADS_ROOT=${HR_UPLOADS_ROOT:-/opt/thesunny/hr-uploads}'));
  assert.match(s, /--no-owner/);
  assert.match(s, /WITH \(FORCE\)/);
  assert.ok(s.includes("DB_RE='^t[0-9]{1,9}_gst$'"), 'gst regex unchanged');
  assert.ok(s.includes("grep -q '^-- Dump completed'"), 'gst trailer check unchanged');
});

// find -regex matches the whole path; the ERE used there is also a valid JS regex
function exportMatchers() {
  const x = fs.readFileSync(path.join(__dirname, '..', 'deploy', 'tools', 'tenant-pull-export.sh'), 'utf8');
  const res = [...x.matchAll(/-regex "([^"]+)"/g)].map(m => new RegExp('^' + m[1].replace('$B', '/opt/thesunny/backups/tenants') + '$'));
  assert.ok(res.length >= 2);
  return p => res.some(r => r.test('/opt/thesunny/backups/tenants/' + p));
}

test('tenant-pull-export.sh: accepts gst + hr dumps and hr uploads, nothing else', () => {
  const ok = exportMatchers();
  for (const p of ['t3_hr/t3_hr-20261226-0230.sql.gz', 't3_hr/t3_hr-uploads-20261226-0230.tar.gz',
    't3_gst/t3_gst-20261226-0230.sql.gz', 'deleted/t3_hr-20261226-0230.sql.gz',
    'deleted/t3_hr-uploads-20261226-0230.tar.gz', 'deleted/t3_gst-20261226-0230.sql.gz'])
    assert.ok(ok(p), `accepts ${p}`);
  for (const p of ['t3_hrx/t3_hrx-20261226-0230.sql.gz', 't3_hr/t3_hrx-20261226-0230.sql.gz',
    't3_gst/t3_gst-uploads-20261226-0230.tar.gz', 't3_hr/t3_hr-20261226-0230.sql.gz.part', 't3_hr/t3_hr-20261226-0230.tar.gz',
    'hrms_demo/hrms_demo-20261226-0230.sql.gz', 't3_hr/.lock', '../t3_hr/t3_hr-20261226-0230.sql.gz',
    'deleted/t3_hrx-20261226-0230.sql.gz', 't3_hr/t3_hr-uploads-20261226-0230.sql.gz'])
    assert.ok(!ok(p), `rejects ${p}`);
});

test('nginx.conf + thesunny.conf: the OAuth callback (code in the query string) is not access-logged', () => {
  for (const f of ['nginx.conf', 'thesunny.conf']) {
    const t = read(f);
    const m = t.match(/location \^~ \/api\/mkt\/oauth\/ \{([^}]*)\}/);
    assert.ok(m, `${f} has the /api/mkt/oauth/ location`);
    assert.match(m[1], /access_log off;/, `${f} oauth: access_log off`);
  }
});

// ---- Phase 6a: TVIEW real app (receivables.thesunny.in)

test('dev-only TVIEW hooks never appear under deploy/', () => {
  const hooks = ['TS_SSO_HOST_TV', 'TV_CENTRAL_URL', 'TV_CENTRAL_FAKE', 'TV_DB_HOST', 'TV_DB_PORT', 'TV_SECRETS_DIR', 'TV_MAIL_FAKE_DIR',
    'TV_TEST', 'TV_TEST_INFLATE_CAP', 'TV_TEST_SCRATCH', 'TV_TEST_SPEC', 'TV_TEST_CALLS', 'TV_AGENT_TEST', 'TV_AGENT_TESTS', 'TV_AGENT_APP',
    'TV_TRACE', 'TV_PROBE_PASS'];
  const found = [];
  const walk = d => {
    for (const e of fs.readdirSync(d, { withFileTypes: true })) {
      const p = path.join(d, e.name);
      if (e.isDirectory()) walk(p);
      else if (!/\.(tgz|gz|zip|png|jpg|webp)$/.test(e.name)) {
        const t = fs.readFileSync(p, 'utf8');
        for (const h of hooks) if (t.includes(h)) found.push(`${path.relative(DIR, p)}: ${h}`);
      }
    }
  };
  walk(DIR);
  assert.deepEqual(found, []);
});

test('compose: tv-php (TVIEW_MODE=real only here) and tv-db as specified, thesunny-php gets the tview SSO key', () => {
  const all = read('docker-compose.yml');
  assert.equal((all.match(/TVIEW_MODE/g) || []).length, 1, 'TVIEW_MODE appears once in the whole file');
  const php = service('tv-php');
  assert.ok(php.includes('"TVIEW_MODE=real"'));
  assert.match(php, /image: thesunny-bill-php:1\n/);
  assert.doesNotMatch(php, /build:/);
  assert.match(php, /container_name: thesunny-tv-php\n/);
  for (const v of ['./tview:/var/www/tview-root:ro', './tv-storage:/var/www/tview-root/app/storage',
    './secret/tv-master.key:/run/secrets/tv-master.key:ro', './secret/tv-prov.pass:/run/secrets/tv-prov.pass:ro',
    './secret/sso-tview.key:/run/secrets/sso.key:ro'])
    assert.ok(php.includes(`"${v}"`), `tv-php mounts ${v}`);
  assert.doesNotMatch(php, /tv-db-root\.pass/, 'the app never sees the DB root password');
  // the 64 MB Tally uploads: post_max_size raised on tv-php only (zz-tv.ini sorts after the image's zz-bill.ini)
  assert.ok(php.includes('"./tv-php.ini:/usr/local/etc/php/conf.d/zz-tv.ini:ro"'), 'tv-php mounts tv-php.ini');
  for (const n of ['tview-php', 'gst-php', 'bill-php', 'php', 'web'])
    assert.doesNotMatch(service(n), /tv-php\.ini/, `${n} does not mount tv-php.ini`);
  assert.match(php, /networks: \[mailcow, tv\]\n/);
  assert.match(php, /#.*no cron/i, 'comment: no cron in real mode (run_auto_reminders)');
  assert.match(php, /run_auto_reminders/);
  for (const n of ['tview-php', 'tview-db', 'gst-php', 'bill-php', 'php', 'web'])
    assert.doesNotMatch(service(n), /TVIEW_MODE/, `${n} has no TVIEW_MODE`);

  const db = service('tv-db');
  assert.match(db, /image: mariadb:11\.4\n/);
  assert.match(db, /container_name: thesunny-tv-db\n/);
  assert.match(db, /"MARIADB_ROOT_PASSWORD_FILE=\/run\/secrets\/tv-db-root\.pass"/);
  for (const v of ['./tv-db:/var/lib/mysql', './tv-db-init:/docker-entrypoint-initdb.d:ro',
    './secret/tv-db-root.pass:/run/secrets/tv-db-root.pass:ro', './secret/tv-prov.pass:/run/secrets/tv-prov.pass:ro'])
    assert.ok(db.includes(`"${v}"`), `tv-db mounts ${v}`);
  assert.match(db, /networks: \[tv\]\n/);
  assert.match(all, /\n  tv:\n    internal: true\n/);
  // no other service joins the tv network
  for (const m of all.matchAll(/\n  ([a-z0-9-]+):\n((?:    .*\n|\s*#.*\n)*)/g))
    if (m[1] !== 'tv-php' && m[1] !== 'tv-db' && m[1] !== 'networks') assert.doesNotMatch(m[2], /networks:.*\btv\b/, `${m[1]} not on tv`);

  assert.ok(service('php').includes('"./secret/sso-tview.key:/run/secrets/sso-tview.key:ro"'));
});

test('compose: the TVIEW demo services are unchanged', () => {
  const demo = [
    '  tview-php:',
    '    image: thesunny-bill-php:1',
    '    container_name: thesunny-tview-php',
    '    restart: unless-stopped',
    '    volumes: ["./tview:/var/www/tview-root:ro", "./tview-storage:/var/www/tview-root/app/storage", "./secret/tview-db.pass:/run/secrets/tview-db.pass:ro"]',
    '    depends_on: [tview-db]',
    '    networks: [mailcow, tview]',
    '  tview-db:',
    '    image: mariadb:11.4',
    '    container_name: thesunny-tview-db',
    '    restart: unless-stopped',
    '    command: ["--innodb-buffer-pool-size=64M", "--performance-schema=OFF", "--skip-name-resolve"]',
    '    environment: ["MARIADB_DATABASE=tview_demo", "MARIADB_USER=tview_demo", "MARIADB_PASSWORD_FILE=/run/secrets/tview-db.pass", "MARIADB_RANDOM_ROOT_PASSWORD=1"]',
    '    volumes: ["./tview-db:/var/lib/mysql", "./secret/tview-db.pass:/run/secrets/tview-db.pass:ro"]',
    '    networks: [tview]',
  ].join('\n') + '\n';
  assert.ok(read('docker-compose.yml').includes('\n' + demo));
});

test('nginx.conf: receivables server on 8092, deny rules, only api/tally.php reachable under api/', () => {
  const s = serverBlock(read('nginx.conf'), 'listen 8092;');
  assert.match(s, /root \/var\/www\/tview-root\/app;/);
  assert.match(s, /location ~ \/\\\. \{ return 404; \}/);   // regex: "/" "\" "." -> dotfile rule
  assert.match(s, /location ~ \^\/\(includes\|config\|storage\|cron\|agent\)\/ \{ return 404; \}/);
  assert.match(s, /location \^~ \/api\/ \{[^}]*\}|location ~ \^\/api\//, 'api/ is handled explicitly');
  assert.match(s, /location = \/api\/tally\.php \{/);
  const loc = s.slice(s.indexOf('location = /api/tally.php'));
  const body = loc.slice(0, loc.indexOf('}') + 1);
  assert.match(body, /client_max_body_size 64m;/);
  assert.match(body, /fastcgi_read_timeout 900s;/);
  assert.match(body, /fastcgi_pass \$tv_php;/);
  assert.match(body, /SCRIPT_FILENAME \/var\/www\/tview-root\/app\/api\/tally\.php/);
  assert.match(s, /resolver 127\.0\.0\.11 /);
  assert.match(s, /set \$tv_php thesunny-tv-php:9000;/);
  assert.doesNotMatch(s, /auth_request/);
  assert.doesNotMatch(read('nginx.conf'), /^\s*merge_slashes\s+off/m);
  assert.doesNotMatch(s, /fastcgi_param\s+HTTP_X_REAL_IP/, 'X-Real-IP reaches PHP via the standard fastcgi_params HTTP_ mapping');
  assert.match(s, /include fastcgi_params;/);
  // the demo block keeps its own rules
  const d = serverBlock(read('nginx.conf'), 'listen 8083;');
  assert.match(d, /thesunny-tview-php:9000/);
});

test('tv-php.ini: post_max_size 64M for the Tally uploads, upload_max_filesize left alone', () => {
  const ini = read('tv-php.ini');
  assert.match(ini, /^post_max_size = 64M$/m);
  assert.doesNotMatch(ini, /upload_max_filesize/);
  // the only setting: nothing else of the image's zz-bill.ini is overridden
  assert.deepEqual(ini.split('\n').filter((l) => l.trim() && !l.trim().startsWith(';')), ['post_max_size = 64M']);
});

test('the Tally sync timeouts are all 900 s: nginx, Mailcow, PHP, agent', () => {
  const s = serverBlock(read('nginx.conf'), 'listen 8092;');
  const loc = s.slice(s.indexOf('location = /api/tally.php'));
  assert.match(loc.slice(0, loc.indexOf('}') + 1), /fastcgi_read_timeout 900s;/);
  assert.match(serverBlock(read('thesunny-tv.conf'), 'listen 443 ssl;'), /proxy_read_timeout 900s;/);
  const app = path.join(DIR, '..', 'demos', 'tview', 'app');
  assert.match(fs.readFileSync(path.join(app, 'api', 'tally.php'), 'utf8'), /set_time_limit\(900\);/);
  assert.match(fs.readFileSync(path.join(app, 'agent', 'tally-sync.ps1'), 'utf8'), /\$script:ServerTimeoutMs = 900000\b/);
});

test('Mailcow: receivables.thesunny.in proxies to thesunny-web:8092 with real client IP, 64m bodies', () => {
  const t = read('thesunny-tv.conf');
  const http = serverBlock(t, 'listen 80;');
  assert.match(http, /server_name receivables\.thesunny\.in;/);
  assert.match(http, /return 301 https:\/\/\$host\$request_uri;/);
  const s = serverBlock(t, 'listen 443 ssl;');
  assert.match(s, /server_name receivables\.thesunny\.in;/);
  assert.match(s, /ssl_certificate \/etc\/ssl\/mail\/cert\.pem;/);
  assert.match(s, /ssl_certificate_key \/etc\/ssl\/mail\/key\.pem;/);
  assert.match(s, /resolver 127\.0\.0\.11 /);
  assert.match(s, /set \$ts_tv thesunny-web:8092;/);
  assert.match(s, /proxy_pass http:\/\/\$ts_tv;/);
  assert.match(s, /client_max_body_size 64m;/);
  assert.match(s, /proxy_read_timeout 900s;/);
  assert.match(s, /proxy_set_header Host \$host;/);
  assert.match(s, /proxy_set_header X-Real-IP \$remote_addr;/);
  assert.match(s, /proxy_set_header X-Forwarded-Proto https;/);
  assert.doesNotMatch(s, /auth_request/);
  assert.equal((t.match(/proxy_pass/g) || []).length, 1);
});

test('tv-db init creates tv_prov with the provisioning grants only', () => {
  const s = read('tv-db-init/01-prov.sh');
  assert.match(s, /\/run\/secrets\/tv-prov\.pass/);
  assert.match(s, /CREATE USER IF NOT EXISTS 'tv_prov'@'%'/);
  assert.ok(s.includes("GRANT ALL ON \\`t%\\`.* TO 'tv_prov'@'%' WITH GRANT OPTION;"));
  assert.match(s, /GRANT CREATE USER ON \*\.\* TO 'tv_prov'@'%';/);
  assert.equal((s.match(/^GRANT /gm) || []).length, 2);
  assert.match(s, /\/run\/secrets\/tv-db-root\.pass/);
});

test('tenant-backup.sh: tv engine in thesunny-tv-db, default ENGINES gst hr tv', () => {
  const s = read('tools/tenant-backup.sh');
  assert.ok(s.includes('ENGINES=${ENGINES:-"gst hr tv"}'));
  assert.ok(s.includes("TV_DB_RE='^t[0-9]{1,9}_tv$'"));
  assert.match(s, /TV_DUMP=\$\{TV_DUMP:-"docker exec thesunny-tv-db /);
  assert.match(s, /TV_SQL=\$\{TV_SQL:-"docker exec thesunny-tv-db /);
  assert.ok(s.includes('/run/secrets/tv-db-root.pass'));
  assert.ok(s.includes("DB_RE='^t[0-9]{1,9}_gst$'"), 'gst regex unchanged');
});

test('tenant-pull-export.sh and pull-tenant-backups.sh accept tv dumps too', () => {
  const ok = exportMatchers();
  assert.ok(ok('t3_tv/t3_tv-20261226-0230.sql.gz'));
  assert.ok(ok('deleted/t3_tv-20261226-0230.sql.gz'));
  for (const p of ['t3_tv/t3_tv-uploads-20261226-0230.tar.gz', 't3_tvx/t3_tvx-20261226-0230.sql.gz', 't3_tv/t3_tv-20261226-0230.sql.gz.part'])
    assert.ok(!ok(p), `rejects ${p}`);
  const s = fs.readFileSync(path.join(__dirname, '..', 'tools', 'pull-tenant-backups.sh'), 'utf8');
  assert.match(s, /t\*_tv-\*\.sql\.gz/);
});

test('nginx + Mailcow: per-workspace music and dot paths under /mkt-media are 404', () => {
  for (const f of ['nginx.conf', 'thesunny.conf']) assert.ok(read(f).includes('^/mkt-media/(w[0-9]+/)?(music/|.*/\\.)'), f);
});

test('M1 README: worker rebuild, beta gate; mkt-backup covers workspace DBs', () => {
  const r = read('mkt/README.md'); const m1 = r.slice(r.indexOf('## M1 (multi-user core)'));
  assert.ok(m1.includes('docker compose build php mkt'));
  assert.ok(m1.includes('docker compose up -d php web mkt'));
  assert.ok(m1.includes('mkt_beta_emails'));
  assert.ok(m1.includes('worker start'));
  const b = read('tools/mkt-backup.sh');
  assert.ok(b.includes('/opt/thesunny/data/mkt/w*.sqlite'));
  assert.ok(b.includes('[ -e "$f" ] || continue'));
});

test('member My Data upload location allows 52m bodies in both confs', () => {
  for (const f of ['nginx.conf', 'thesunny.conf']) {
    const s = read(f);
    const i = s.indexOf('location = /api/mkt/my/mydata-upload');
    assert.ok(i >= 0, f);
    const blk = s.slice(i, s.indexOf('}', i));
    assert.match(blk, /client_max_body_size 52m;/, f);
    if (f === 'nginx.conf') assert.match(blk, /upload_max_filesize=50M\npost_max_size=52M/);
  }
});

test('nginx.conf: marketing dashboards allow provider pictures; the rest of the site does not', () => {
  const t = read('nginx.conf');
  const m = t.match(/\n  location \/marketing-agent\/ \{([^}]*)\}/);
  assert.ok(m, 'has the /marketing-agent/ location');
  const img = m[1].match(/img-src ([^;]*);/)[1];
  for (const host of ['https://*.fbcdn.net', 'https://*.fbsbx.com', 'https://yt3.ggpht.com']) assert.ok(img.split(' ').includes(host), host);
  for (const hdr of ['X-Content-Type-Options nosniff', 'Referrer-Policy strict-origin-when-cross-origin', 'X-Frame-Options SAMEORIGIN', 'Permissions-Policy']) assert.ok(m[1].includes(hdr), hdr);
  assert.match(m[1], /try_files \$uri \$uri\.html \$uri\/ =404;/);
  const server = t.split('\n').find(l => l.startsWith('  add_header Content-Security-Policy'));
  assert.doesNotMatch(server, /fbcdn|ggpht/, 'server-level CSP unchanged');
  assert.ok(t.indexOf('location /marketing-agent/ {') > t.indexOf('location ~ /\. { return 404; }'));
});

// ---------- Tally Web demo retired 2026-12-27; remote.thesunny.in is MeshCentral (Mailcow remote.conf, not in this repo) ----------
test('compose: Tally Web container gone', () => {
  const s = fs.readFileSync(path.join(DIR, 'docker-compose.yml'), 'utf8');
  assert.ok(!/^\s+tally:/m.test(s) && !s.includes('thesunny-tally'), 'no tally service');
});

test('Mailcow demos conf: no upstream to the old container, tally.thesunny.in redirects to the catalogue, remote host untouched', () => {
  const s = fs.readFileSync(path.join(DIR, 'thesunny-demos.conf'), 'utf8');
  assert.ok(!s.includes('thesunny-tally'), 'no upstream to the old container');
  assert.ok(!s.includes('remote.thesunny.in thesunny'), 'remote.thesunny.in is served by MeshCentral, not the demo map');
  const i = s.indexOf('# Tally Web demo was retired');
  assert.ok(i > 0);
  const main = s.slice(s.indexOf('listen 443 ssl;'), i);
  assert.ok(!main.includes('tally.thesunny.in') && !main.includes('remote.thesunny.in'), 'neither host in the gated server');
  assert.match(s.slice(i), /server_name tally\.thesunny\.in;[\s\S]*return 301 https:\/\/thesunny\.in\/projects\.html;/);
});

test('Mailcow demos conf: PWA manifest and its icons skip the login gate (browsers fetch them without cookies)', () => {
  const s = fs.readFileSync(path.join(DIR, 'thesunny-demos.conf'), 'utf8');
  const i = s.indexOf(String.raw`location ~ ^/(manifest\.webmanifest|icons/[a-z0-9-]+\.png|app/icon-[a-z0-9-]+\.png)$ {`);
  assert.ok(i > 0, 'manifest location present');
  const blk = s.slice(i, s.indexOf('}', i));
  assert.ok(!blk.includes('auth_request'), 'no auth_request for the manifest');
  assert.ok(blk.includes('proxy_pass http://$ts_demo_up;'), 'served by the same demo upstream');
  assert.ok(s.indexOf('location / {\n    auth_request /_auth;') > 0, 'everything else stays gated');
});
