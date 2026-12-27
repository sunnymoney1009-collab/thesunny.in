// A fake Tally for the connector agent tests (node http only, no packages).
// Usage: node tests/tv/fake-tally-tv.js <port> [fixturesDir] [logFile]
// Listens on 127.0.0.1:<port>. Every POSTed request is matched against fixtures/map.json (first rule whose
// markers all appear in the request text wins) and answered with that fixture's exact bytes; anything unknown
// gets empty.xml. Each answered request is appended to logFile as "<fixture file>\n" when one is given.
// Env FAKE_TALLY_FAIL="<marker>|<marker>...": a request containing one of these markers gets HTTP 500 instead.
// Env FAKE_TALLY_TRICKLE_MS=<ms>: every answer is sent in 10 pieces, <ms> apart (a slow Tally).
'use strict';
const http = require('http');
const fs = require('fs');
const path = require('path');

const port = Number(process.argv[2]);
const dir = process.argv[3] || path.join(__dirname, 'fixtures');
const logFile = process.argv[4] || '';
if (!Number.isInteger(port) || port < 1 || port > 65535) {
  console.error('usage: node fake-tally-tv.js <port> [fixturesDir] [logFile]');
  process.exit(2);
}
const rules = JSON.parse(fs.readFileSync(path.join(dir, 'map.json'), 'utf8'));
const fail = (process.env.FAKE_TALLY_FAIL || '').split('|').filter(Boolean);
const trickle = Number(process.env.FAKE_TALLY_TRICKLE_MS || 0);

function fixtureFor(text) {
  for (const r of rules) if (r.all.every((m) => text.includes(m))) return r.file;
  return 'empty.xml';
}

const server = http.createServer((req, res) => {
  const chunks = [];
  req.on('data', (c) => chunks.push(c));
  req.on('end', () => {
    const text = Buffer.concat(chunks).toString('utf8');
    if (fail.some((m) => text.includes(m))) {
      if (logFile) fs.appendFileSync(logFile, 'FAIL 500\n');
      res.writeHead(500, { 'Content-Type': 'text/plain' });
      res.end('fake Tally error');
      return;
    }
    const file = req.method === 'POST' ? fixtureFor(text) : 'empty.xml';
    const body = fs.readFileSync(path.join(dir, file));
    if (logFile) fs.appendFileSync(logFile, file + '\n');
    res.writeHead(200, { 'Content-Type': 'text/xml; charset=utf-8', 'Content-Length': body.length });
    if (!trickle) { res.end(body); return; }
    // a slow Tally: the answer in 10 pieces, trickle ms apart
    const size = Math.ceil(body.length / 10);
    let at = 0;
    const next = () => {
      if (res.destroyed) return;
      const piece = body.subarray(at, at + size); at += size;
      if (at >= body.length) { res.end(piece); return; }
      res.write(piece);
      setTimeout(next, trickle);
    };
    next();
  });
});
server.listen(port, '127.0.0.1', () => console.log('fake tally listening on 127.0.0.1:' + port));
