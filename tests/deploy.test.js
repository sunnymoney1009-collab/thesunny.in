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
  const remote = [...s.matchAll(/\/opt\/[^\s'";]*/g)].map(m => m[0]);
  const local = [...s.matchAll(/\b[A-Z]:\/[^\s'";]*/g)].map(m => m[0]);
  assert.ok(remote.length && remote.every(p => /^\/opt\/thesunny\/backups\/tenants(\/|$)/.test(p)), remote.join(' '));
  assert.ok(local.length && local.every(p => /^D:\/thesunny-tenant-backups\/?$/.test(p)), local.join(' '));
  assert.match(s, /cd \/opt\/thesunny\/backups\/tenants\n/);
  assert.match(s, /^DEST=D:\/thesunny-tenant-backups$/m);
  assert.match(s, /-mtime -7/);
  assert.match(s, /-mtime -30/);
});
