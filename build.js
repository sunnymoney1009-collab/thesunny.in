// Builds the static site pages into ./site (node build.js). Shared header/footer live here.
const fs = require('fs'), path = require('path');
const OUT = path.join(__dirname, 'site');
const V = '12';
// GA4 Measurement ID (e.g. 'G-XXXXXXXXXX'). Empty = analytics off. Loads only after the visitor accepts cookies.
const GA_ID = 'G-162KZDJS7N';
// Google Tag Manager container (GA4 tags are configured inside GTM). Loads only after consent.
const GTM_ID = 'GTM-KFWW5RKV';
const LEGAL = [['privacy', 'Privacy Policy'], ['terms', 'Terms of Use']];
const NAV = [['index', 'Home'], ['about', 'About'], ['services', 'Services'], ['projects', 'Projects'], ['experience', 'Experience'], ['contact', 'Contact']];

const url = p => 'https://thesunny.in/' + (p === 'index' ? '' : p + '.html');
const head = (title, desc, page, extra = '') => `<!DOCTYPE html>
<html lang="en"${GA_ID ? ` data-ga="${GA_ID}"` : ''}${GTM_ID ? ` data-gtm="${GTM_ID}"` : ''}>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>${title}</title>
<meta name="description" content="${desc}">
${page === '404' ? '<meta name="robots" content="noindex">' : `<link rel="canonical" href="${url(page)}">`}
<meta property="og:type" content="website">
<meta property="og:title" content="${title}">
<meta property="og:description" content="${desc}">
<meta property="og:url" content="${url(page)}">
<meta property="og:site_name" content="Sunny Kumar">
<meta property="og:locale" content="en_IN">
<meta property="og:image" content="https://thesunny.in/img/og-sunny.jpg">
<meta property="og:image:width" content="1200"><meta property="og:image:height" content="630">
<meta property="og:image:alt" content="Sunny Kumar — I.T. Professional, thesunny.in">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="${title}">
<meta name="twitter:description" content="${desc}">
<meta name="twitter:image" content="https://thesunny.in/img/og-sunny.jpg">
<meta name="theme-color" content="#3a2211">
<link rel="icon" href="/favicon.ico" sizes="48x48">
<link rel="icon" href="/img/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/img/icon-180.png">
<link rel="manifest" href="/site.webmanifest">
<link rel="preload" href="/fonts/inter.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/fonts/playfair.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/css/style.css?v=${V}">
${extra}</head>
<body>
<header class="site-header">
 <div class="wrap">
  <a class="nameplate brass brushed" href="/" title="Home">
   <span class="screw l"></span><span class="screw r"></span>
   <b class="engraved">SUNNY KUMAR</b><small class="engraved">I.T. Professional</small>
  </a>
  <button class="drawer-btn key" aria-expanded="false" aria-controls="nav">Menu</button>
  <nav class="nav" id="nav" aria-label="Main">
   ${NAV.map(([p, t]) => `<a class="key" data-page="${p}" href="/${p === 'index' ? '' : p + '.html'}">${t}</a>`).join('\n   ')}
   <a class="key" data-page="login" id="acct-key" href="/login.html">Login</a>
   <button class="switch brass" aria-pressed="true" title="Desk lamp on/off" aria-label="Desk lamp on or off"><span class="screw t"></span><span class="rocker"></span><span class="screw b"></span></button>
  </nav>
 </div>
</header>
<main>
`;

const foot = `</main>
<footer class="site-footer">
 <div class="wrap">
  <div class="footer-plate brass brushed"><span class="screw tl"></span><span class="screw tr"></span><span class="screw bl"></span><span class="screw br"></span>
   <b class="engraved">SUNNY KUMAR</b><p class="engraved">Servers &middot; Cloud &middot; Mail &middot; Web Apps</p></div>
  <div class="footer-links">${NAV.map(([p, t]) => `<a class="key" href="/${p === 'index' ? '' : p + '.html'}">${t}</a>`).join('')}</div>
  <div class="footer-legal">${LEGAL.map(([p, t]) => `<a href="/${p}.html">${t}</a>`).join(' &middot; ')} &middot; <button type="button" data-cookie-settings>Cookie settings</button></div>
  <small>&copy; <span data-year></span> Sunny Kumar &middot; <a href="mailto:info@thesunny.in">info@thesunny.in</a> &middot; thesunny.in</small>
 </div>
</footer>
<div class="cookie" id="cookie" role="dialog" aria-label="Cookie choice" hidden>
 <p>&#127850; This site uses one small setting (desk lamp) in your browser. With your OK, it also uses <b>Google Analytics</b> cookies to count visits &mdash; no ads, no selling of data. <a href="/privacy.html">Privacy Policy</a></p>
 <div class="row"><button type="button" class="btn btn-leather" data-consent="denied">Only essential</button><button type="button" class="btn btn-brass brass" data-consent="granted">Accept analytics</button></div>
</div>
<script src="/js/main.js?v=${V}" defer></script>
<script src="/js/account.js?v=${V}" defer></script>
</body>
</html>
`;

const plaque = t => `<span class="plaque brass brushed engraved"><span class="screw l"></span><span class="screw r"></span>${t}</span>`;

// ---------- content ----------
const services = [
  ['🖥️', 'Servers &amp; IT Infrastructure', 'Windows Server, Ubuntu/Linux, IIS and remote desktop farms that stay up.', ['Server setup, hardening &amp; patching', 'RDP / TSplus for remote branches', 'Active monitoring &amp; health checks', 'Fixing slow, hanging systems']],
  ['✉️', 'Business Email Hosting', 'Your own professional mail server &mdash; no per-user fees.', ['Self-hosted Mailcow / webmail', 'Migration from old servers, zero mail loss', 'SPF, DKIM, DMARC &amp; spam filtering', 'Outlook, phone &amp; webmail setup']],
  ['☁️', 'Cloud &amp; Hosting', 'Oracle Cloud, Docker and DNS done properly.', ['Cloud VMs &amp; Docker deployments', 'Free SSL (Let&rsquo;s Encrypt) &amp; auto-renew', 'Cloudflare / GoDaddy DNS', 'cPanel &amp; website migrations']],
  ['⚙️', 'Web &amp; App Development', 'Business apps that match how your team really works.', ['React, Node.js, PHP &amp; MySQL', 'Firebase &amp; PostgreSQL back-ends', 'Android apps (Flutter / WebView)', 'Dashboards, reports &amp; admin panels']],
  ['📊', 'Tally &amp; ERP Integration', 'Your accounting data, live in the browser.', ['Tally XML / ODBC data sync', 'Receivables, GST &amp; billing tools', 'Multi-company dashboards', 'ERP &harr; Tally invoice links']],
  ['🛡️', 'Backup, Security &amp; VPN', 'Sleep well &mdash; your data has a second home.', ['Automated, verified backups', 'Off-site copy over private VPN', 'Firewall, brute-force protection', 'Failure alerts by email']],
];
const projects = [
  ['CASE 01', 'DEPLOYED', 'Company Mail Server &rarr; Cloud', 'Moved an organisation&rsquo;s complete email from an ageing on-premise server to a self-hosted Mailcow platform on Oracle Cloud.', ['100+ mailboxes migrated with full history', 'SPF / DKIM / DMARC + cloud relay for delivery', 'Webmail, Outlook &amp; mobile access', 'Added more domains on the same server later'], ['Mailcow', 'Oracle Cloud', 'Docker', 'DNS']],
  ['CASE 02', 'LIVE', 'Receivables &amp; Tally Sync Platform', 'A web platform where a Windows agent syncs Tally data every few minutes so management sees receivables from anywhere.', ['Multi-company &amp; multi-user access', 'Server-driven sync jobs, auto clean-up', 'Android app wrapper for the team', 'Ageing, follow-ups &amp; GST documents'], ['PHP', 'MySQL', 'Tally XML', 'PowerShell']],
  ['CASE 03', 'LIVE', 'ERP for a Medical-Device Maker', 'An ERP covering orders, components, inventory, asset bank and staff &mdash; built around the real workflow of branches.', ['Order to delivery tracking', 'Asset &amp; SIM / device register', 'Cloud backups + database mirror', 'Role-based dashboards'], ['React', 'Firebase', 'Supabase', 'Cloudinary']],
  ['CASE 04', 'LIVE', 'HRMS &amp; Payroll System', 'A modern HR and payroll portal that imported years of data from a legacy payroll package.', ['Employees, attendance &amp; leave', 'Payroll with statutory components', 'Legacy data import &amp; checks', 'Hosted on the company&rsquo;s own server'], ['React', 'Express', 'PostgreSQL', 'IIS']],
  ['CASE 05', 'RUNNING', 'Automated Tally Backup System', 'Twice-daily snapshot backups of accounting data with verification and an off-site copy over a private VPN.', ['VSS snapshot &rarr; verified zip', '14-copy rotation, disk-space guard', 'Resume-able off-site copy (Tailscale)', 'Email alert on any failure'], ['Windows Server', 'PowerShell', 'Tailscale', 'Robocopy']],
  ['CASE 06', 'LIVE', 'Remote Access Portal', 'A secure web portal so branch staff reach office systems from anywhere without exposing the servers.', ['Per-user access &amp; approvals', 'Works from any browser', 'Activity log for admins', 'Runs on the company&rsquo;s own server'], ['PHP', 'MySQL', 'Windows Server', 'RDP']],
];
const demos = [
  ['gst-bill', 'bill.thesunny.in', '🧾', 'GST Bill', 'GST invoices, customers, items and reports in the browser.'],
  ['tally-web', 'tally.thesunny.in', '📒', 'Tally Web', 'See Tally ledgers, outstanding and vouchers from any browser &mdash; demo company data.'],
  ['hrms', 'hrms.thesunny.in', '👥', 'HRMS &amp; Payroll', 'Employees, attendance, leave and payroll with statutory components &mdash; sample staff.'],
  ['endosmart-erp', 'erp.thesunny.in', '🏭', 'EndoSmart ERP', 'Orders, components, inventory, asset bank and staff &mdash; built for a medical-device maker.'],
  ['tview', 'tview.thesunny.in', '📈', 'TVIEW Receivables', 'Receivables, ageing and follow-ups from Tally data, multi-company &mdash; sample companies.'],
];
const demoCard = ([slug, host, ic, t, d], i) => `<article class="index-card demo-card reveal"><span class="pin ${['', 'g', 'b', 'y'][i % 4]}"></span><span class="icon">${ic}</span>
  <h3>${t}</h3><p>${d}</p><p class="demo-host">${host}</p>
  <a class="btn btn-brass brass" data-demo-host="${host}" href="/signup.html">Try free for 90 days &rarr;</a></article>`;
const keycaps = [
  ['Windows Server', 'IIS · RDP', 'dark'], ['Linux', 'Ubuntu', 'dark'], ['Docker', 'Compose', 'dark'], ['Oracle Cloud', 'OCI', 'accent'],
  ['Mailcow', 'Postfix · Dovecot', ''], ['Cloudflare', 'DNS · SSL', ''], ['Tailscale', 'VPN', ''], ['PowerShell', 'automation', 'dark'],
  ['React', 'Vite', 'accent'], ['Node.js', 'Express · NestJS', ''], ['PHP', 'MySQL', ''], ['PostgreSQL', 'Prisma', ''],
  ['Firebase', 'Functions', ''], ['Flutter', 'Android', ''], ['Tally', 'XML · ODBC', 'accent'], ['cPanel', 'hosting', 'dark'],
];
const gauges = [['Servers &amp; Infra', 92, 'Windows, Linux, uptime'], ['Cloud &amp; Mail', 90, 'OCI, Mailcow, DNS'], ['Web Apps', 86, 'React, Node, PHP'], ['Tally / ERP', 88, 'Sync &amp; dashboards']];

const card = ([ic, t, d, li], i) => `<article class="index-card reveal"><span class="pin ${['', 'g', 'b', 'y'][i % 4]}"></span><span class="icon">${ic}</span>
  <h3>${t}</h3><p>${d}</p><ul>${li.map(x => `<li>${x}</li>`).join('')}</ul></article>`;
const folder = ([tab, st, t, d, li, tags]) => `<article class="folder reveal" data-tab="${tab}"><span class="paperclip"></span><span class="stamp">${st}</span>
  <h3>${t}</h3><div class="sheet"><p>${d}</p><ul>${li.map(x => `<li>${x}</li>`).join('')}</ul></div>
  <div class="tags">${tags.map(x => `<span class="tag">${x}</span>`).join('')}</div></article>`;
const gauge = ([t, v, s]) => `<div class="gauge leather"><div class="dial"><span class="needle" data-value="${v}"></span><span class="hub"></span><span class="val">${v}%</span></div><h3 class="embossed gauge-t">${t}</h3><p>${s}</p></div>`;
const keycapHtml = ([t, s, c]) => `<span class="keycap ${c}">${t}<small>${s}</small></span>`;
const cta = `<section class="section"><div class="wrap"><div class="envelope-cta reveal">
  <div class="stamp-post"><div>THE<br>SUNNY<br>POST</div></div>
  <div class="wax">SK</div>
  <h2>Have a server, mail or app problem?</h2>
  <p>Tell me what is slowing your business down. I usually reply within one working day.</p>
  <a class="btn btn-brass brass" href="/contact.html">Write me a letter &rarr;</a>
</div></div></section>`;

const ld = `<script type="application/ld+json">${JSON.stringify({ '@context': 'https://schema.org', '@graph': [
  { '@type': 'Person', '@id': 'https://thesunny.in/#sunny', name: 'Sunny Kumar', jobTitle: 'I.T. Professional', url: 'https://thesunny.in/', image: 'https://thesunny.in/img/sunny-square.jpg', email: 'mailto:info@thesunny.in', address: { '@type': 'PostalAddress', addressCountry: 'IN' },
    knowsAbout: ['IT infrastructure', 'Windows Server', 'Linux', 'Email hosting', 'Oracle Cloud', 'Docker', 'Tally integration', 'Web development', 'React', 'Node.js', 'PHP'] },
  { '@type': 'WebSite', '@id': 'https://thesunny.in/#site', url: 'https://thesunny.in/', name: 'Sunny Kumar — I.T. Professional', publisher: { '@id': 'https://thesunny.in/#sunny' } }] })}</script>
`;
const pages = {};
pages.index = head('Sunny Kumar — I.T. Professional | Servers, Cloud, Mail & Web Apps', 'Sunny Kumar is an I.T. professional in India: servers, cloud hosting, business email, Tally integration and custom web apps.', 'index', ld) + `
<section class="hero"><div class="wrap hero-grid">
 <div class="leather">
  <span class="eyebrow">Hello, namaste &mdash;</span>
  <h1 class="embossed">I&rsquo;m <span class="gold-foil">Sunny Kumar</span></h1>
  <div class="role">I.T. Professional &middot; Infrastructure &amp; Full-Stack Developer</div>
  <p class="lede">I keep businesses running &mdash; servers that don&rsquo;t hang, email that always arrives, backups that are really there, and web apps built around how your team actually works.</p>
  <div class="cta"><a class="btn btn-brass brass" href="/projects.html">See my work &rarr;</a><a class="btn btn-leather" href="/contact.html">Let&rsquo;s talk</a></div>
  <div class="status-led"><i></i> Available for new projects &amp; IT support</div>
 </div>
 <div class="frame-wrap">
  <div class="frame brass brushed"><div class="mat"><picture><source srcset="/img/sunny-kumar-sm.webp 360w, /img/sunny-kumar.webp 800w" sizes="(max-width:980px) 80vw, 460px" type="image/webp"><img src="/img/sunny-kumar.jpg" srcset="/img/sunny-kumar-sm.jpg 360w, /img/sunny-kumar.jpg 800w" sizes="(max-width:980px) 80vw, 460px" width="800" height="904" alt="Sunny Kumar, I.T. Professional, smiling in a navy blazer" fetchpriority="high"></picture></div>
   <span class="label brass engraved">SUNNY KUMAR</span></div>
  <div class="badge" aria-hidden="true"><div class="clip brass"></div><picture><source srcset="/img/sunny-kumar-sm.webp" type="image/webp"><img src="/img/sunny-kumar-sm.jpg" width="360" height="407" alt="" loading="lazy"></picture><b>SUNNY KUMAR</b>IT / SYSTEMS<div class="bar"></div></div>
 </div>
</div></section>

<section class="section" style="padding-top:30px"><div class="wrap">
 <div class="section-title">${plaque('Instrument Panel')}<h2 class="gold-foil" style="margin-top:16px">Skills at a glance</h2><p>What I work on every day &mdash; my own reading of the dials.</p></div>
 <div class="gauges">${gauges.map(gauge).join('')}</div>
</div></section>

<section class="section"><div class="wrap">
 <div class="section-title">${plaque('What I Do')}<h2 class="gold-foil" style="margin-top:16px">Pinned to my board</h2></div>
 <div class="cork"><div class="cards">${services.slice(0, 3).map(card).join('')}</div>
  <p style="text-align:center;margin-top:34px"><a class="btn btn-leather" href="/services.html">All six services &rarr;</a></p></div>
</div></section>

<section class="section"><div class="wrap">
 <div class="section-title">${plaque('Case Files')}<h2 class="gold-foil" style="margin-top:16px">Recent work</h2><p>Real systems, running in production today.</p></div>
 <div class="folders">${projects.slice(0, 3).map(folder).join('')}</div>
 <p style="text-align:center;margin-top:40px"><a class="btn btn-brass brass" href="/projects.html">Open all case files &rarr;</a></p>
</div></section>

<section class="section"><div class="wrap">
 <div class="section-title">${plaque('How I Work')}<h2 class="gold-foil" style="margin-top:16px">Four simple steps</h2></div>
 <div class="crt reveal"><div class="screen" data-type='["sunny@desk:~$ ./start-project --client you","[1/4] LISTEN   Understand the problem, the people, the budget","[2/4] PLAN     Simple design, clear cost, no surprises","[3/4] BUILD    Ship in small steps, test on real data","[4/4] SUPPORT  Backups, monitoring, quick fixes when needed","Status: READY  (reply within 1 working day)"]'>sunny@desk:~$ ./start-project</div>
  <div class="knobs"><span class="power"></span><span class="knob"></span><span class="knob"></span></div></div>
</div></section>
${cta}` + foot;

pages.about = head('About Sunny Kumar — I.T. Professional', 'About Sunny Kumar: an I.T. professional who manages servers, mail, cloud and builds business web apps.', 'about') + `
<section class="page-hero"><div class="wrap">${plaque('About Me')}<h1 class="gold-foil">The person behind the servers</h1><p>Practical, hands-on and calm under pressure &mdash; the person you call when something important stops working.</p></div></section>
<section class="section" style="padding-top:20px"><div class="wrap">
 <div class="journal reveal">
  <div class="page left">
   <div class="polaroid"><span class="tape"></span><picture><source srcset="/img/sunny-kumar.webp" type="image/webp"><img src="/img/sunny-kumar.jpg" width="800" height="904" alt="Portrait of Sunny Kumar" loading="lazy"></picture><span>Sunny Kumar</span></div>
   <ul class="facts">
    <li><b>Name</b> Sunny Kumar</li>
    <li><b>Role</b> I.T. Professional</li>
    <li><b>Focus</b> Infrastructure, cloud &amp; web apps</li>
    <li><b>Based in</b> India &middot; works remotely too</li>
    <li><b>Languages</b> Hindi, English</li>
    <li><b>Email</b> <a href="mailto:info@thesunny.in">info@thesunny.in</a></li>
   </ul>
  </div>
  <div class="page right">
   <h2>Hi, I&rsquo;m Sunny.</h2>
   <p>I look after the technology that a growing company depends on &mdash; office servers, remote access for branches, the mail server, accounting data and the custom software in between.</p>
   <p>Over time I moved from &ldquo;fixing things&rdquo; to <span class="handwrite">building things</span>: ERP and HR systems, a Tally sync platform used daily by management, automated backups, and a full move of company email to the cloud.</p>
   <p>I like simple solutions that the team can actually use, honest timelines, and leaving every system better documented than I found it.</p>
   <p class="handwrite" style="font-size:1.15rem;margin-top:24px">&mdash; Sunny</p>
  </div>
 </div>
</div></section>
<section class="section"><div class="wrap">
 <div class="section-title">${plaque('My Toolbox')}<p>Press a key &mdash; these are the tools I use every week.</p></div>
 <div class="leather reveal"><div class="keycaps">${keycaps.map(keycapHtml).join('')}</div></div>
</div></section>
<section class="section"><div class="wrap">
 <div class="section-title">${plaque('What I Believe')}</div>
 <div class="cork"><div class="cards">
  ${card(['🔧', 'Keep it simple', 'The best system is the one your team understands.', ['Plain-language explanations', 'No unnecessary tools or fees']], 0)}
  ${card(['💾', 'Backups first', 'Before any change, there is a copy to go back to.', ['Tested restores', 'Changes made off-hours']], 1)}
  ${card(['📒', 'Write it down', 'Every server, password vault and process documented.', ['Handover-ready notes', 'No single point of failure']], 2)}
 </div></div>
</div></section>
${cta}` + foot;

pages.services = head('Services — Sunny Kumar | IT Infrastructure, Email, Cloud & Web Apps', 'Services by Sunny Kumar: server management, business email hosting, cloud & DNS, web/app development, Tally integration, backups and VPN.', 'services') + `
<section class="page-hero"><div class="wrap">${plaque('Services')}<h1 class="gold-foil">Everything pinned to my board</h1><p>From a single mailbox to a full company IT setup &mdash; pick what you need.</p></div></section>
<section class="section" style="padding-top:20px"><div class="wrap">
 <div class="cork"><div class="cards">${services.map(card).join('')}</div></div>
</div></section>
<section class="section"><div class="wrap">
 <div class="section-title">${plaque('Ways To Work Together')}</div>
 <div class="gauges plans">
  <div class="leather reveal"><span class="eyebrow">Option 1</span><h3 class="embossed" style="font-size:1.6rem;margin:8px 0">One-time Setup</h3><p style="color:#dbe8dc">A defined job &mdash; new mail server, migration, SSL, backup system &mdash; with a fixed quote up front.</p></div>
  <div class="leather reveal"><span class="eyebrow">Option 2</span><h3 class="embossed" style="font-size:1.6rem;margin:8px 0">Monthly Support</h3><p style="color:#dbe8dc">Ongoing care for servers, mail and backups: monitoring, updates, and quick help when something breaks.</p></div>
  <div class="leather reveal"><span class="eyebrow">Option 3</span><h3 class="embossed" style="font-size:1.6rem;margin:8px 0">Custom Build</h3><p style="color:#dbe8dc">A web app, dashboard or Android app built in small, visible steps with your team&rsquo;s feedback.</p></div>
 </div>
</div></section>
${cta}` + foot;

pages.projects = head('Projects — Sunny Kumar | Live Demos & Case Files', 'Try Sunny Kumar\'s projects free for 90 days: GST Bill, Tally Web, HRMS & Payroll, EndoSmart ERP and TVIEW receivables. Plus case files.', 'projects') + `
<section class="page-hero"><div class="wrap">${plaque('Projects')}<h1 class="gold-foil">Try my projects &mdash; free for 90 days</h1><p>Sign up once and open every demo below on its own address. Demo data only &mdash; no real company data.</p></div></section>
<section class="section" style="padding-top:20px"><div class="wrap">
 <div class="cork"><div class="cards">${demos.map(demoCard).join('')}</div></div>
 <p style="text-align:center;margin-top:30px"><a class="btn btn-leather" href="/plans.html">See plans after the trial &rarr;</a></p>
</div></section>
<section class="section"><div class="wrap">
 <div class="section-title">${plaque('Case Files')}<h2 class="gold-foil" style="margin-top:16px">How they were built</h2><p>Client names are kept private &mdash; the work speaks for itself.</p></div>
 <div class="folders">${projects.map(folder).join('')}</div>
</div></section>
${cta}` + foot;

pages.experience = head('Experience — Sunny Kumar | Resume', 'Experience and skills of Sunny Kumar, I.T. professional: infrastructure, cloud, email, Tally/ERP and web development.', 'experience') + `
<section class="page-hero"><div class="wrap">${plaque('Experience')}<h1 class="gold-foil">From the notebook</h1><p>What I do, where, and the skills I bring to every job.</p></div></section>
<section class="section" style="padding-top:20px"><div class="wrap">
 <div class="notebook reveal"><div class="rings"><span></span><span></span><span></span><span></span><span></span><span></span></div>
  <div class="timeline-item"><div class="when">Present</div><h3>I.T. Infrastructure &amp; Systems Lead</h3><div class="where">Medical-device manufacturer &middot; India (head office + branches)</div>
   <ul><li>Run Windows servers, remote desktop access and accounting systems for many branches</li><li>Moved company email to a self-hosted cloud mail platform</li><li>Built and maintain in-house ERP, HRMS and Tally dashboards</li><li>Designed the automated backup &amp; off-site copy system</li></ul></div>
  <div class="timeline-item"><div class="when">Present</div><h3>Independent Developer &amp; IT Consultant</h3><div class="where">thesunny.in &middot; remote</div>
   <ul><li>Business email hosting and domain / DNS setup for clients</li><li>Web apps, admin panels and Android apps</li><li>Website hosting, SSL and migrations</li></ul></div>
  <div class="timeline-item"><div class="when">Always</div><h3>Learning &amp; Building</h3><div class="where">Cloud, automation, security</div>
   <ul><li>Oracle Cloud, Docker and Linux administration</li><li>PowerShell automation for Windows environments</li><li>Modern web stacks: React, Node.js, PostgreSQL</li></ul></div>
 </div>
</div></section>
<section class="section"><div class="wrap">
 <div class="section-title">${plaque('Skill Dials')}<h2 class="gold-foil" style="margin-top:16px">Skills at a glance</h2></div>
 <div class="gauges">${gauges.map(gauge).join('')}</div>
</div></section>
<section class="section"><div class="wrap">
 <div class="section-title">${plaque('Keyboard Of Skills')}</div>
 <div class="leather reveal"><div class="keycaps">${keycaps.map(keycapHtml).join('')}</div></div>
</div></section>
${cta}` + foot;

pages.contact = head('Contact — Sunny Kumar | info@thesunny.in', 'Contact Sunny Kumar for IT support, business email, cloud hosting or a custom web app. Email info@thesunny.in.', 'contact') + `
<section class="page-hero"><div class="wrap">${plaque('Contact')}<h1 class="gold-foil">Write me a letter</h1><p>Fill in the blanks, press <b>Seal &amp; send</b> &mdash; your letter goes straight to <b>info@thesunny.in</b>.</p></div></section>
<section class="section" style="padding-top:20px"><div class="wrap">
 <form class="letter paper reveal" id="letter-form" action="/send.php" method="post" novalidate>
  <div class="hp" aria-hidden="true"><label>Website<input name="website" tabindex="-1" autocomplete="off"></label></div><input type="hidden" name="ts" value="">
  <div class="head"><div><h2 style="font-size:1.6rem">Dear Sunny,</h2><span class="handwrite">thesunny.in</span></div><div class="wax" style="width:64px;height:64px;font-size:1.1rem;margin:0">SK</div></div>
  <div class="row"><div><label for="f-name">My name is</label><input id="f-name" name="name" required minlength="2" maxlength="80" autocomplete="name"></div>
   <div><label for="f-email">You can reply to</label><input id="f-email" name="email" type="email" required maxlength="120" autocomplete="email"></div></div>
  <div class="row"><div><label for="f-phone">Phone (optional)</label><input id="f-phone" name="phone" type="tel" maxlength="25" autocomplete="tel"></div>
   <div><label for="f-topic">I need help with</label><select id="f-topic" name="topic">
    <option>Business email</option><option>Servers / IT support</option><option>Cloud hosting / DNS</option><option>Web or app development</option><option>Tally / ERP integration</option><option>Backups &amp; security</option><option>Plan / subscription</option><option>Something else</option></select></div></div>
  <label for="f-msg">Here&rsquo;s what&rsquo;s going on</label><textarea id="f-msg" name="message" required minlength="10" maxlength="5000"></textarea>
  <div class="captcha"><div><label for="f-cap">Quick check &mdash; what is <span class="q" id="cap-q">&hellip;</span> ?</label><input id="f-cap" name="captcha" inputmode="numeric" required maxlength="3" autocomplete="off"></div><button type="button" class="redo" id="cap-redo">new sum</button><input type="hidden" name="ctoken" value=""></div>
  <div class="sign"><span class="handwrite">Thanks!</span><button class="btn btn-brass brass" type="submit">Seal &amp; send &rarr;</button></div>
  <p class="handwrite" style="font-size:.85rem;margin-top:14px">Your details are used only to reply to you &mdash; see the <a href="/privacy.html">Privacy Policy</a>.</p>
  <p id="letter-status" class="letter-status" role="status" aria-live="polite" hidden></p>
 </form>
 <div class="contact-cards">
  <div class="rolodex reveal"><div class="ic">✉️</div><h3>Email</h3><a href="mailto:info@thesunny.in">info@thesunny.in</a></div>
  <div class="rolodex reveal"><div class="ic">🌐</div><h3>Website</h3><a href="https://thesunny.in">thesunny.in</a></div>
  <div class="rolodex reveal"><div class="ic">⏱️</div><h3>Reply time</h3><p>Within 1 working day</p></div>
 </div>
</div></section>` + foot;

pages['404'] = head('Page not found — Sunny Kumar', 'This page could not be found.', '404') + `
<section class="page-hero"><div class="wrap">${plaque('Error 404')}<h1 class="gold-foil">This file is missing from the cabinet</h1><p>The page you were looking for isn&rsquo;t here.</p><p style="margin-top:26px"><a class="btn btn-brass brass" href="/">Back to the desk &rarr;</a></p></div></section>` + foot;

const acct = (h1, intro, body) => `<section class="page-hero"><div class="wrap">${plaque(h1)}<h1 class="gold-foil">${intro}</h1></div></section>
<section class="section" style="padding-top:20px"><div class="wrap">${body}</div></section>`;
const status = '<p id="acct-status" class="letter-status" role="status" aria-live="polite" hidden></p>';
const capRow = '<div class="captcha"><div><label for="f-cap">Quick check &mdash; what is <span class="q" id="cap-q">&hellip;</span> ?</label><input id="f-cap" name="captcha" inputmode="numeric" required maxlength="3" autocomplete="off"></div><button type="button" class="redo" id="cap-redo">new sum</button><input type="hidden" name="ctoken" value=""></div>';
const form = (id, inner, btn) => `<form class="letter paper acct-form reveal" id="${id}" novalidate>${inner}<div class="sign"><span class="handwrite">thesunny.in</span><button class="btn btn-brass brass" type="submit">${btn}</button></div>${status}</form>`;
const fld = (id, label, attrs) => `<label for="${id}">${label}</label><input id="${id}" ${attrs}>`;
pages.signup = head('Sign up — thesunny.in | 90-day free trial', 'Create a free thesunny.in account and try every project demo for 90 days.', 'signup', '<meta name="robots" content="noindex">\n') + acct('Sign up', 'Start your 90-day free trial', form('signup-form',
  fld('f-name', 'Your name', 'name="name" required minlength="2" maxlength="80" autocomplete="name"') + fld('f-email', 'Email', 'name="email" type="email" required maxlength="120" autocomplete="email"') +
  fld('f-pass', 'Password (8+ characters)', 'name="password" type="password" required minlength="8" maxlength="200" autocomplete="new-password"') + capRow +
  '<p class="handwrite" style="font-size:.85rem;margin-top:14px">By signing up you accept the <a href="/terms.html">Terms</a> and <a href="/privacy.html">Privacy Policy</a>. Already have an account? <a href="/login.html">Log in</a></p>', 'Create account &rarr;')) + foot;
pages.login = head('Log in — thesunny.in', 'Log in to your thesunny.in desk.', 'login', '<meta name="robots" content="noindex">\n') + acct('Log in', 'Welcome back to your desk', form('login-form',
  fld('f-email', 'Email', 'name="email" type="email" required maxlength="120" autocomplete="email"') + fld('f-pass', 'Password', 'name="password" type="password" required autocomplete="current-password"') +
  '<p class="handwrite" style="font-size:.85rem;margin-top:14px"><a href="/forgot.html">Forgot password?</a> &middot; New here? <a href="/signup.html">Start a free trial</a></p>', 'Log in &rarr;')) + foot;
pages.verify = head('Confirm email — thesunny.in', 'Confirm your thesunny.in email.', 'verify', '<meta name="robots" content="noindex">\n') + acct('Confirm email', 'Confirming your email&hellip;', `<div class="letter paper">${status}<p style="margin-top:18px"><a class="btn btn-brass brass" href="/login.html">Log in &rarr;</a></p></div>`) + foot;
pages.forgot = head('Forgot password — thesunny.in', 'Reset your thesunny.in password.', 'forgot', '<meta name="robots" content="noindex">\n') + acct('Password', 'Forgot your password?', form('forgot-form', fld('f-email', 'Your account email', 'name="email" type="email" required maxlength="120" autocomplete="email"'), 'Send reset link &rarr;')) + foot;
pages.reset = head('New password — thesunny.in', 'Set a new thesunny.in password.', 'reset', '<meta name="robots" content="noindex">\n') + acct('Password', 'Choose a new password', form('reset-form', fld('f-pass', 'New password (8+ characters)', 'name="password" type="password" required minlength="8" maxlength="200" autocomplete="new-password"'), 'Save password &rarr;')) + foot;
pages.desk = head('My desk — thesunny.in', 'Your thesunny.in trial, plan and project demos.', 'desk', '<meta name="robots" content="noindex">\n') + acct('My Desk', 'Hello<span id="desk-name"></span>', `
 ${status}
 <div class="desk-grid">
  <div class="gauge leather"><div class="dial"><span class="needle" id="desk-needle"></span><span class="hub"></span><span class="val" id="desk-days">&hellip;</span></div><h3 class="embossed" id="desk-state">Loading&hellip;</h3><p id="desk-ends"></p></div>
  <div class="leather"><span class="eyebrow">Your projects</span><div id="desk-projects" class="desk-projects"></div>
   <p style="margin-top:22px"><a class="btn btn-leather" href="/plans.html" id="desk-plans">Plans</a> <button class="btn btn-leather" type="button" id="desk-logout">Log out</button></p></div>
 </div>`) + foot;
pages.plans = head('Plans — thesunny.in | after your free trial', 'Plans to keep using Sunny Kumar\'s project demos after the 90-day free trial.', 'plans') + acct('Plans', 'Keep your desk open after the trial', `
 <p id="plans-note" style="text-align:center;margin:-10px 0 30px">Every new account gets <b>90 days free</b>. After that, pick a plan. In this first version payment is by UPI or bank transfer &mdash; write to me and I switch your plan on the same day.</p>
 <div class="gauges plans" id="plans-list"></div>
 <p id="acct-status" class="letter-status" role="status" aria-live="polite" hidden style="text-align:center"></p>`) + foot;
pages.admin = head('Admin — thesunny.in', 'Owner admin.', 'admin', '<meta name="robots" content="noindex, nofollow">\n') + acct('Admin', 'Owner desk', `
 <form class="letter paper acct-form" id="admin-login" novalidate>
  <label for="a-user">User</label><input id="a-user" name="user" required autocomplete="username">
  <label for="a-pass">Password</label><input id="a-pass" name="password" type="password" required autocomplete="current-password">
  <label for="a-code">6-digit code (Google Authenticator)</label><input id="a-code" name="code" inputmode="numeric" maxlength="6" required autocomplete="one-time-code">
  <div class="sign"><span class="handwrite">owner only</span><button class="btn btn-brass brass" type="submit">Open &rarr;</button></div>${status}
 </form>
 <div id="admin-app" hidden>
  <div class="admin-tabs"><button class="key active" data-tab="users">Users</button><button class="key" data-tab="plans">Plans</button><button class="key" data-tab="payments">Payments</button><button class="key" data-tab="settings">Settings</button><button class="key" id="admin-logout">Log out</button></div>
  <p id="admin-msg" class="letter-status" role="status" aria-live="polite" hidden></p>
  <div class="paper admin-panel" id="admin-panel"></div>
 </div>`) + foot.replace('<script src="/js/account.js', '<script src="/js/admin.js?v=' + V + '" defer></script>\n<script src="/js/account.js');
const legal = (h1, intro, body) => `<section class="page-hero"><div class="wrap">${plaque(h1)}<h1 class="gold-foil">${intro}</h1></div></section>
<section class="section" style="padding-top:20px"><div class="wrap"><article class="legal paper reveal"><p class="updated">Last updated: 20 December 2026 (accounts, plans &amp; online payment added)</p>${body}</article></div></section>`;
pages.privacy = head('Privacy Policy — Sunny Kumar | thesunny.in', 'How thesunny.in handles your data: contact letters, cookies, Google Analytics (only with consent) and your rights.', 'privacy') + legal('Privacy Policy', 'Your data, kept simple', `
 <p>This website, <b>thesunny.in</b>, is run by Sunny Kumar (&ldquo;I&rdquo;, &ldquo;me&rdquo;). I collect as little personal data as possible. This page explains what is collected and why.</p>
 <h2>1. When you write me a letter</h2>
 <p>The contact form asks for your name, email, optional phone number, a topic and your message. This is sent by email to <a href="mailto:info@thesunny.in">info@thesunny.in</a> only so that I can reply to you. Your IP address and the time are added to the email to help stop spam.</p>
 <ul><li>I do not sell, rent or share these details for marketing.</li><li>Letters are kept in my mailbox for as long as needed to handle your request, then deleted on request.</li></ul>
 <h2>1b. Your account (project demos)</h2>
 <p>If you sign up to try the project demos, I store your name, email, a securely hashed password (I can never see it), your trial and plan dates, and payments you make. This is used only to run your account, send account emails (confirmation, password reset, trial and plan reminders) and keep payment records required by law. Online payments are processed by Razorpay; your card, UPI or bank details go straight to Razorpay and never reach my server &mdash; I only keep the Razorpay order and payment id and the amount.</p>
 <ul><li>Demos use sample data only. Do not enter real personal or business data into a demo; demo data is reset regularly.</li>
 <li>A login cookie (<code>ts_sess</code>) keeps you signed in for up to 30 days across thesunny.in and its demo addresses (for example bill.thesunny.in).</li>
 <li>You can ask me to delete your account at any time; payment records are kept as long as tax law requires.</li></ul>
 <h2>2. Cookies and browser storage</h2>
 <ul><li><b>Essential:</b> the desk-lamp switch and your cookie choice are saved in your browser (localStorage). They never leave your device.</li>
 <li><b>Analytics (optional):</b> only if you press &ldquo;Accept analytics&rdquo;, Google Analytics 4 (loaded through Google Tag Manager) sets cookies (<code>_ga</code>, <code>_ga_*</code>) to count visits, pages viewed and button clicks. IP addresses are not stored by GA4. You can change your choice any time with <b>Cookie settings</b> in the footer.</li></ul>
 <h2>3. Hosting and security</h2>
 <p>The site and mail run on my own server in Oracle Cloud (Mumbai region, India). All traffic is encrypted with HTTPS. Server logs (IP, page, time) are kept for a short period for security only.</p>
 <h2>4. Third parties</h2>
 <ul><li><b>Google Tag Manager &amp; Google Analytics</b> (Google LLC) &mdash; only with your consent. <a href="https://policies.google.com/privacy" rel="noopener" target="_blank">Google&rsquo;s privacy policy</a>.</li><li>No advertising networks, no social-media trackers.</li></ul>
 <h2>5. Your rights</h2>
 <p>Under India&rsquo;s Digital Personal Data Protection Act, 2023 (and GDPR where it applies) you may ask to see, correct or delete the data I hold about you, or withdraw consent. Email <a href="mailto:info@thesunny.in">info@thesunny.in</a> and I will reply within 30 days.</p>
 <h2>6. Changes</h2>
 <p>If this policy changes, the new version will be posted here with a new date.</p>`) + foot;
pages.terms = head('Terms of Use — Sunny Kumar | thesunny.in', 'Terms of use for thesunny.in: website content, contact form, quotations and limits of liability.', 'terms') + legal('Terms of Use', 'The fine print, in plain words', `
 <p>By using <b>thesunny.in</b> you agree to these terms. If you do not agree, please do not use the site.</p>
 <h2>1. About this site</h2>
 <p>This is the personal portfolio of Sunny Kumar, an I.T. professional. It describes services and past work. Project descriptions are kept general and client names are not disclosed.</p>
 <h2>1b. Accounts, free trial and plans</h2>
 <ul><li>One account per person. Keep your password private; you are responsible for activity on your account.</li>
 <li>New accounts get a free trial (currently 90 days) of all project demos, starting when you confirm your email.</li>
 <li>After the trial, access continues only with a paid plan. Plan prices, durations and included projects are shown on the <a href="/plans.html">Plans</a> page and may change; a change never affects a plan you already paid for.</li>
 <li>Payment is online through Razorpay (UPI, cards, net banking) when it is switched on, or by UPI/bank transfer confirmed by me. An online payment starts or extends your plan as soon as Razorpay confirms it; a renewal is added to the days you still have.</li>
 <li><b>Refunds:</b> you can ask for a full refund within 7 days of payment if you have not used the demos after paying.</li>
 <li>Demos run on sample data that is reset regularly. They are for trying the software, not for storing real business records.</li>
 <li>I may suspend an account that is misused (for example attacks, spam or sharing logins).</li></ul>
 <h2>2. No automatic contract</h2>
 <p>Information on this site is not an offer. Any work is agreed separately in writing (email or quotation) with scope, price and timeline.</p>
 <h2>3. Using the contact form</h2>
 <ul><li>Please send genuine enquiries only. Spam, abusive or illegal content is not allowed.</li><li>Automated or bulk submissions are blocked.</li></ul>
 <h2>4. Content and copyright</h2>
 <p>Text, design, photos and graphics on this site belong to Sunny Kumar unless stated otherwise. Do not copy them without permission. Product and brand names belong to their owners.</p>
 <h2>5. No warranty</h2>
 <p>The site is provided &ldquo;as is&rdquo;. I try to keep it accurate and available but cannot promise it is error-free or always online. General tips on this site are not professional advice for your specific systems.</p>
 <h2>6. Limitation of liability</h2>
 <p>To the extent the law allows, I am not liable for any loss arising from use of this website. Liability for paid work is governed by the agreement for that work.</p>
 <h2>7. Links</h2>
 <p>Links to other websites are for convenience; I am not responsible for their content.</p>
 <h2>8. Law</h2>
 <p>These terms are governed by the laws of India.</p>
 <h2>9. Contact</h2>
 <p>Questions? Email <a href="mailto:info@thesunny.in">info@thesunny.in</a>. See also the <a href="/privacy.html">Privacy Policy</a>.</p>`) + foot;

for (const [name, html] of Object.entries(pages)) fs.writeFileSync(path.join(OUT, name + '.html'), html);
fs.writeFileSync(path.join(OUT, 'img', 'favicon.svg'), `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><defs><linearGradient id="g" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#f3dd9a"/><stop offset=".5" stop-color="#c9a24a"/><stop offset="1" stop-color="#6f5419"/></linearGradient></defs><rect x="2" y="2" width="60" height="60" rx="12" fill="#1f3d2b"/><rect x="6" y="6" width="52" height="52" rx="9" fill="none" stroke="url(#g)" stroke-width="3" stroke-dasharray="4 3"/><text x="32" y="42" text-anchor="middle" font-family="Georgia,serif" font-weight="700" font-size="26" fill="url(#g)">SK</text></svg>`);
fs.writeFileSync(path.join(OUT, 'robots.txt'), 'User-agent: *\nAllow: /\nSitemap: https://thesunny.in/sitemap.xml\n');
const today = new Date().toISOString().slice(0, 10);
fs.writeFileSync(path.join(OUT, 'sitemap.xml'), `<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n${[...NAV, ['plans'], ...LEGAL].map(([p]) => `<url><loc>${url(p)}</loc><lastmod>${today}</lastmod><priority>${p === 'index' ? '1.0' : LEGAL.some(l => l[0] === p) ? '0.3' : '0.8'}</priority></url>`).join('\n')}\n</urlset>\n`);
fs.writeFileSync(path.join(OUT, 'site.webmanifest'), JSON.stringify({ name: 'Sunny Kumar — I.T. Professional', short_name: 'Sunny Kumar', start_url: '/', display: 'standalone', background_color: '#3a2211', theme_color: '#3a2211',
  icons: [{ src: '/img/icon-192.png', sizes: '192x192', type: 'image/png' }, { src: '/img/icon-512.png', sizes: '512x512', type: 'image/png' }, { src: '/img/icon-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' }] }, null, 1));
// favicon.ico = PNG-in-ICO (16, 32, 48)
{ const ims = [16, 32, 48].map(n => [n, fs.readFileSync(path.join(OUT, 'img', 'icon-' + n + '.png'))]);
  const hdr = Buffer.alloc(6 + 16 * ims.length); hdr.writeUInt16LE(0, 0); hdr.writeUInt16LE(1, 2); hdr.writeUInt16LE(ims.length, 4);
  let off = hdr.length; ims.forEach(([n, b], i) => { const o = 6 + 16 * i; hdr[o] = n; hdr[o + 1] = n; hdr.writeUInt16LE(1, o + 4); hdr.writeUInt16LE(32, o + 6); hdr.writeUInt32LE(b.length, o + 8); hdr.writeUInt32LE(off, o + 12); off += b.length; });
  fs.writeFileSync(path.join(OUT, 'favicon.ico'), Buffer.concat([hdr, ...ims.map(x => x[1])])); }
console.log('built:', Object.keys(pages).map(p => p + '.html').join(', '));
