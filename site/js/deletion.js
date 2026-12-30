// Data-deletion page: shows the status of a Meta deletion request from ?code=
(function () {
  var box = document.getElementById('del-status');
  var code = new URLSearchParams(location.search).get('code');
  if (!box || !code) return;
  function say(text) { var p = document.createElement('p'); p.textContent = text; box.replaceChildren(p); }
  say('Checking your request...');
  fetch('/api/mkt/deletion-status?code=' + encodeURIComponent(code), { headers: { Accept: 'application/json' } })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (d) {
      if (d && d.ok && d.status !== 'done') say('Your deletion request ' + code + ' is still being processed. Part of it will be finished when Facebook sends the request again.');
      else if (d && d.ok) say('Your deletion request ' + code + ' was completed on ' + new Date(d.at * 1000).toLocaleDateString('en-IN', { day: 'numeric', month: 'long', year: 'numeric' }) + '.');
      else say('We could not find that request.');
    })
    .catch(function () { say('We could not find that request.'); });
})();
