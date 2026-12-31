// Builds the static site pages into ./site (node build.js). Shared header/footer live here.
const fs = require('fs'), path = require('path');
const md = require('./tools/md.js');
const OUT = path.join(__dirname, 'site');
const V = '22';
// GA4 Measurement ID (e.g. 'G-XXXXXXXXXX'). Empty = analytics off. Loads only after the visitor accepts cookies.
const GA_ID = 'G-162KZDJS7N';
// Google Tag Manager container (GA4 tags are configured inside GTM). Loads only after consent.
const GTM_ID = 'GTM-KFWW5RKV';
const LEGAL = [['privacy', 'Privacy Policy'], ['terms', 'Terms of Use'], ['data-deletion', 'Delete your data']];
const NAV = [['index', 'HOME'], ['about', 'ABOUT ME'], ['services', 'SERVICES'], ['projects', 'ALL PROJECTS'], ['desk', 'MY DASHBOARD'], ['experience', 'EXPERIENCE'], ['blog/', 'BLOG'], ['contact', 'CONTACT']];
const pageHref = p => p === 'index' ? '/' : p === 'blog/' ? '/blog/' : '/' + p + '.html';
const OWNER = 'I.T. Professional | Infrastructure &amp; Full-Stack Developer';
const CTA_TEXT = 'EXPLORE ALL SOFTWARE – START FREE 90-DAY TRIAL';

const url = p => 'https://thesunny.in/' + (p === 'index' ? '' : p.endsWith('/') ? p : p + '.html');
const SHELL = '{{PAGE}}'; // page key used when emitting api/tpl/shell.html (canonical/og:url become placeholders)
const head = (title, desc, page, extra = '') => `<!DOCTYPE html>
<html lang="en"${GA_ID ? ` data-ga="${GA_ID}"` : ''}${GTM_ID ? ` data-gtm="${GTM_ID}"` : ''}>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>${title}</title>
<meta name="description" content="${desc}">
${page === SHELL ? '{{CANONICAL}}' : page === '404' ? '<meta name="robots" content="noindex">' : `<link rel="canonical" href="${url(page)}">`}
<meta property="og:type" content="website">
<meta property="og:title" content="${title}">
<meta property="og:description" content="${desc}">
<meta property="og:url" content="${page === SHELL ? '{{URL}}' : url(page)}">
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
<script src="/js/theme.js?v=${V}"></script>
<link rel="stylesheet" href="/css/style.css?v=${V}">
${extra}</head>
<body>
<header class="site-header">
 <div class="wrap">
  <a class="brand" href="/" title="Home">
   <span class="brand-mark" aria-hidden="true">SK</span>
   <span class="brand-text"><b>Sunny Kumar</b><small>I.T. Professional</small></span>
  </a>
  <nav class="nav" id="nav" aria-label="Main">
   ${NAV.map(([p, t]) => `<a class="key" data-page="${p}" href="${pageHref(p)}">${t}</a>`).join('\n   ')}
   <a class="key" data-page="login" id="acct-key" href="/login.html">LOGIN / SIGN UP</a>
   <a class="btn btn-cta" href="/projects.html">${CTA_TEXT}</a>
  </nav>
  <button type="button" class="theme-toggle" aria-label="Switch dark or light theme" aria-pressed="false"><span class="theme-icon" aria-hidden="true"></span></button>
  <button class="drawer-btn key" aria-expanded="false" aria-controls="nav">Menu</button>
 </div>
</header>
<main>
`;

const foot = `</main>
<footer class="site-footer">
 <div class="wrap">
  <div class="footer-brand"><b>Sunny Kumar</b><p>${OWNER}</p></div>
  <div class="footer-links">${NAV.map(([p, t]) => `<a href="${pageHref(p)}">${t}</a>`).join('')}</div>
  <div class="footer-legal">${LEGAL.map(([p, t]) => `<a href="/${p}.html">${t}</a>`).join(' &middot; ')} &middot; <button type="button" data-cookie-settings>Cookie settings</button></div>
  <small>&copy; <span data-year></span> Sunny Kumar &middot; <a href="mailto:info@thesunny.in">info@thesunny.in</a> &middot; thesunny.in</small>
 </div>
</footer>
<div class="cookie" id="cookie" role="dialog" aria-label="Cookie choice" hidden>
 <p>&#127850; This site uses one small setting (your dark or light theme choice) in your browser. With your OK, it also uses <b>Google Analytics</b> cookies to count visits &mdash; no ads, no selling of data. <a href="/privacy.html">Privacy Policy</a></p>
 <div class="row"><button type="button" class="btn btn-ghost" data-consent="denied">Only essential</button><button type="button" class="btn btn-primary" data-consent="granted">Accept analytics</button></div>
</div>
<script src="/js/main.js?v=${V}" defer></script>
<script src="/js/account.js?v=${V}.1" defer></script>
</body>
</html>
`;

// ---------- shared page pieces (Task 2 design-system classes only) ----------
const sectionHead = (eyebrow, h2, p = '') => `<div class="section-head reveal"><span class="eyebrow">${eyebrow}</span><h2>${h2}</h2>${p ? `<p>${p}</p>` : ''}</div>`;
const pageHero = (eyebrow, h1, p = '', extra = '') => `<section class="hero page-hero"><div class="wrap"><span class="eyebrow">${eyebrow}</span><h1>${h1}</h1>${p ? `<p>${p}</p>` : ''}${extra}</div></section>`;
const checks = li => `<ul class="check">${li.map(x => `<li>${x}</li>`).join('')}</ul>`;

// ---------- content ----------
const services = [
  ['🖥️', 'Servers &amp; IT Infrastructure', 'Windows Server, Ubuntu/Linux, IIS and remote desktop farms that stay up.', ['In-house server hosting', 'Server setup, hardening &amp; patching', 'RDP / TSplus for remote branches', 'Active monitoring &amp; health checks', 'Fixing slow, hanging systems']],
  ['✉️', 'Business Email Hosting', 'Your own professional mail server &mdash; no per-user fees.', ['Private email hosting', 'Self-hosted Mailcow / webmail', 'Migration from old servers, zero mail loss', 'SPF, DKIM, DMARC &amp; spam filtering', 'Outlook, phone &amp; webmail setup']],
  ['☁️', 'Cloud &amp; Hosting', 'Oracle Cloud, Docker and DNS done properly.', ['Cloud &amp; IT infrastructure management', 'Cloud VMs &amp; Docker deployments', 'Free SSL (Let&rsquo;s Encrypt) &amp; auto-renew', 'Cloudflare / GoDaddy DNS', 'cPanel &amp; website migrations']],
  ['⚙️', 'Web, App &amp; AI Development', 'Business apps that match how your team really works.', ['AI agent development &amp; integration', 'AI tools &amp; business process automation', 'Web &amp; application portal development', 'React, Node.js, PHP &amp; MySQL', 'Firebase &amp; PostgreSQL back-ends', 'Android apps (Flutter / WebView)', 'Dashboards, reports &amp; admin panels']],
  ['📊', 'Tally, ERP &amp; CRM', 'Your accounting data, live in the browser.', ['ERP &amp; CRM management', 'Workflow automation &amp; optimization', 'Tally XML / ODBC data sync', 'Receivables, GST &amp; billing tools', 'Multi-company dashboards', 'ERP &harr; Tally invoice links']],
  ['🛡️', 'Backup, Security &amp; VPN', 'Sleep well &mdash; your data has a second home.', ['Firewall solutions &amp; development', 'Endpoint security solutions &amp; management', 'Automated, verified backups', 'Off-site copy over private VPN', 'Firewall, brute-force protection', 'Failure alerts by email']],
];
const demos = [
  ['gst-bill', 'bill.thesunny.in', '🧾', 'GST Bill', 'GST invoices, customers, items and reports in the browser.'],
  ['pc-remote', 'remote.thesunny.in', '🖥️', 'Office &amp; Branch PC Remote', 'Reach office and branch PCs from any browser &mdash; each office or branch in its own remote group, two-factor login.'],
  ['hrms', 'hrms.thesunny.in', '👥', 'HRMS &amp; Payroll', 'Employees, attendance, leave and payroll with statutory components &mdash; sample staff.'],
  ['endosmart-erp', 'erp.thesunny.in', '🏭', 'EndoSmart ERP', 'Orders, components, inventory, asset bank and staff &mdash; built for a medical-device maker.'],
  ['tview', 'tview.thesunny.in', '📈', 'TVIEW Receivables', 'Receivables, ageing and follow-ups from Tally data, multi-company &mdash; sample companies.'],
];
// demo card: "Live demo" opens the demo address; the trial button keeps data-demo-host
// (account.js turns it into "Open demo" / "Choose a plan" for logged-in members)
const demoCard = ([slug, host, ic, t, d]) => `<article class="card-3d demo reveal" data-demo="${slug}"><div class="card-top"><span class="card-icon" aria-hidden="true">${ic}</span><span class="badge badge-trial">FREE 90 DAYS</span></div>
  <h3><a href="/p/${slug}">${t}</a></h3><p>${d}</p><p class="demo-host">${host}</p>
  <div class="btn-row"><a class="btn btn-ghost" href="https://${host}/">Live demo</a><a class="btn btn-primary" data-demo-host="${host}" href="/signup.html">Start free trial &rarr;</a></div></article>`;
const keycaps = [
  ['Windows Server', 'IIS · RDP'], ['Linux', 'Ubuntu'], ['Docker', 'Compose'], ['Oracle Cloud', 'OCI'],
  ['Mailcow', 'Postfix · Dovecot'], ['Cloudflare', 'DNS · SSL'], ['Tailscale', 'VPN'], ['PowerShell', 'automation'],
  ['React', 'Vite'], ['Node.js', 'Express · NestJS'], ['PHP', 'MySQL'], ['PostgreSQL', 'Prisma'],
  ['Firebase', 'Functions'], ['Flutter', 'Android'], ['Tally', 'XML · ODBC'], ['cPanel', 'hosting'],
];
const gauges = [['Servers &amp; Infra', 92, 'Windows, Linux, uptime'], ['Cloud &amp; Mail', 90, 'OCI, Mailcow, DNS'], ['Web Apps', 86, 'React, Node, PHP'], ['Tally / ERP', 88, 'Sync &amp; dashboards']];
const steps = [['Listen', 'Understand the problem, the people, the budget'], ['Plan', 'Simple design, clear cost, no surprises'], ['Build', 'Ship in small steps, test on real data'], ['Support', 'Backups, monitoring, quick fixes when needed']];

const card = ([ic, t, d, li]) => `<article class="card-3d reveal"><span class="card-icon" aria-hidden="true">${ic}</span>
  <h3>${t}</h3><p>${d}</p>${checks(li)}</article>`;
const stat = ([t, v, s]) => `<div class="stat tile reveal"><div class="dial" style="--v:${v}" role="img" aria-label="${t}: ${v}%"><span class="needle"></span><span class="hub"></span><span class="val">${v}%</span></div><h3>${t}</h3><small>${s}</small></div>`;
const skills = `<ul class="tag-row skills reveal">${keycaps.map(([t, s]) => `<li class="chip">${t}<small>${s}</small></li>`).join('')}</ul>`;
const cta = `<section class="section"><div class="wrap"><div class="envelope reveal">
  <span class="post-stamp" aria-hidden="true"><i>SUNNY<br>KUMAR<br>₹5</i></span><span class="seal" aria-hidden="true">SK</span>
  <div><span class="eyebrow">Let&rsquo;s talk</span><h2>Have a server, mail or app problem?</h2>
  <p>Tell me what is slowing your business down. I usually reply within one working day.</p></div>
  <div class="btn-row"><a class="btn btn-primary" href="/contact.html">Write me a letter &rarr;</a><a class="btn btn-ghost" href="/projects.html">Explore my software</a></div>
</div></div></section>`;

const ld = `<script type="application/ld+json">${JSON.stringify({ '@context': 'https://schema.org', '@graph': [
  { '@type': 'Person', '@id': 'https://thesunny.in/#sunny', name: 'Sunny Kumar', jobTitle: 'I.T. Professional | Infrastructure & Full-Stack Developer', url: 'https://thesunny.in/', image: 'https://thesunny.in/img/sunny-square.jpg', email: 'mailto:info@thesunny.in', address: { '@type': 'PostalAddress', addressCountry: 'IN' },
    knowsAbout: ['IT infrastructure', 'Windows Server', 'Linux', 'Email hosting', 'Oracle Cloud', 'Docker', 'Tally integration', 'Web development', 'React', 'Node.js', 'PHP'] },
  { '@type': 'WebSite', '@id': 'https://thesunny.in/#site', url: 'https://thesunny.in/', name: 'Sunny Kumar — I.T. Professional', publisher: { '@id': 'https://thesunny.in/#sunny' } }] })}</script>
`;
const pages = {};
pages.index = head('Sunny Kumar — I.T. Professional | Servers, Cloud, Mail & Web Apps', 'Sunny Kumar is an I.T. professional in India: servers, cloud hosting, business email, Tally integration and custom web apps.', 'index', ld) + `
<section class="hero"><div class="wrap hero-grid">
 <div class="hero-panel">
  <span class="eyebrow">Hello, namaste</span>
  <h1>I&rsquo;m <em>Sunny Kumar</em></h1>
  <p class="role">${OWNER}</p>
  <p>I keep businesses running &mdash; servers that don&rsquo;t hang, email that always arrives, backups that are really there, and web apps built around how your team actually works.</p>
  <div class="btn-row"><a class="btn btn-cta" href="/projects.html">${CTA_TEXT}</a><a class="btn btn-ghost" href="/contact.html">Contact me</a></div>
  <p class="avail">Available for new projects &amp; IT support</p>
 </div>
 <figure class="hero-photo frame"><span class="id-badge" aria-hidden="true"><b>SUNNY KUMAR</b>IT / SYSTEMS<i class="bar"></i></span><picture><source srcset="/img/sunny-kumar-sm.webp 360w, /img/sunny-kumar.webp 800w" sizes="(max-width:900px) 88vw, 460px" type="image/webp"><img src="/img/sunny-kumar.jpg" srcset="/img/sunny-kumar-sm.jpg 360w, /img/sunny-kumar.jpg 800w" sizes="(max-width:900px) 88vw, 460px" width="800" height="904" alt="Sunny Kumar, I.T. Professional, smiling in a navy blazer" fetchpriority="high"></picture>
  <figcaption><b>Sunny Kumar</b><span>IT / Systems</span></figcaption></figure>
</div></section>

<section class="section section-tight"><div class="wrap">
 ${sectionHead('Strengths', 'Skills at a glance', 'What I work on every day &mdash; my own reading of where I am strongest.')}
 <div class="grid-4">${gauges.map(stat).join('')}</div>
 ${skills}
</div></section>

<section class="section"><div class="wrap">
 ${sectionHead('What I Do', 'Services', 'From a single mailbox to a full company IT setup &mdash; pick what you need.')}
 <div class="cork"><div class="grid-3">${services.map(card).join('')}</div></div>
 <p class="btn-row center"><a class="btn btn-ghost" href="/services.html">All six services &rarr;</a></p>
</div></section>

<section class="section"><div class="wrap">
 ${sectionHead('Software', 'Try my software &mdash; free for 90 days', 'Sign up once and open every demo on its own address. Demo data only &mdash; no real company data.')}
 <div class="grid-3">${demos.map(demoCard).join('')}</div>
 <p class="btn-row center"><a class="btn btn-ghost" href="/projects.html">All projects &amp; case studies &rarr;</a></p>
</div></section>

<section class="section"><div class="wrap">
 ${sectionHead('How I Work', 'Four simple steps', 'Status: ready &mdash; I reply within 1 working day.')}
 <div class="crt reveal"><div class="screen"><p>sunny@desk:~$ ./start-project --client you</p>
  <ol class="steps" role="list">${steps.map(([t, d], i) => `<li>[${i + 1}/4] ${t.toUpperCase()} &mdash; ${d}</li>`).join('')}</ol>
  <p>Status: READY &mdash; reply within 1 working day<span class="cursor" aria-hidden="true"></span></p></div>
  <div class="knobs" aria-hidden="true"><span class="power"></span><span class="knob"></span><span class="knob"></span></div></div>
</div></section>
${cta}` + foot;

pages.about = head('About Sunny Kumar — I.T. Professional', 'About Sunny Kumar: an I.T. professional who manages servers, mail, cloud and builds business web apps.', 'about') + `
${pageHero('About Me', 'The person behind the servers', 'Practical, hands-on and calm under pressure &mdash; the person you call when something important stops working.')}
<section class="section section-tight"><div class="wrap split about-split">
 <aside class="glass panel">
  <figure class="hero-photo flat"><picture><source srcset="/img/sunny-kumar.webp" type="image/webp"><img src="/img/sunny-kumar.jpg" width="800" height="904" alt="Portrait of Sunny Kumar" loading="lazy"></picture></figure>
  <ul class="facts">
   <li><b>Name</b> Sunny Kumar</li>
   <li><b>Role</b> I.T. Professional</li>
   <li><b>Focus</b> Infrastructure, cloud &amp; web apps</li>
   <li><b>Based in</b> India &middot; works remotely too</li>
   <li><b>Languages</b> Hindi, English</li>
   <li><b>Email</b> <a href="mailto:info@thesunny.in">info@thesunny.in</a></li>
  </ul>
 </aside>
 <div class="prose">
  <h2>Hi, I&rsquo;m Sunny.</h2>
  <p>I look after the technology that a growing company depends on &mdash; office servers, remote access for branches, the mail server, accounting data and the custom software in between.</p>
  <p>Over time I moved from &ldquo;fixing things&rdquo; to <strong>building things</strong>: ERP and HR systems, a Tally sync platform used daily by management, automated backups, and a full move of company email to the cloud.</p>
  <p>I like simple solutions that the team can actually use, honest timelines, and leaving every system better documented than I found it.</p>
  <p>&mdash; Sunny</p>
  <h2>Where I work</h2>
  <ol class="timeline">
   <li><small>Present</small><h3>I.T. Infrastructure &amp; Systems Lead</h3><p>Medical-device manufacturer &middot; India (head office + branches)</p></li>
   <li><small>Present</small><h3>Independent Developer &amp; IT Consultant</h3><p>thesunny.in &middot; remote</p></li>
  </ol>
  <p><a href="/experience.html">See my full experience &rarr;</a></p>
 </div>
</div></section>
<section class="section"><div class="wrap">
 ${sectionHead('My Toolbox', 'Tools I use every week')}
 ${skills}
</div></section>
<section class="section"><div class="wrap">
 ${sectionHead('What I Believe', 'How I like to work')}
 <div class="grid-3">
  ${card(['🔧', 'Keep it simple', 'The best system is the one your team understands.', ['Plain-language explanations', 'No unnecessary tools or fees']])}
  ${card(['💾', 'Backups first', 'Before any change, there is a copy to go back to.', ['Tested restores', 'Changes made off-hours']])}
  ${card(['📒', 'Write it down', 'Every server, password vault and process documented.', ['Handover-ready notes', 'No single point of failure']])}
 </div>
</div></section>
${cta}` + foot;

pages.services = head('Services — Sunny Kumar | IT Infrastructure, Email, Cloud & Web Apps', 'Services by Sunny Kumar: server management, business email hosting, cloud & DNS, web/app development, Tally integration, backups and VPN.', 'services') + `
${pageHero('Services', 'Everything your business IT needs', 'From a single mailbox to a full company IT setup &mdash; pick what you need.')}
<section class="section section-tight"><div class="wrap">
 <div class="cork"><div class="grid-3">${services.map(card).join('')}</div></div>
</div></section>
<section class="section"><div class="wrap">
 ${sectionHead('Ways To Work Together', 'Pick how we work')}
 <div class="grid-3">
  <article class="card-3d reveal"><span class="eyebrow">Option 1</span><h3 class="option-t">One-time Setup</h3><p>A defined job &mdash; new mail server, migration, SSL, backup system &mdash; with a fixed quote up front.</p></article>
  <article class="card-3d reveal"><span class="eyebrow">Option 2</span><h3 class="option-t">Monthly Support</h3><p>Ongoing care for servers, mail and backups: monitoring, updates, and quick help when something breaks.</p></article>
  <article class="card-3d reveal"><span class="eyebrow">Option 3</span><h3 class="option-t">Custom Build</h3><p>A web app, dashboard or Android app built in small, visible steps with your team&rsquo;s feedback.</p></article>
 </div>
</div></section>
${cta}` + foot;

pages.experience = head('Experience — Sunny Kumar | Resume', 'Experience and skills of Sunny Kumar, I.T. professional: infrastructure, cloud, email, Tally/ERP and web development.', 'experience') + `
${pageHero('Experience', 'Experience &amp; skills', 'What I do, where, and the skills I bring to every job.')}
<section class="section section-tight"><div class="wrap">
 <div class="glass panel"><ol class="timeline">
  <li><small>Present</small><h3>I.T. Infrastructure &amp; Systems Lead</h3><p class="where">Medical-device manufacturer &middot; India (head office + branches)</p>
   ${checks(['Run Windows servers, remote desktop access and accounting systems for many branches', 'Moved company email to a self-hosted cloud mail platform', 'Built and maintain in-house ERP, HRMS and Tally dashboards', 'Designed the automated backup &amp; off-site copy system'])}</li>
  <li><small>Present</small><h3>Independent Developer &amp; IT Consultant</h3><p class="where">thesunny.in &middot; remote</p>
   ${checks(['Business email hosting and domain / DNS setup for clients', 'Web apps, admin panels and Android apps', 'Website hosting, SSL and migrations'])}</li>
  <li><small>Always</small><h3>Learning &amp; Building</h3><p class="where">Cloud, automation, security</p>
   ${checks(['Oracle Cloud, Docker and Linux administration', 'PowerShell automation for Windows environments', 'Modern web stacks: React, Node.js, PostgreSQL'])}</li>
 </ol></div>
</div></section>
<section class="section"><div class="wrap">
 ${sectionHead('Strengths', 'Skills at a glance')}
 <div class="grid-4">${gauges.map(stat).join('')}</div>
</div></section>
<section class="section"><div class="wrap">
 ${sectionHead('Toolbox', 'Tools I use every week')}
 ${skills}
</div></section>
${cta}` + foot;

const capRow = '<div class="captcha"><label for="f-cap"><span>Quick check &mdash; what is <span class="q" id="cap-q">&hellip;</span> ?</span><input id="f-cap" name="captcha" inputmode="numeric" required maxlength="3" autocomplete="off"></label><button type="button" class="btn btn-ghost" id="cap-redo">New sum</button><input type="hidden" name="ctoken" value=""></div>';
const fld = (id, label, attrs) => `<label for="${id}">${label}<input id="${id}" ${attrs}></label>`;

pages.contact = head('Contact — Sunny Kumar | info@thesunny.in', 'Contact Sunny Kumar for IT support, business email, cloud hosting or a custom web app. Email info@thesunny.in.', 'contact') + `
${pageHero('Contact', 'Write me a letter', 'Fill in the blanks, press <b>Seal &amp; send</b> &mdash; your letter goes straight to <b>info@thesunny.in</b>.')}
<section class="section section-tight"><div class="wrap split">
 <form class="glass panel form" id="letter-form" action="/send.php" method="post" novalidate>
  <div class="sr-only" aria-hidden="true"><label>Website<input name="website" tabindex="-1" autocomplete="off"></label></div><input type="hidden" name="ts" value="">
  <h2>Dear Sunny,</h2>
  <div class="grid-2">${fld('f-name', 'My name is', 'name="name" required minlength="2" maxlength="80" autocomplete="name"')}${fld('f-email', 'You can reply to', 'name="email" type="email" required maxlength="120" autocomplete="email"')}</div>
  <div class="grid-2">${fld('f-phone', 'Phone (optional)', 'name="phone" type="tel" maxlength="25" autocomplete="tel"')}
   <label for="f-topic">I need help with<select id="f-topic" name="topic">
    <option>Business email</option><option>Servers / IT support</option><option>Cloud hosting / DNS</option><option>Web or app development</option><option>Tally / ERP integration</option><option>Backups &amp; security</option><option>Plan / subscription</option><option>Something else</option></select></label></div>
  <label for="f-msg">Here&rsquo;s what&rsquo;s going on<textarea id="f-msg" name="message" required minlength="10" maxlength="5000"></textarea></label>
  ${capRow}
  <div class="btn-row"><button class="btn btn-primary" type="submit">Seal &amp; send &rarr;</button><span class="form-note">&mdash; Sunny</span></div>
  <p class="form-note">Your details are used only to reply to you &mdash; see the <a href="/privacy.html">Privacy Policy</a>.</p>
  <p id="letter-status" class="letter-status" role="status" aria-live="polite" hidden></p>
 </form>
 <div class="stack">
  <div class="card-3d reveal"><span class="card-icon" aria-hidden="true">✉️</span><h3>Email</h3><a href="mailto:info@thesunny.in">info@thesunny.in</a></div>
  <div class="card-3d reveal"><span class="card-icon" aria-hidden="true">🌐</span><h3>Website</h3><a href="https://thesunny.in">thesunny.in</a></div>
  <div class="card-3d reveal"><span class="card-icon" aria-hidden="true">⏱️</span><h3>Reply time</h3><p>Within 1 working day</p></div>
 </div>
</div></section>` + foot;

pages['404'] = head('Page not found — Sunny Kumar', 'This page could not be found. Use the menu to go back to the home page, my projects, the blog or the contact page.', '404') + `
${pageHero('Error 404', 'This page is missing', 'The page you were looking for isn&rsquo;t here.', '<div class="btn-row"><a class="btn btn-primary" href="/">Back to home &rarr;</a><a class="btn btn-ghost" href="/projects.html">Explore my software</a></div>')}` + foot;

// account pages: glass panel + form; ids and field names unchanged (account.js / admin.js use them)
const acct = (eyebrow, h1, body, narrow = true) => `${pageHero(eyebrow, h1)}
<section class="section section-tight"><div class="wrap">${narrow ? `<div class="narrow">${body}</div>` : body}</div></section>`;
const status = '<p id="acct-status" class="letter-status" role="status" aria-live="polite" hidden></p>';
const form = (id, inner, btn) => `<form class="glass panel form" id="${id}" novalidate>${inner}<button class="btn btn-primary" type="submit">${btn}</button>${status}</form>`;
pages.signup = head('Sign up — thesunny.in | 90-day free trial', 'Create a free thesunny.in account and try every project demo for 90 days.', 'signup', '<meta name="robots" content="noindex">\n') + acct('Sign up', 'Start your 90-day free trial', form('signup-form',
  fld('f-name', 'Your name', 'name="name" required minlength="2" maxlength="80" autocomplete="name"') + fld('f-email', 'Email', 'name="email" type="email" required maxlength="120" autocomplete="email"') +
  fld('f-mobile', 'Mobile number', 'name="mobile" type="tel" required autocomplete="tel" maxlength="20"') +
  fld('f-pass', 'Password (8+ characters)', 'name="password" type="password" required minlength="8" maxlength="200" autocomplete="new-password"') +
  fld('f-pass2', 'Confirm password', 'name="password2" type="password" required minlength="8" maxlength="200" autocomplete="new-password"') + capRow +
  '<p class="form-note">By signing up you accept the <a href="/terms.html">Terms</a> and <a href="/privacy.html">Privacy Policy</a>. Already have an account? <a href="/login.html">Log in</a></p>', 'Create account &rarr;')) + foot;
pages.login = head('Log in — thesunny.in', 'Log in to your thesunny.in desk.', 'login', '<meta name="robots" content="noindex">\n') + acct('Log in', 'Welcome back to your desk', form('login-form',
  fld('f-email', 'Email', 'name="email" type="email" required maxlength="120" autocomplete="email"') + fld('f-pass', 'Password', 'name="password" type="password" required autocomplete="current-password"') +
  '<p class="form-note"><a href="/forgot.html">Forgot password?</a> &middot; New here? <a href="/signup.html">Start a free trial</a></p>', 'Log in &rarr;')) + foot;
pages.verify = head('Confirm email — thesunny.in', 'Confirm your thesunny.in email.', 'verify', '<meta name="robots" content="noindex">\n') + acct('Confirm email', 'Confirm your email', form('otp-form',
  fld('f-email', 'Email', 'name="email" type="email" required maxlength="120" autocomplete="email"') +
  fld('f-code', '6-digit code', 'name="code" class="otp-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="one-time-code"') +
  '<p class="form-note otp-note">Check your inbox for the code (valid 10 minutes). <button type="button" class="btn btn-ghost otp-resend" id="otp-resend" disabled>Resend code</button></p>', 'Confirm &rarr;') +
  `<div class="glass panel form" id="verify-link" hidden><p id="link-status" class="letter-status" role="status" aria-live="polite" hidden></p><a class="btn btn-primary" href="/login.html">Log in &rarr;</a></div>`) + foot;
pages.forgot = head('Forgot password — thesunny.in', 'Reset your thesunny.in password.', 'forgot', '<meta name="robots" content="noindex">\n') + acct('Password', 'Forgot your password?', form('forgot-form', fld('f-email', 'Your account email', 'name="email" type="email" required maxlength="120" autocomplete="email"'), 'Send reset link &rarr;')) + foot;
pages.reset = head('New password — thesunny.in', 'Set a new thesunny.in password.', 'reset', '<meta name="robots" content="noindex">\n') + acct('Password', 'Choose a new password', form('reset-form', fld('f-pass', 'New password (8+ characters)', 'name="password" type="password" required minlength="8" maxlength="200" autocomplete="new-password"'), 'Save password &rarr;')) + foot;
pages.desk = head('My desk — thesunny.in', 'Your thesunny.in trial, plan and project demos.', 'desk', '<meta name="robots" content="noindex">\n') + acct('My Dashboard', 'Hello<span id="desk-name"></span>', `
 ${status}
 <nav class="desk-nav" aria-label="Dashboard sections"><a href="#software">Software</a><a href="#recent">Recent</a><a href="#notifications">Notifications</a><a href="#tickets">Support</a><a href="#profile">Profile</a><a href="#sessions">Sessions</a><a href="#help">Help</a></nav>
 <section id="welcome" class="desk-sec"><div class="glass panel"><span class="eyebrow">Your access</span>
  <div class="stat desk-stat"><b id="desk-days">&hellip;</b><h3 id="desk-state">Loading&hellip;</h3></div>
  <div class="meter" aria-hidden="true"><i id="desk-needle"></i></div>
  <p id="desk-ends" class="form-note"></p>
  <div class="btn-row"><a class="btn btn-ghost" href="/plans.html" id="desk-plans">Plans</a><button class="btn btn-ghost" type="button" id="desk-logout">Log out</button></div></div></section>
 <section id="software" class="desk-sec"><h2 class="desk-h">Your software</h2><div id="desk-projects" class="desk-cards"></div></section>
 <section id="recent" class="desk-sec"><h2 class="desk-h">Recently opened</h2><div class="glass panel" id="desk-recent"></div></section>
 <section id="notifications" class="desk-sec"><h2 class="desk-h"><button class="btn btn-ghost desk-bell" type="button" id="desk-bell" aria-label="Notifications">&#128276; <span class="desk-badge" id="desk-badge" hidden>0</span></button> Notifications</h2>
  <div class="glass panel"><div id="desk-notes"></div><div class="btn-row"><button class="btn btn-ghost" type="button" id="desk-notes-read">Mark all read</button></div></div></section>
 <section id="tickets" class="desk-sec"><h2 class="desk-h">Support tickets</h2>
  <div class="glass panel"><div id="desk-ticket-list"></div><div id="desk-thread" hidden></div>
   <div class="btn-row"><button class="btn btn-ghost" type="button" id="desk-ticket-open">New ticket</button></div>
   <form class="form" id="ticket-form" novalidate hidden>
    ${fld('t-subject', 'Subject', 'name="subject" required maxlength="120"')}
    <label for="t-project">Project<select id="t-project" name="project"></select></label>
    <label for="t-body">Message<textarea id="t-body" name="body" rows="4" required maxlength="4000"></textarea></label>
    <button class="btn btn-primary" type="submit">Send ticket &rarr;</button></form></div></section>
 <section id="profile" class="desk-sec"><h2 class="desk-h">Profile</h2><div class="split">
  <form class="glass panel form" id="profile-form" novalidate>
   ${fld('p-name', 'Name', 'name="name" required minlength="2" maxlength="80" autocomplete="name"')}
   ${fld('p-mobile', 'Mobile number', 'name="mobile" type="tel" required maxlength="20" autocomplete="tel"')}
   ${fld('p-email', 'Email (cannot be changed)', 'name="email" type="email" readonly')}
   <button class="btn btn-primary" type="submit">Save profile</button></form>
  <form class="glass panel form" id="password-form" novalidate>
   ${fld('pw-cur', 'Current password', 'name="current" type="password" required autocomplete="current-password"')}
   ${fld('pw-new', 'New password (8+ characters)', 'name="password" type="password" required minlength="8" maxlength="200" autocomplete="new-password"')}
   ${fld('pw-new2', 'Confirm new password', 'name="password2" type="password" required minlength="8" maxlength="200" autocomplete="new-password"')}
   <button class="btn btn-primary" type="submit">Change password</button></form></div></section>
 <section id="sessions" class="desk-sec"><h2 class="desk-h">Devices &amp; sign-ins</h2><div class="glass panel">
  <div id="desk-sessions"></div><div class="btn-row"><button class="btn btn-ghost" type="button" id="desk-end-others">Log out other devices</button></div>
  <h3>Last 20 logins</h3><div id="desk-logins"></div></div></section>
 <section id="help" class="desk-sec"><h2 class="desk-h">Help</h2><div class="glass panel" id="desk-help">
  <p>Email <a href="mailto:info@thesunny.in">info@thesunny.in</a><span id="desk-wa"></span></p>
  <p><a href="/projects.html">See all projects &rarr;</a></p></div></section>`, false) + foot.replace('<script src="/js/account.js?v=' + V + '.1" defer></script>', '<script src="/js/account.js?v=' + V + '.1" defer></script>\n<script src="/js/desk.js?v=' + V + '" defer></script>');
pages.plans = head('Plans & Pricing — thesunny.in | After Your Free Trial', 'Choose a plan to keep using Sunny Kumar\'s business software demos after the free 90-day trial ends. Simple plans, no surprises.', 'plans') + acct('Plans', 'Keep your desk open after the trial', `
 <p id="plans-note" class="plans-note">Every new account gets <b>90 days free</b>. After that, pick a plan. In this first version payment is by UPI or bank transfer &mdash; write to me and I switch your plan on the same day.</p>
 <div class="grid-3" id="plans-list"></div>
 <p id="acct-status" class="letter-status" role="status" aria-live="polite" hidden></p>`, false) + foot;
pages.admin = head('Admin — thesunny.in', 'Owner admin.', 'admin', '<meta name="robots" content="noindex, nofollow">\n') + acct('Admin', 'Owner desk', `
 <form class="glass panel form narrow" id="admin-login" novalidate>
  ${fld('a-user', 'User', 'name="user" required autocomplete="username"')}
  ${fld('a-pass', 'Password', 'name="password" type="password" required autocomplete="current-password"')}
  ${fld('a-code', '6-digit code (Google Authenticator)', 'name="code" inputmode="numeric" maxlength="6" required autocomplete="one-time-code"')}
  <button class="btn btn-primary" type="submit">Open &rarr;</button>${status}
 </form>
 <div id="admin-app" hidden>
  <div class="admin-tabs"><button class="btn btn-ghost active" data-tab="users">Users</button><button class="btn btn-ghost" data-tab="plans">Plans</button><button class="btn btn-ghost" data-tab="payments">Payments</button><button class="btn btn-ghost" data-tab="projects">Projects</button><button class="btn btn-ghost" data-tab="tickets">Tickets</button><button class="btn btn-ghost" data-tab="notify">Notify</button><button class="btn btn-ghost" data-tab="reports">Reports</button><button class="btn btn-ghost" data-tab="marketing">Marketing</button><button class="btn btn-ghost" data-tab="logins">Logins</button><button class="btn btn-ghost" data-tab="tenants">Tenants</button><button class="btn btn-ghost" data-tab="audit">Audit</button><button class="btn btn-ghost" data-tab="settings">Settings</button><button class="btn btn-ghost" id="admin-logout">Log out</button></div>
  <p id="admin-who" class="admin-who" hidden></p>
  <p id="admin-msg" class="letter-status" role="status" aria-live="polite" hidden></p>
  <div class="glass panel admin-panel" id="admin-panel"></div>
 </div>`, false) + foot.replace('<script src="/js/account.js', '<script src="/js/admin.js?v=' + V + '.2" defer></script>\n<script src="/js/account.js');
pages['marketing-agent/act'] = head('Approval — thesunny.in', 'Marketing agent approval.', 'marketing-agent/act', '<meta name="robots" content="noindex, nofollow">\n') + acct('Marketing agent', 'Your decision', `
 <div class="glass panel form narrow" id="mkt-act">
  <p id="mkt-msg" role="status" aria-live="polite">Loading&hellip;</p>
  <p id="mkt-sum" hidden></p>
  <div id="mkt-form" hidden>
   <label for="mkt-note" id="mkt-note-l">Note<textarea id="mkt-note" rows="4" maxlength="2000"></textarea></label>
   <button class="btn btn-primary" type="button" id="mkt-go">Confirm</button>
  </div>
 </div>`) + foot.replace('<script src="/js/account.js', '<script src="/js/mkt-act.js?v=' + V + '.1" defer></script>\n<script src="/js/account.js');
// the ?t= token is a bearer secret: no analytics on this page and no referrer to anyone
pages['marketing-agent/act'] = pages['marketing-agent/act'].replace(/ data-ga="[^"]*"| data-gtm="[^"]*"/g, '').replace('<meta charset="utf-8">', '<meta charset="utf-8">\n<meta name="referrer" content="no-referrer">');
pages['marketing-agent/index'] = head('Marketing agent — thesunny.in', 'Owner marketing dashboard.', 'marketing-agent/index', '<meta name="robots" content="noindex, nofollow">\n') + acct('Marketing agent', 'AI Marketing Agent dashboard', `
 <div id="mkt-app" hidden>
  <div class="admin-tabs" id="mkt-tabs"></div>
  <p id="mkt-flash" class="letter-status" role="status" aria-live="polite" hidden></p>
  <div class="glass panel admin-panel" id="mkt-panel"></div>
 </div>
 <p id="mkt-login" class="glass panel" hidden>Please <a href="/admin.html">log in to the owner admin</a> first, then open this page again.</p>
 <noscript><p>This dashboard needs JavaScript.</p></noscript>`, false) + foot.replace('<script src="/js/account.js', '<script src="/js/mkt.js?v=' + V + '.11" defer></script>\n<script src="/js/account.js');
// media URLs are capability URLs: no analytics and no referrer
pages['marketing-agent/index'] = pages['marketing-agent/index'].replace(/ data-ga="[^"]*"| data-gtm="[^"]*"/g, '').replace('<meta charset="utf-8">', '<meta charset="utf-8">\n<meta name="referrer" content="no-referrer">');
pages['marketing-agent/dashboard/index'] = head('AI Marketing Agent — thesunny.in', 'Your AI marketing dashboard.', 'marketing-agent/dashboard/index', '<meta name="robots" content="noindex, nofollow">\n') + acct('Marketing agent', 'AI Marketing Agent', `
 <div id="mkt-app" data-mode="member" hidden>
  <div class="admin-tabs" id="mkt-tabs"></div>
  <p id="mkt-flash" class="letter-status" role="status" aria-live="polite" hidden></p>
  <div class="glass panel admin-panel" id="mkt-panel"></div>
 </div>
 <p id="mkt-login" class="glass panel" hidden>Please <a href="/login.html">log in</a> first, then open this page again.</p>
 <noscript><p>This dashboard needs JavaScript.</p></noscript>`, false) + foot.replace('<script src="/js/account.js', '<script src="/js/mkt.js?v=' + V + '.11" defer></script>\n<script src="/js/account.js');
pages['marketing-agent/dashboard/index'] = pages['marketing-agent/dashboard/index'].replace(/ data-ga="[^"]*"| data-gtm="[^"]*"/g, '').replace('<meta charset="utf-8">', '<meta charset="utf-8">\n<meta name="referrer" content="no-referrer">');
// updated: the page's own "Last updated" text (date, with an optional note of what changed)
const legal = (h1, intro, updated, body) => `${pageHero(h1, intro)}
<section class="section section-tight"><div class="wrap"><article class="glass panel prose legal"><p><small>Last updated: ${updated}</small></p>${body}</article></div></section>`;
pages.privacy = head('Privacy Policy — Sunny Kumar | thesunny.in', 'How thesunny.in handles your data: contact letters, cookies, Google Analytics (only with consent) and your rights.', 'privacy') + legal('Privacy Policy', 'Your data, kept simple', '30 December 2026 (AI Marketing Agent and social accounts added)', `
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
 <ul><li><b>Essential:</b> your dark/light theme choice and your cookie choice are saved in your browser (localStorage). They never leave your device.</li>
 <li><b>Analytics (optional):</b> only if you press &ldquo;Accept analytics&rdquo;, Google Analytics 4 (loaded through Google Tag Manager) sets cookies (<code>_ga</code>, <code>_ga_*</code>) to count visits, pages viewed and button clicks. IP addresses are not stored by GA4. You can change your choice any time with <b>Cookie settings</b> in the footer.</li></ul>
 <h2>3. Hosting and security</h2>
 <p>The site and mail run on my own server in Oracle Cloud (Mumbai region, India). All traffic is encrypted with HTTPS. Server logs (IP, page, time) are kept for a short period for security only.</p>
 <h2>4. Third parties</h2>
 <ul><li><b>Google Tag Manager &amp; Google Analytics</b> (Google LLC) &mdash; only with your consent. <a href="https://policies.google.com/privacy" rel="noopener" target="_blank">Google&rsquo;s privacy policy</a>.</li><li>No advertising networks, no social-media trackers.</li></ul>
 <h2>5. Your rights</h2>
 <p>Under India&rsquo;s Digital Personal Data Protection Act, 2023 (and GDPR where it applies) you may ask to see, correct or delete the data I hold about you, or withdraw consent. Email <a href="mailto:info@thesunny.in">info@thesunny.in</a> and I will reply within 30 days.</p>
 <h2>5b. AI Marketing Agent and your social accounts</h2>
 <p>If you connect a Facebook Page, an Instagram account or a YouTube channel to the AI Marketing Agent, this is what happens to your data.</p>
 <ul><li><b>What it reads and stores:</b> the account name and picture of your Page, Instagram account or YouTube channel; the access tokens that let me post for you (stored encrypted); the captions and counts of your past posts, used to learn your style; and the likes, comments, views and reach of the items posted through the agent.</li>
 <li><b>Why:</b> only to post the pieces you approve and to show you the results.</li>
 <li><b>Nothing is sold or shared.</b> The AI providers that help write your posts receive only the text needed to write them.</li>
 <li><b>How to remove access:</b> press <b>Disconnect</b> on the dashboard; or in Facebook go to Settings &rsaquo; Business Integrations and remove thesunny.in; or in your Google Account go to Security &rsaquo; Third-party access and remove thesunny.in. Disconnecting stops all posting at once.</li>
 <li><b>Deleting your data:</b> see <a href="/data-deletion.html">how to delete your data</a>.</li></ul>
 <p>thesunny.in's use and transfer of information received from Google APIs to any other app will adhere to the <a href="https://developers.google.com/terms/api-services-user-data-policy">Google API Services User Data Policy</a>, including the Limited Use requirements.</p>
 <h2>6. Changes</h2>
 <p>If this policy changes, the new version will be posted here with a new date.</p>`) + foot;
pages['data-deletion'] = head('Delete your data — Sunny Kumar | thesunny.in', 'How to erase the marketing data thesunny.in holds for you, including what happens when you remove thesunny.in from Facebook.', 'data-deletion') + legal('Delete your data', 'How to have your marketing data erased', '30 December 2026', `
 <h2>Erase your marketing data</h2>
 <ul><li><b>Disconnect your accounts.</b> On the AI Marketing Agent dashboard press <b>Disconnect</b> next to Facebook/Instagram or YouTube. The saved access tokens are erased and nothing more is posted.</li>
 <li><b>Delete your files.</b> In <b>My Data</b> on the dashboard, delete any file or note you uploaded.</li>
 <li><b>Delete everything.</b> To remove your whole marketing workspace, write to <a href="mailto:info@thesunny.in">info@thesunny.in</a> from your account email. I will reply within 30 days.</li></ul>
 <h2>If you remove thesunny.in from Facebook</h2>
 <p>When you remove thesunny.in in Facebook (Settings &rsaquo; Business Integrations), Facebook tells me and I erase the Facebook and Instagram connection, its tokens and the posts I read from those accounts. You get a confirmation code, which you can check below. Your other data stays until you delete it as above. See also the <a href="/privacy.html">Privacy Policy</a>.</p>
 <h2>Check a deletion request</h2>
 <div class="glass panel" id="del-status" role="status" aria-live="polite"><p>Open this page from the link Facebook gave you to see your request here.</p></div>`) + foot.replace('<script src="/js/account.js', '<script src="/js/deletion.js?v=' + V + '.2" defer></script>\n<script src="/js/account.js');
pages.terms = head('Terms of Use — Sunny Kumar | thesunny.in', 'Terms of use for thesunny.in: website content, the contact form, free trial demos, quotations and limits of liability.', 'terms') + legal('Terms of Use', 'The fine print, in plain words', '20 December 2026 (accounts, plans &amp; online payment added)', `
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

// ---------- blog: content/blog/*.md -> site/blog/ ----------
const attr = s => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
const BLOG_DIR = path.join(__dirname, 'content', 'blog');
const posts = (fs.existsSync(BLOG_DIR) ? fs.readdirSync(BLOG_DIR).filter(f => f.endsWith('.md')).map(f => md.parse(path.join(BLOG_DIR, f))) : [])
  .sort((a, b) => b.date.localeCompare(a.date) || a.slug.localeCompare(b.slug));
const fmtDate = d => new Date(d + 'T00:00:00Z').toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
pages['blog/index'] = head('Blog — Sunny Kumar | IT, Software & Business Tips', 'Articles by Sunny Kumar on business software, IT infrastructure and getting started with the free 90-day trial.', 'blog/') + `
${pageHero('Blog', 'Notes from the desk', 'Practical articles on business software and IT.')}
<section class="section"><div class="wrap">
 <div class="grid-2">${posts.map(p => `<article class="glass card reveal"><span class="eyebrow">${fmtDate(p.date)}</span><h2><a href="/blog/${p.slug}.html">${attr(p.title)}</a></h2><p>${attr(p.description)}</p><a class="btn btn-ghost" href="/blog/${p.slug}.html">Read more &rarr;</a></article>`).join('')}</div>
</div></section>` + foot;
for (const p of posts) pages['blog/' + p.slug] = head(attr(p.title) + ' — Sunny Kumar', attr(p.description), 'blog/' + p.slug) + `
${pageHero('Blog', attr(p.title), '<time datetime="' + p.date + '">' + fmtDate(p.date) + '</time>')}
<section class="section"><div class="wrap">
 <article class="prose">
${p.html}
 </article>
 <p><a class="btn btn-ghost" href="/blog/">&larr; Back to all posts</a></p>
</div></section>` + foot;
fs.mkdirSync(path.join(OUT, 'blog'), { recursive: true });
fs.mkdirSync(path.join(OUT, 'marketing-agent', 'dashboard'), { recursive: true });

for (const [name, html] of Object.entries(pages)) fs.writeFileSync(path.join(OUT, name + '.html'), html);
fs.writeFileSync(path.join(OUT, 'img', 'favicon.svg'), `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#1E6BFF"/><stop offset="1" stop-color="#7C5CFF"/></linearGradient></defs><rect x="2" y="2" width="60" height="60" rx="14" fill="#0B1B3F"/><text x="32" y="42" text-anchor="middle" font-family="Arial,Helvetica,sans-serif" font-weight="800" font-size="26" fill="url(#g)">SK</text></svg>`);
fs.writeFileSync(path.join(OUT, 'robots.txt'), 'User-agent: *\nAllow: /\nSitemap: https://thesunny.in/sitemap.xml\n');
// the live pages (api/page.php) wrap their HTML in this shell; sitemap.xml is rendered live too
const TPL = path.join(__dirname, 'api', 'tpl'); fs.mkdirSync(TPL, { recursive: true });
fs.writeFileSync(path.join(TPL, 'shell.html'), head('{{TITLE}}', '{{DESC}}', SHELL, '{{HEAD_EXTRA}}\n').replace('<body>', '<body data-page="{{PAGE}}">') + '{{BODY}}' + foot);
fs.writeFileSync(path.join(TPL, 'sitemap-static.txt'), [...NAV.filter(([p]) => p !== 'desk'), ['plans'], ...LEGAL, ...posts.map(p => ['blog/' + p.slug])].map(([p]) => url(p)).join('\n') + '\n');
for (const f of ['projects.html', 'sitemap.xml']) fs.rmSync(path.join(OUT, f), { force: true }); // now rendered live by api/page.php
fs.writeFileSync(path.join(OUT, 'site.webmanifest'), JSON.stringify({ name: 'Sunny Kumar — I.T. Professional', short_name: 'Sunny Kumar', start_url: '/', display: 'standalone', background_color: '#0B1B3F', theme_color: '#0B1B3F',
  icons: [{ src: '/img/icon-192.png', sizes: '192x192', type: 'image/png' }, { src: '/img/icon-512.png', sizes: '512x512', type: 'image/png' }, { src: '/img/icon-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' }] }, null, 1));
// favicon.ico = PNG-in-ICO (16, 32, 48)
{ const ims = [16, 32, 48].map(n => [n, fs.readFileSync(path.join(OUT, 'img', 'icon-' + n + '.png'))]);
  const hdr = Buffer.alloc(6 + 16 * ims.length); hdr.writeUInt16LE(0, 0); hdr.writeUInt16LE(1, 2); hdr.writeUInt16LE(ims.length, 4);
  let off = hdr.length; ims.forEach(([n, b], i) => { const o = 6 + 16 * i; hdr[o] = n; hdr[o + 1] = n; hdr.writeUInt16LE(1, o + 4); hdr.writeUInt16LE(32, o + 6); hdr.writeUInt32LE(b.length, o + 8); hdr.writeUInt32LE(off, o + 12); off += b.length; });
  fs.writeFileSync(path.join(OUT, 'favicon.ico'), Buffer.concat([hdr, ...ims.map(x => x[1])])); }
console.log('built:', Object.keys(pages).map(p => p + '.html').join(', '));
