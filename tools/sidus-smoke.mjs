#!/usr/bin/env node
/* Sidus smoke test: demo door, gallery home (one film, then films and actors), film and actor lists with filters,
   access request, one-time terms + watermarked playback with subtitles, the light back office, approval round trip.
   Fails on any JavaScript error. Screenshots go to $SHOTS if set. */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import zlib from 'node:zlib';
import { root, launch } from './pw.mjs';

const body = fs.readFileSync(path.join(root, 'sidus/index.html'), 'utf8');
const file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'sidus-')), 'index.html');
fs.writeFileSync(file, `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"></head><body>${body}</body></html>`);
const shots = process.env.SHOTS;
const errors = [];
const check = (cond, msg) => { if (!cond) errors.push(msg); };
const pdf = name => ({ name, mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n% Sidus test file\n') });
const png = name => ({ name, mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAFElEQVR4nGP8z8Dwn4GBgYGJAQoAHxcCAr7cJ3kAAAAASUVORK5CYII=', 'base64') });
/* a real PNG of any size, plain black: small on disk, decodable by browsers and by PHP */
const hdPng = (name, w, h) => { const zl = zlib, crc = b => zl.crc32(b) >>> 0, chunk = (t, d) => { const l = Buffer.alloc(4); l.writeUInt32BE(d.length); const td = Buffer.concat([Buffer.from(t), d]), c = Buffer.alloc(4); c.writeUInt32BE(crc(td)); return Buffer.concat([l, td, c]); }; const ih = Buffer.alloc(13); ih.writeUInt32BE(w, 0); ih.writeUInt32BE(h, 4); ih[8] = 8; ih[9] = 2; return { name, mimeType: 'image/png', buffer: Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ih), chunk('IDAT', zl.deflateSync(Buffer.alloc(h * (1 + w * 3)))), chunk('IEND', Buffer.alloc(0))]) }; };

const b = await launch();
for (const [w, h] of [[390, 844], [1280, 860]]) {
  const ctx = await b.newContext({ viewport: { width: w, height: h }, colorScheme: 'dark', hasTouch: w < 600 });
  await ctx.route(/fonts\.(googleapis|gstatic)\.com/, r => r.abort());
  const p = await ctx.newPage();
  const tag = `${w}px`;
  const shot = async (name, opts = {}) => { if (shots) await p.screenshot({ path: `${shots}/${name}-${w}.png`, ...opts }); };
  p.on('pageerror', e => errors.push(`${tag}: ${e.message}`));
  p.on('console', m => { if (/Content Security Policy/i.test(m.text())) errors.push(`${tag}: CSP blocked something: ${m.text().slice(0, 160)}`); });
  await p.goto('file://' + file);
  await p.waitForTimeout(300);
  await shot('who');

  // Industry guest applies for access
  await p.click('[data-act="addprof"]');
  await p.fill('#a-name', 'Ines Duarte');
  await p.fill('#a-email', 'ines@duartecasting.pt');
  await p.fill('#a-co', 'Duarte Casting');
  await p.selectOption('#a-role', 'casting');
  await p.fill('#a-country', 'Portugal');
  await p.fill('#a-note', 'Casting a series in Porto.');
  await shot('apply');
  await p.check('#a-ok');
  await p.click('#applyF button[type=submit]');
  check(!!(await p.$('.okmsg')) && (await p.textContent('.prof.wait')).includes('under review'), `${tag}: application received and shown as pending`);
  check(!(await p.$('[data-demo="ines@duartecasting.pt"]')), `${tag}: no access before approval`);

  // Awards voter: streaming home
  await p.click('[data-demo="rosa@screenguild.org"]');
  await p.waitForTimeout(400);
  check((await p.textContent('.bill h1')) === 'The Salt Year', `${tag}: hero title`);
  check((await p.$$('.bill-art svg')).length === 1 && /Watch|Resume/.test(await p.textContent('.bill .cta')), `${tag}: one featured film with a Watch button`);
  check((await p.$$('#filmBand .tile')).length === 6 && !(await p.$('#filmBand .tile.dim')), `${tag}: six films on the home page, none of them locked`);
  check((await p.$$('#actorBand .pcard')).length === 6, `${tag}: six actors on the home page, so rows are always full`);
  check((await p.$$('#annRow .acard')).length === 4, `${tag}: announcements`);
  check(!(await p.$('.rail')) && (await p.$$('.tabs button')).length === 4, `${tag}: no carousels, four menu entries`);
  check(await p.evaluate(() => !document.body.classList.contains('desk') && getComputedStyle(document.body).backgroundColor === 'rgb(11, 11, 12)'), `${tag}: member side uses the dark gallery look`);
  check(await p.evaluate(() => { const v = [...document.querySelectorAll('svg[viewBox]')]; return v.length > 10 && v.every(x => /^[\d.\s-]+$/.test(x.getAttribute('viewBox'))); }), `${tag}: every picture has a valid size`);
  check(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${tag}: horizontal page overflow`);
  await shot('home', { fullPage: true });

  // Industry: worldwide box office by territory, festivals, awards season
  await p.click('#indBand [data-ind="box"]');
  check((await p.textContent('.page-h h1')) === 'Box office' && (await p.textContent('.kpis')).includes('2,585,000') && (await p.$$('#boxTerr tbody tr')).length === 10, `${tag}: worldwide box office, ten territories`);
  const fr = await p.textContent('#boxTerr tbody tr:has-text("France")');
  check(fr.includes('195,300') && fr.includes('€1.4M') && fr.includes('Winter Market') && fr.includes('8%'), `${tag}: a territory adds up its titles (${fr})`);
  check((await p.textContent('#boxTerr tbody tr:first-child')).includes('India') && (await p.textContent('#boxTitles tbody tr:first-child')).includes("The Cartographer's Daughter"), `${tag}: biggest territory and title come first`);
  check(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${tag}: box office page overflow`);
  await shot('boxoffice', { fullPage: true });
  await p.click('.tools [data-ind="fests"]');
  check((await p.textContent('.page-h h1')) === 'Festivals' && (await p.textContent('#festTable')).includes('Lumen Film Festival') && (await p.$$('#festTable tbody tr')).length >= 8, `${tag}: festival selections`);
  await shot('festivals');
  await p.click('.tools [data-ind="awards"]');
  check((await p.textContent('.page-h h1')) === 'Awards season' && (await p.$$('.cat')).length >= 5 && (await p.textContent('.cat:first-of-type')).includes('Best International Feature'), `${tag}: awards season by category`);
  await p.click('#awTools [data-aw="actress"]');
  check((await p.$$('.cat')).length === 1 && (await p.$$('.cat .pcard')).length === 2 && (await p.textContent('.cat')).includes('Noor Brandt') && (await p.textContent('.cat')).includes('Radhika Joshi'), `${tag}: awards by category: actress`);
  await p.selectOption('#aCountry', 'Poland');
  check((await p.$$('.cat .pcard')).length === 1 && (await p.textContent('.cat')).includes('The Salt Year · Poland'), `${tag}: awards by country`);
  await p.click('#awTools [data-aw=""]');
  check((await p.$$('.cat')).length === 2 && (await p.textContent('.page-h')).includes('from Poland'), `${tag}: one country, all categories`);
  await p.selectOption('#aCountry', '');
  await p.click('#awTools [data-aw="actor"]');
  check((await p.$$('.cat .pcard')).length === 4 && (await p.textContent('#main')).includes('Kofi Asante'), `${tag}: awards by category: actor`);
  await p.click('#awTools [data-aw="film"]');
  check((await p.$$('.cat .tile')).length >= 8 && !(await p.$('.cat .pcard')), `${tag}: awards by category: film`);
  await shot('awards');
  await p.click('#awTools [data-aw=""]');
  await p.click('[data-go="home"]');

  // Films page: collections and filters
  await p.click('#filmBand [data-coll="fyc"]');
  check((await p.textContent('.page-h h1')) === 'Films' && (await p.getAttribute('.tools [data-coll="fyc"]', 'aria-pressed')) === 'true' && (await p.$$('.grid .tile')).length >= 3, `${tag}: a collection chosen on the home page opens the films list`);
  await p.click('.tools [data-coll=""]');
  await p.selectOption('#fRegion', 'asia');
  check((await p.$$('.grid .tile')).length >= 3 && (await p.$$('.grid .tile')).length < 25, `${tag}: region filter`);
  await p.selectOption('#fRegion', '');
  check((await p.$$('.grid .tile')).length === 25, `${tag}: all 25 titles listed`);
  check(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${tag}: films page overflow`);
  await shot('films');
  await p.click('.tools [data-coll="series"]');
  check((await p.$$('.grid .tile')).length >= 3 && (await p.textContent('.grid')).includes('episodes'), `${tag}: series`);
  await p.click('.tools [data-coll=""]');

  // Locked title -> one-click request
  await p.click('.thumb[data-open="kestrel"]');
  await p.click('.m-art [data-act="request"]');
  await p.waitForTimeout(200);
  check((await p.textContent('.m-art .cta')).includes('Requested'), `${tag}: request recorded`);
  await p.click('[data-close]');

  // Series title page, then confidential title: one-time terms, playback
  await p.click('.thumb[data-open="longtable"]');
  check((await p.$$('.eps li')).length === 6 && (await p.$$('.mgrid .mc')).length >= 3, `${tag}: episodes and more-like-this`);
  check((await p.$$('#sec-cast .pcard')).length === 3 && (await p.textContent('#sec-credits')).includes('Casting director') && (await p.textContent('#sec-casting')).includes('Ane Etxeberria'), `${tag}: cast, credits and casting supporting statement`);
  check((await p.textContent('.m-art .cta')).includes('Add to my list'), `${tag}: add to my list button`);
  check((await p.textContent('#sec-ann')).includes('episodes 1 to 3') && (await p.$$('#sec-press .stills span')).length === 4 && (await p.textContent('#sec-box')).includes('Not released'), `${tag}: announcement, press kit and box office`);
  const [dl] = await Promise.all([p.waitForEvent('download', { timeout: 6000 }).catch(() => null), p.click('[data-act="presskit"]')]);
  check(!!dl && dl.suggestedFilename() === 'the-long-table-press-notes.txt', `${tag}: press notes download`);
  await p.click('#sec-credits [data-person]');
  check((await p.textContent('.p-top .brandline')).includes('Casting director'), `${tag}: casting director profile`);
  await shot('title');
  await p.click('[data-close]');
  await p.click('.thumb[data-open="orbit"]');
  await p.click('.m-art [data-play="orbit"]');
  await p.click('#termsOk');
  await p.waitForTimeout(1500);
  check(!!(await p.$('.player canvas')), `${tag}: player canvas`);
  check((await p.textContent('.wm')).includes('Rosa Lindqvist'), `${tag}: watermark names viewer`);
  check((await p.textContent('[data-cc]')).includes('English'), `${tag}: English subtitles on by default`);
  await p.click('[data-cc]');
  check((await p.textContent('[data-cc]')).includes('French'), `${tag}: subtitle track cycles`);
  await p.click('[data-skip]');
  await p.waitForTimeout(1200);
  check(await p.evaluate(() => document.querySelector('[data-skip]').hidden), `${tag}: skip intro`);
  await shot('player');
  await p.keyboard.press('Escape');
  await p.waitForTimeout(200);
  const v = await p.evaluate(() => JSON.parse(localStorage.getItem('sidus.v9')).views.orbit['rosa@screenguild.org']);
  check(v && v.plays === 1 && v.maxPos >= 8, `${tag}: play and progress saved ${JSON.stringify(v)}`);
  await p.click('.thumb[data-open="dust"]');
  await p.click('.m-art [data-play="dust"]');
  await p.waitForTimeout(400);
  check(!!(await p.$('.player')) && !(await p.$('#termsOk')), `${tag}: terms asked only once`);
  await p.keyboard.press('Escape');

  // Distributor
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="maya@northlight.film"]');
  await p.waitForTimeout(300);
  check(!!(await p.$('.studio')), `${tag}: studio opens for rights holder`);
  check(await p.evaluate(() => document.body.classList.contains('desk') && getComputedStyle(document.body).backgroundColor === 'rgb(245, 245, 247)' && getComputedStyle(document.querySelector('.panel')).borderRadius === '28px'), `${tag}: back office uses the light look`);
  check(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${tag}: studio overflow`);
  await shot('studio', { fullPage: true });
  const reqs = await p.$$('.req');
  check(reqs.length === 3, `${tag}: 3 pending requests, got ${reqs.length}`);
  const approve = await p.$('.req:has-text("Rosa Lindqvist") [data-act="approve"]');
  check(!!approve, `${tag}: Rosa's request visible`);
  if (approve) await approve.click();
  await p.click('[data-act="new"]');
  await p.fill('#e-title', 'Smoke Signal');
  await p.fill('#e-country', 'Chile');
  await p.fill('#e-castl', 'Zed Newface | The stranger | Nova Talent\nNoor Brandt | Ana');
  await p.fill('#e-crew', 'Producer: Ana Prod');
  await p.fill('#e-cby', 'Cee Dee');
  await p.fill('#e-cnote', 'We cast it in a week.');
  await p.fill('#e-ah', 'Smoke Signal announced');
  await p.fill('#e-box', 'Chile | 2026-10-01 | 12,000 | CLP 60M');
  await p.selectOption('#e-region', 'americas');
  await p.selectOption('#e-mode', 'all');
  // proof is required before a film can be sent to 11:11
  const lastToast = () => p.evaluate(() => { const t = [...document.querySelectorAll('.toast')].pop(); return t ? t.textContent : ''; });
  await p.click('#edF button[type=submit]');
  check(!!(await p.$('#edF')) && (await lastToast()).includes('exists'), `${tag}: a film cannot be sent without proof that it exists`);
  await p.fill('#e-links', 'not a link');
  await p.click('#edF button[type=submit]');
  check((await lastToast()).includes('https://'), `${tag}: proof links must be https`);
  await p.fill('#e-links', 'https://www.example.org/films/smoke-signal');
  await p.click('#edF button[type=submit]');
  check(!!(await p.$('#edF')) && (await lastToast()).includes('rights'), `${tag}: a rights document is required`);
  await p.setInputFiles('[data-up="press"]', { name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('hello') });
  check((await lastToast()).includes('PDF') && (await p.$$('#f-press li')).length === 0, `${tag}: wrong file type refused`);
  await p.setInputFiles('[data-up="rights"]', pdf('sales-agreement.pdf'));
  await p.setInputFiles('[data-up="art"]', png('small-art.png'));
  await p.waitForTimeout(300);
  check((await lastToast()).includes('HD') && (await p.$$('#f-art li')).length === 0, `${tag}: a cover that is not HD is refused`);
  await p.setInputFiles('[data-up="art"]', hdPng('key-art.png', 1920, 1080));
  await p.setInputFiles('[data-up="stills"]', [hdPng('still-1.png', 1920, 1080), hdPng('still-2.png', 1080, 1920)]);
  await p.setInputFiles('[data-up="press"]', pdf('press-kit.pdf'));
  await p.waitForSelector('#f-art li');
  check((await p.$$('#f-rights li')).length === 1 && (await p.$$('#f-stills li')).length === 2 && (await p.textContent('#f-rights')).includes('sales-agreement.pdf'), `${tag}: files listed after upload`);
  check(!!(await p.$('#e-prev svg image')), `${tag}: key art replaces the generated artwork`);
  await p.click('[data-rmf="stills|1"]');
  check((await p.$$('#f-stills li')).length === 1, `${tag}: an upload can be removed`);
  await p.selectOption('#e-basis', 'sales');
  await p.fill('#e-holder', 'Humo Films');
  await p.click('#edF button[type=submit]');
  check(!!(await p.$('#edF')) && (await lastToast()).includes('confirmation'), `${tag}: the sales agent must confirm`);
  await p.check('#e-decl');
  await shot('editor');
  await p.click('#edF button[type=submit]');
  await p.waitForSelector('#edF', { state: 'detached', timeout: 5000 }).catch(() => {});
  await p.waitForTimeout(300);
  check((await p.textContent('.studio table')).includes('Smoke Signal') && (await p.textContent('.studio table')).includes('In review'), `${tag}: new title listed as in review`);
  await p.click('[data-act="viewers"][data-id="salt"]');
  check((await p.$$('[data-act="revoke"]')).length > 0, `${tag}: viewer log`);
  await p.click('[data-close]');

  // Back as the voter: approved title now plays, new title is on the home page
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="rosa@screenguild.org"]');
  const newId = await p.evaluate(() => JSON.parse(localStorage.getItem('sidus.v9')).titles.find(t => t.title === 'Smoke Signal').id);
  await p.click('[data-go="films"]');
  check((await p.$$('.grid .tile')).length === 25 && !(await p.$(`.thumb[data-open="${newId}"]`)), `${tag}: a submitted film stays offline until approved`);
  await p.click('.thumb[data-open="kestrel"]');
  check(!!(await p.$('.m-art [data-play="kestrel"]')), `${tag}: approval grants access`);
  check(await p.evaluate(() => getComputedStyle(document.querySelector('.modal')).backgroundColor === 'rgb(16, 16, 17)'), `${tag}: film page in the member look`);
  await p.click('[data-close]');
  await p.click('[data-go="home"]');
  await p.click('#actorBand [data-tfree="1"]');
  check((await p.textContent('.page-h h1')) === 'Actors' && (await p.$$('.pgrid .pcard')).length >= 2 && (await p.$$('.pgrid .pcard')).length < 20 && (await p.$$('.pgrid .st.now')).length === (await p.$$('.pgrid .pcard')).length, `${tag}: "Free now" lists only actors who are free`);
  await p.click('.tools [data-tfree="0"]');
  await p.selectOption('#tLang', 'Polish');
  check((await p.$$('.pgrid .pcard')).length >= 2 && (await p.textContent('.pgrid')).includes('Noor Brandt'), `${tag}: language filter`);
  await p.click('.pgrid .pcard:has-text("Noor Brandt")');
  const bk = await p.textContent('#sec-book');
  check(bk.includes('Polish (native)') && bk.includes('Shown to casting directors') && !bk.includes('oskar@brennervale.com'), `${tag}: booking details shown, contact kept for casting and sales`);
  await p.click('[data-close]');

  // Sales agent's cast list created and linked talent profiles
  const ppl = await p.evaluate(() => JSON.parse(localStorage.getItem('sidus.v9')).people);
  const zed = ppl.find(x => x.name === 'Zed Newface'), noor = ppl.find(x => x.name === 'Noor Brandt');
  check(zed && zed.credits.length === 1 && noor.credits.length === 2, `${tag}: cast names create and link profiles`);
  check(ppl.some(x => x.name === 'Cee Dee' && x.kind === 'casting'), `${tag}: casting director gets a profile`);

  // Casting director: browse talent, shortlist, enquire, showreel
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="leila@haddadcasting.com"]');
  await p.click('[data-go="talent"]');
  check((await p.$$('.pgrid .pcard')).length >= 40, `${tag}: talent directory`);
  await shot('talent');
  await p.click('.pcard:has-text("Noor Brandt")');
  check((await p.textContent('.p-top h2')) === 'Noor Brandt' && (await p.$$('.sec .mc')).length === 1, `${tag}: actor profile with live credits only`);
  await shot('actor');
  await p.click('[data-act="short"]');
  await p.click('[data-act="enquire"]');
  check((await p.textContent('.p-top .cta')).includes('Shortlisted') && (await p.textContent('.p-top .cta')).includes('Enquiry sent'), `${tag}: shortlist and enquiry`);
  await p.click('[data-act="reel"]');
  await p.waitForTimeout(500);
  check(!!(await p.$('.player canvas')), `${tag}: showreel plays`);
  await p.keyboard.press('Escape');
  await p.click('[data-go="mylist"]');
  check((await p.$$('.pgrid .pcard')).length === 1, `${tag}: shortlist on My list`);

  // Track record on a profile, then the casting lab
  await p.click('.pgrid .pcard');
  check((await p.textContent('#sec-pfest')).includes('Lumen Film Festival') && (await p.textContent('#sec-pbox')).includes('187,000'), `${tag}: festival and box office record on the actor page`);
  await p.click('[data-close]');
  await p.click('[data-go="lab"]');
  const est0 = await p.textContent('#lab-out .big');
  await p.selectOption('#lab-dir', 'Aditi Kulkarni');
  await p.click('#lab-cast ~ .acts [data-labadd]');
  await p.fill('#lab-q', 'india');
  await p.click('#lab-res [data-labadd]');
  const est1 = await p.textContent('#lab-out .big');
  check((await p.$$('#lab-cast .lrow')).length === 2 && est1 !== est0 && / to /.test(est1), `${tag}: casting lab estimate changes with the line-up (${est0} -> ${est1})`);
  await shot('lab', { fullPage: true });
  await p.click('[data-act="labsave"]');
  check((await p.$$('#lab-out .req')).length === 1, `${tag}: line-up saved`);
  check(await p.evaluate(() => document.body.classList.contains('desk')), `${tag}: casting lab is part of the back office`);
  await p.click('#lab-out [data-open]');
  check(await p.evaluate(() => getComputedStyle(document.querySelector('.modal')).backgroundColor === 'rgb(16, 16, 17)' && getComputedStyle(document.querySelector('.modal h2')).color === 'rgb(235, 230, 220)'), `${tag}: a film page opened from the back office keeps the member look`);
  await p.click('[data-close]');
  await p.click('[data-go="home"]'); await p.click('.bill [data-open="salt"]');
  check((await p.textContent('#sec-fest')).includes('Best First Feature'), `${tag}: festivals on the film page`);
  await p.click('[data-close]');

  // Talent agent: roster, enquiries, add a talent
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="oskar@brennervale.com"]');
  check((await p.textContent('.st-head h1')) === 'Your talents' && (await p.$$('.studio tbody tr')).length === 8, `${tag}: agent roster`);
  check((await p.$$('.req')).length === 3, `${tag}: agent sees 3 enquiries`);
  await p.click('.studio tbody tr:first-child [data-act="editp"]');
  await p.fill('#p-avail', 'Available from May 2027');
  await p.fill('[data-role="salt"]', 'Marta (lead)');
  await p.fill('#p-extra', 'Harbour Lights | 2024 | Nina');
  await p.fill('#p-skills', 'Sailing, Fencing');
  await p.click('#pF button[type=submit]');
  await p.click('.studio tbody tr:first-child [data-person]');
  const pg = await p.textContent('.modal');
  check(pg.includes('Available from May 2027') && pg.includes('oskar@brennervale.com') && pg.includes('Harbour Lights') && pg.includes('Marta (lead)') && pg.includes('Fencing'), `${tag}: agent updates the actor's page and booking details`);
  await p.click('[data-close]');
  await shot('roster', { fullPage: true });
  await p.click('.req [data-act="answered"]');
  await p.click('[data-act="newp"]');
  await p.fill('#p-name', 'Zed Newface');
  await p.fill('#p-bio', 'Signed this week.');
  await p.click('#pF button[type=submit]');
  check((await p.$$('.studio tbody tr')).length === 9 && (await p.textContent('.studio table')).includes('Smoke Signal'), `${tag}: agent claims an actor and keeps their credit`);

  // Actor: own profile, and can watch the film they are in
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="noor@noorbrandt.com"]');
  check((await p.textContent('.st-head h1')) === 'Your profile', `${tag}: actor profile desk`);
  await p.click('[data-act="editp"]');
  await p.fill('#p-based', 'Berlin, Germany');
  await p.click('#pF button[type=submit]');
  check((await p.textContent('.studio table')).includes('Berlin, Germany'), `${tag}: actor edits own profile`);

  // Journalist: sees the publicist's contact and asks for an interview
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="jun@ccweekly.com"]');
  await p.click('[data-go="talent"]');
  await p.click('.pgrid .pcard:has-text("Noor Brandt")');
  check((await p.textContent('#sec-book')).includes('claire@lumierepr.com') && !(await p.$('[data-act="enquire"]')), `${tag}: journalist sees the press contact, not the casting buttons`);
  await p.click('[data-act="interview"]');
  check((await p.textContent('.p-top .cta')).includes('Interview requested'), `${tag}: interview request recorded`);
  await p.click('[data-close]');

  // PR: client list and headshots
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="claire@lumierepr.com"]');
  check((await p.textContent('.st-head h1')) === 'Your clients' && (await p.$$('.studio tbody tr')).length === 3, `${tag}: PR client list`);
  check((await p.$$('.req')).length === 2 && (await p.textContent('.st-grid')).includes('asked to interview') && (await p.textContent('.st-grid')).includes('Jun Watanabe'), `${tag}: the publicist receives interview requests`);
  await p.click('[data-act="editp"]');
  await p.setInputFiles('#p-file', [{ name: 'a.png', mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAFElEQVR4nGP8z8Dwn4GBgYGJAQoAHxcCAr7cJ3kAAAAASUVORK5CYII=', 'base64') }, { name: 'b.png', mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAFElEQVR4nGP8z8Dwn4GBgYGJAQoAHxcCAr7cJ3kAAAAASUVORK5CYII=', 'base64') }]);
  await p.waitForSelector('#p-shots .shot:nth-child(2)');
  await p.click('#pF button[type=submit]');
  await p.waitForTimeout(200);
  check(!!(await p.$('.studio tbody .th.sq img')), `${tag}: PR uploads headshots`);

  // 11:11 team reviews the application; the guest can then sign in
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="admissions@sidus.example"]');
  check((await p.$$('#guestQ .req')).length === 4, `${tag}: four applications waiting`);
  check((await p.$$('#filmQ .req')).length === 1, `${tag}: one film waiting for approval`);
  const pr = await p.textContent('#filmQ .proof');
  check(pr.includes('example.org') && pr.includes('sales-agreement.pdf') && pr.includes('World sales agent') && pr.includes('Humo Films') && (await p.textContent('#filmQ')).includes('Confirmed by Maya Coren'), `${tag}: 11:11 sees the proof (${pr.slice(0, 120)})`);
  const [pop] = await Promise.all([p.waitForEvent('popup', { timeout: 5000 }).catch(() => null), p.click('#filmQ .file:has-text("sales-agreement.pdf")')]);
  check(!!pop, `${tag}: 11:11 opens a proof document`); if (pop) await pop.close();
  await p.click('#filmQ [data-open]');
  check(!!(await p.$('.m-art [data-play]')) && (await p.$$('#sec-press .still img')).length === 1 && (await p.textContent('#sec-press')).includes('press kit (PDF)'), `${tag}: 11:11 previews the film with its stills and press kit`);
  await p.click('[data-close]');
  // 11:11 asks for more proof; the sales agent adds it; the film comes back
  await p.click('#filmQ [data-act="askproof"]');
  await p.fill('#ap-note', 'Please add the certificate of nationality.');
  await p.click('#apF button[type=submit]');
  check((await p.$$('#filmQ .req')).length === 0 && (await p.textContent('#proofQ')).includes('certificate of nationality'), `${tag}: 11:11 asks for more proof`);
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="maya@northlight.film"]');
  check((await p.textContent('#askQ')).includes('certificate of nationality') && (await p.textContent('.studio table')).includes('Proof requested'), `${tag}: the sales agent sees what 11:11 asked`);
  await p.click('#askQ [data-act="edit"]');
  check((await p.textContent('.notice')).includes('certificate of nationality'), `${tag}: the request is shown in the editor`);
  await p.setInputFiles('[data-up="exist"]', pdf('certificate-of-nationality.pdf'));
  await p.waitForSelector('#f-exist li');
  await p.click('#edF button[type=submit]');
  await p.waitForSelector('#edF', { state: 'detached', timeout: 5000 }).catch(() => {});
  check((await lastToast()).includes('sent back to 11:11') && (await p.textContent('.studio table')).includes('In review'), `${tag}: the film goes back to 11:11`);
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="admissions@sidus.example"]');
  check((await p.textContent('#filmQ .proof')).includes('certificate-of-nationality.pdf'), `${tag}: the new proof reaches 11:11`);
  await p.click('#filmQ [data-act="film-ok"]');
  await shot('admissions', { fullPage: true });
  await p.click('.req:has-text("Ines Duarte") [data-act="app-ok"]');
  await p.click('.req:has-text("Kenji Morita") [data-act="app-no"]');
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="ines@duartecasting.pt"]');
  check(!!(await p.$('.bill')) && !!(await p.$('[data-go="talent"]')), `${tag}: approved guest signs in`);
  await p.click('[data-go="films"]');
  check(!!(await p.$(`.thumb[data-open="${newId}"]`)), `${tag}: approved film is online for viewers`);
  await ctx.close();
}
await b.close();
if (errors.length) { console.error('✗ ' + errors.join('\n✗ ')); process.exit(1); }
console.log('✓ Sidus smoke test passed (390px and 1280px)');
