// Marketing agent approval page. Opening the link only describes (GET); the Confirm click is the only thing that acts (POST).
(function () {
  const $ = s => document.querySelector(s);
  if (!$('#mkt-act')) return;
  const qs = new URLSearchParams(location.search);
  const tok = qs.get('t') || '';
  const ws = qs.get('w'); // member links name their workspace; owner links have none
  const msg = $('#mkt-msg'), sum = $('#mkt-sum'), form = $('#mkt-form'), btn = $('#mkt-go'), note = $('#mkt-note');
  let action = '', busy = false;
  const say = t => { msg.textContent = t; };
  const labels = { approve: 'Approve', changes: 'Send change request', reject: 'Reject' };
  if (!tok) { say('This link is not valid.'); return; }
  fetch('/api/mkt/act?' + (ws !== null ? 'w=' + encodeURIComponent(ws) + '&' : '') + 't=' + encodeURIComponent(tok), { headers: { Accept: 'application/json' } })
    .then(r => r.json()).then(d => {
      say(d.message || 'Something went wrong.');
      if (!d.ok || d.state !== 'ready') return;
      action = d.action;
      sum.textContent = d.campaign + ' \u2014 version ' + d.version + ' \u2014 ' + d.pieces + ' pieces';
      sum.hidden = false;
      btn.textContent = 'Confirm: ' + (labels[action] || 'Confirm');
      if (action === 'approve') $('#mkt-note-l').hidden = true;
      else $('#mkt-note-l').firstChild.textContent = action === 'changes' ? 'What should change? (required)' : 'Reason (optional)';
      form.hidden = false;
    }).catch(() => say('Network error. Please reload the page.'));
  btn.addEventListener('click', () => {
    if (busy) return;
    busy = true; btn.disabled = true;
    fetch('/api/mkt/act', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(Object.assign(ws !== null ? { w: ws } : {}, { t: tok, note: action === 'approve' ? '' : note.value })) })
      .then(r => r.json()).then(d => {
        say(d.message || 'Done.');
        if (d.ok || d.state !== 'ready') { form.hidden = true; sum.hidden = true; } else { busy = false; btn.disabled = false; }
      }).catch(() => { say('Network error. Please try again.'); busy = false; btn.disabled = false; });
  });
})();
