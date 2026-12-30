// E-commerce GSTR-1 tool (demos/ecom/app): Meesho Table 13 from Tax_invoice_details + English-only UI.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs'), path = require('path');
const APP = path.join(__dirname, '..', 'demos/ecom/app');
const E = require(path.join(APP, 'engine.js'));

// Same columns as Meesho's Tax_invoice_details.xlsx (sheet Invoice_Info); numbers invented.
const H = ['Type', 'Order Date', 'Suborder No.', 'Product Description', 'HSN', 'Invoice No.'];
const row = (type, inv) => ({ 'Type': type, 'Order Date': '2026-10-05 10:00:00', 'Suborder No.': '123_1', 'Product Description': 'x', 'HSN': '6109', 'Invoice No.': inv });
const DATA = [
  row('INVOICE', 'qwert10500'), row('INVOICE', 'qwert9001'), row('INVOICE', 'qwert34000'),
  row('CREDIT NOTE', 'qwert26C12'), row('CREDIT NOTE', 'qwert26C40'), row('CREDIT NOTE', 'qwert26C7'),
  row('CREDIT_DISCOUNT', 'qwert26CD1'), row('CREDIT_DISCOUNT', 'qwert26CD3'),
  row('CREDIT_CONVERSION', 'qwert26CM1'),
];
const OPTS = { gstin: '07ABCDE1234F1Z2', fp: '102026', docIssue: true, eco: {} };

test('E-com: Meesho Tax_invoice_details is recognised as a Table 13 source, not as sales', () => {
  const d = E.detect(H, 'Tax_invoice_details.xlsx');
  assert.equal(d.platform, 'meesho');
  assert.equal(d.docs, true);
  const out = E.readSheet(DATA, H, 'Tax_invoice_details.xlsx');
  assert.equal(out.rows.length, 0, 'no sale rows');
  assert.equal(out.docs.length, 9);
  assert.deepEqual(out.docs.map(x => x.doc_num), [1, 1, 1, 5, 5, 5, 5, 5, 5]);
});

test('E-com: Meesho Table 13 = first/last number, count, 0 cancelled (Meesho numbers are not continuous)', () => {
  const out = E.readSheet(DATA, H, 'Tax_invoice_details.xlsx');
  const R = E.build([], { ...OPTS, docs: out.docs });
  const inv = R.doc_det.find(d => d.doc_num === 1).docs;
  assert.deepEqual(inv.map(({ num, ...x }) => x), [{ from: 'qwert9001', to: 'qwert34000', totnum: 3, cancel: 0, net_issue: 3 }]);
  const cn = R.doc_det.find(d => d.doc_num === 5).docs.map(({ num, ...x }) => x);
  assert.deepEqual(cn, [
    { from: 'qwert26C7', to: 'qwert26C40', totnum: 3, cancel: 0, net_issue: 3 },
    { from: 'qwert26CD1', to: 'qwert26CD3', totnum: 2, cancel: 0, net_issue: 2 },
    { from: 'qwert26CM1', to: 'qwert26CM1', totnum: 1, cancel: 0, net_issue: 1 },
  ]);
  assert.ok(R.json.doc_issue, 'Table 13 goes into the JSON');
  assert.equal(R.errs.length, 0, 'a docs-only upload needs no TCS GSTIN');
});

test('E-com: Table 13 switch off leaves Meesho documents out', () => {
  const out = E.readSheet(DATA, H, 'Tax_invoice_details.xlsx');
  const R = E.build([], { ...OPTS, docIssue: false, docs: out.docs });
  assert.equal(R.doc_det.length, 0);
});

test('E-com: Meesho sales without the invoice file give an English hint about Table 13', () => {
  const sale = { platform: 'meesho', kind: 'sale', date: new Date(2026, 9, 5), inv: '1_1', hsn: '6109', qty: 1, rt: 5, txval: 100, tax: 5, pos: '07', split: true, month: 10 };
  const R = E.build([sale], { ...OPTS, eco: { meesho: '07AACCF0683K1CU' } });
  assert.ok(R.warn.some(w => /Tax_invoice_details/.test(w) && /Table 13/.test(w)), R.warn.join(' | '));
});

test('E-com: the hand-typed Table 13 box is gone', () => {
  const h = fs.readFileSync(path.join(APP, 'index.html'), 'utf8'), a = fs.readFileSync(path.join(APP, 'app.js'), 'utf8');
  assert.ok(!/mdocBox|mdocRows/.test(h + a));
  assert.ok(!/manualDocs/.test(a));
});

test('E-com: every screen text is English (no Hinglish words left)', () => {
  const HINGLISH = /\b(daaliye|daalein|daal|mein|nahi|hai|hain|karein|karke|bharein|chunein|mahina|mahine|sahi|galat|haan|lagi|chhod\w*|khaali|joda|maana|apna|apne|aapka|aapki|aapke|kul|madad|sab|hatayein|ginti|pehle|pehla|aakhri|yahan|ye|jaati|hoti|upar|nateeja|reports? daaliye|liye|wala|wali|aur|ka|ki|ke|se|par)\b/i;
  for (const f of ['index.html', 'app.js', 'engine.js']) {
    const s = fs.readFileSync(path.join(APP, f), 'utf8');
    const lines = s.split('\n').map((l, i) => [i + 1, l]).filter(([, l]) => HINGLISH.test(l));
    assert.deepEqual(lines.map(([n, l]) => f + ':' + n + ' ' + l.trim().slice(0, 90)), [], f);
  }
  assert.match(fs.readFileSync(path.join(APP, 'index.html'), 'utf8'), /<html lang="en">/);
});
