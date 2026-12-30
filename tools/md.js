// Tiny markdown -> HTML converter for blog posts. Everything is escaped first, then inline rules run.
const fs = require('fs'), path = require('path');
const esc = s => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

function inline(raw) {
  const codes = [];
  let s = esc(raw).replace(/`([^`]+)`/g, (_, c) => { codes.push('<code>' + c + '</code>'); return '\u0000' + (codes.length - 1) + '\u0000'; });
  s = s.replace(/\[([^\]]+)\]\(((?:[^()\s]|\([^()\s]*\))+)\)/g, (_, t, u) => /^(https?:\/\/|\/(?![\/\\]))/i.test(u) ? `<a href="${u}">${t}</a>` : t);
  s = s.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>').replace(/\*([^*]+)\*/g, '<em>$1</em>');
  return s.replace(/\u0000(\d+)\u0000/g, (_, i) => codes[i]);
}

function toHtml(src) {
  const lines = String(src).replace(/\r\n?/g, '\n').split('\n');
  const out = [];
  let i = 0;
  while (i < lines.length) {
    const l = lines[i];
    if (!l.trim()) { i++; continue; }
    if (/^```/.test(l)) {
      const buf = []; i++;
      while (i < lines.length && !/^```/.test(lines[i])) buf.push(lines[i++]);
      i++;
      out.push('<pre><code>' + esc(buf.join('\n')) + '</code></pre>');
    } else if (/^#{2,3}\s+/.test(l)) {
      const n = l.match(/^#+/)[0].length;
      out.push(`<h${n}>${inline(l.replace(/^#+\s+/, '').trim())}</h${n}>`);
      i++;
    } else if (/^[-*]\s+/.test(l) || /^\d+\.\s+/.test(l)) {
      const ol = /^\d+\./.test(l), re = ol ? /^\d+\.\s+/ : /^[-*]\s+/, items = [];
      while (i < lines.length && re.test(lines[i])) items.push('<li>' + inline(lines[i++].replace(re, '').trim()) + '</li>');
      out.push((ol ? '<ol>' : '<ul>') + items.join('') + (ol ? '</ol>' : '</ul>'));
    } else {
      const buf = [];
      while (i < lines.length && lines[i].trim() && !/^(```|#{2,3}\s|[-*]\s|\d+\.\s)/.test(lines[i])) buf.push(lines[i++].trim());
      out.push('<p>' + inline(buf.join(' ')) + '</p>');
    }
  }
  return out.join('\n');
}

function parse(file) {
  const raw = fs.readFileSync(file, 'utf8').replace(/\r\n?/g, '\n');
  const m = raw.match(/^---\n([\s\S]*?)\n---\n?([\s\S]*)$/);
  const meta = {};
  if (m) for (const ln of m[1].split('\n')) { const k = ln.match(/^(\w+):\s*(.*)$/); if (k) meta[k[1]] = k[2].trim(); }
  const slug = path.basename(file, '.md').replace(/^\d{4}-\d{2}-\d{2}-/, '');
  return { title: meta.title || slug, date: meta.date || '', description: meta.description || '', slug, html: toHtml(m ? m[2] : raw) };
}

module.exports = { toHtml, parse };
