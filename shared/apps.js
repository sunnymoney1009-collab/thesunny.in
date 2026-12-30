// thesunny.in app switcher: a brass "Apps" key (bottom-left) that opens a list of every thesunny.in app, one click each.
// One source (shared/apps.js); each app serves its own copy (tests/apps-switcher.test.js keeps them equal) because the
// apps' Content-Security-Policy only allows scripts from their own host. Mark the current app on the tag:
//   <script src="apps.js" data-app="gst-bill" defer></script>
// Apps with the thesunny.in single login open through thesunny.in/desk.html?go=<slug> (no second login).
// Styles are set through the CSSOM (element.style), which a CSP without 'unsafe-inline' still allows. Elements are built with createElement + textContent only.
(function () {
  if (window.__tsApps) return;
  window.__tsApps = true;
  var me = (document.currentScript && document.currentScript.getAttribute('data-app')) || '';
  var APPS = [
    ['gst-bill', '🧾', 'GST Bill', 'https://thesunny.in/desk.html?go=gst-bill'],
    ['hrms', '👥', 'HRMS & Payroll', 'https://thesunny.in/desk.html?go=hrms'],
    ['tview', '📈', 'Receivables (TVIEW)', 'https://thesunny.in/desk.html?go=tview'],
    ['endosmart-erp', '🏭', 'EndoSmart ERP', 'https://erp.thesunny.in/'],
    ['pc-remote', '🖥️', 'Office & Branch PC Remote', 'https://remote.thesunny.in/'],
    ['ecom', '🛒', 'E-com GSTR-1 tool', 'https://ecom.thesunny.in/'],
    ['desk', '🏠', 'My desk · thesunny.in', 'https://thesunny.in/desk.html']
  ];
  var css = function (el, o) { for (var k in o) el.style[k] = o[k]; return el; };
  var make = function (tag, o, text) { var el = css(document.createElement(tag), o || {}); if (text) el.textContent = text; return el; };
  var font = 'system-ui,-apple-system,"Segoe UI",Roboto,sans-serif';

  function build() {
    var wrap = make('div', { position: 'fixed', left: '14px', bottom: '14px', zIndex: '2147483000', fontFamily: font, fontSize: '14px', lineHeight: '1.4' });
    wrap.className = 'ts-apps';
    var key = make('button', {
      display: 'flex', alignItems: 'center', gap: '6px', padding: '8px 14px', borderRadius: '22px', cursor: 'pointer',
      border: '1px solid #6f5419', color: '#241903', fontWeight: '600', fontFamily: font, fontSize: '14px',
      background: 'linear-gradient(180deg,#f3dd9a,#c9a44c 55%,#a88332)',
      boxShadow: '0 1px 0 rgba(255,255,255,.55) inset,0 4px 10px rgba(0,0,0,.35)'
    }, '⋮⋮ Apps');
    key.type = 'button';
    key.setAttribute('aria-haspopup', 'true');
    key.setAttribute('aria-expanded', 'false');
    key.title = 'Switch to another thesunny.in app';
    var panel = make('nav', {
      display: 'none', position: 'absolute', left: '0', bottom: '46px', minWidth: '250px', padding: '8px',
      background: '#f6eedb', color: '#2b2118', border: '1px solid #cdb98f', borderTop: '4px solid #a88332', borderRadius: '8px',
      boxShadow: '0 1px 0 rgba(255,255,255,.6) inset,0 14px 30px rgba(20,8,0,.45)'
    });
    panel.setAttribute('aria-label', 'thesunny.in apps');
    panel.appendChild(make('div', { padding: '4px 8px 6px', fontSize: '12px', letterSpacing: '.06em', textTransform: 'uppercase', color: '#6b5a45' }, 'Open another app'));
    APPS.forEach(function (a) {
      var here = a[0] === me;
      var row = make(here ? 'span' : 'a', {
        display: 'flex', alignItems: 'center', gap: '10px', padding: '8px 10px', borderRadius: '6px', textDecoration: 'none',
        color: here ? '#6b5a45' : '#2b2118', background: here ? '#efe1bf' : 'transparent', cursor: here ? 'default' : 'pointer'
      });
      row.appendChild(make('span', { width: '22px', textAlign: 'center' }, a[1]));
      row.appendChild(make('span', { flex: '1' }, a[2]));
      if (here) row.appendChild(make('small', { fontSize: '11px' }, 'open now'));
      else {
        row.href = a[3];
        row.addEventListener('mouseenter', function () { row.style.background = '#efe1bf'; });
        row.addEventListener('mouseleave', function () { row.style.background = 'transparent'; });
      }
      panel.appendChild(row);
    });
    var open = function (on) { panel.style.display = on ? 'block' : 'none'; key.setAttribute('aria-expanded', on ? 'true' : 'false'); };
    key.addEventListener('click', function (e) { e.stopPropagation(); open(panel.style.display === 'none'); });
    document.addEventListener('click', function (e) { if (!wrap.contains(e.target)) open(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') open(false); });
    window.matchMedia && window.matchMedia('print').addListener && window.matchMedia('print').addListener(function (m) { wrap.style.display = m.matches ? 'none' : ''; });
    wrap.appendChild(panel);
    wrap.appendChild(key);
    document.body.appendChild(wrap);
  }
  if (document.body) build(); else document.addEventListener('DOMContentLoaded', build);
})();
