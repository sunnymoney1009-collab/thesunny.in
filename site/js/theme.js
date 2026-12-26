// thesunny.in theme: runs before first paint (loaded in <head>, not deferred). External file because CSP forbids inline scripts.
(function () {
  var root = document.documentElement, KEY = 'theme';
  function saved() { try { var v = localStorage.getItem(KEY); return v === 'dark' || v === 'light' ? v : null; } catch (e) { return null; } }
  function device() { return window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark'; }
  function apply(t) { root.dataset.theme = t; }
  apply(saved() || device());
  window.tsTheme = {
    get: function () { return root.dataset.theme === 'light' ? 'light' : 'dark'; },
    toggle: function () {
      var next = this.get() === 'light' ? 'dark' : 'light';
      apply(next);
      try { localStorage.setItem(KEY, next); } catch (e) { /* storage blocked: theme still switches for this visit */ }
    }
  };
})();
