#!/usr/bin/env node
/* Sidus smoke test: profile picker, streaming home (hero, rails, Top 10, hover card), browse filters, access request,
   one-time terms + watermarked playback with subtitles, distributor studio, approval round trip.
   Fails on any JavaScript error. Screenshots go to $SHOTS if set. */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { root, launch } from './pw.mjs';

const body = fs.readFileSync(path.join(root, 'sidus/index.html'), 'utf8');
const file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'sidus-')), 'index.html');
fs.writeFileSync(file, `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"></head><body>${body}</body></html>`);
const shots = process.env.SHOTS;
const errors = [];
const check = (cond, msg) => { if (!cond) errors.push(msg); };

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
  check((await p.$$('.bill-art svg')).length === 3, `${tag}: hero preview shots`);
  check((await p.$$('.row')).length >= 10, `${tag}: at least 10 rows`);
  check((await p.$$('.tile')).length >= 40, `${tag}: rails filled`);
  check(!!(await p.$('.rail.top .topi')), `${tag}: Top 10 row`);
  check((await p.$$('#annRow .acard')).length >= 4, `${tag}: announcements row`);
  check(!(await p.$('.rows .row:first-child .tile.dim')), `${tag}: locked titles kept out of the first row`);
  check(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${tag}: horizontal page overflow`);
  await shot('home');
  if (shots) { await p.evaluate(() => scrollTo(0, innerHeight * .85)); await p.waitForTimeout(200); await shot('rails'); await p.evaluate(() => scrollTo(0, 0)); }

  // Hover card (pointer devices only)
  if (w >= 600) {
    await p.evaluate(() => scrollTo(0, innerHeight * .7));
    await p.hover('.row:nth-child(3) .tile:nth-child(2)');
    await p.waitForTimeout(800);
    check(!!(await p.$('.hcard [data-play]')), `${tag}: hover card with play button`);
    await shot('hover');
    await p.mouse.move(5, 5);
    await p.evaluate(() => scrollTo(0, 0));
  }

  // Browse page with filters
  await p.click('[data-go="films"]');
  await p.click('[data-region="asia"]');
  check((await p.textContent('.page-h h1')) === 'Films' && (await p.$$('.grid .tile')).length >= 3, `${tag}: region filter`);
  await shot('films');
  await p.click('[data-go="series"]');
  check((await p.$$('.grid .tile')).length >= 3, `${tag}: series page`);
  await p.click('[data-go="home"]');
  await p.waitForTimeout(200);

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
  await shot('studio', { fullPage: true });
  const reqs = await p.$$('.req');
  check(reqs.length === 3, `${tag}: 3 pending requests, got ${reqs.length}`);
  const approve = await p.$('.req:has-text("Rosa Lindqvist") [data-act="approve"]');
  check(!!approve, `${tag}: Rosa's request visible`);
  if (approve) await approve.click();
  await p.click('[data-act="new"]');
  await p.fill('#e-title', 'Smoke Signal');
  await p.fill('#e-country', 'Chile');
  await p.fill('#e-cast', 'Zed Newface, Noor Brandt');
  await p.fill('#e-crew', 'Producer: Ana Prod');
  await p.fill('#e-cby', 'Cee Dee');
  await p.fill('#e-cnote', 'We cast it in a week.');
  await p.fill('#e-ah', 'Smoke Signal announced');
  await p.fill('#e-box', 'Chile | 2026-10-01 | 12,000 | CLP 60M');
  await p.selectOption('#e-region', 'americas');
  await p.selectOption('#e-mode', 'all');
  await shot('editor');
  await p.click('#edF button[type=submit]');
  await p.waitForTimeout(300);
  check((await p.textContent('.studio table')).includes('Smoke Signal') && (await p.textContent('.studio table')).includes('In review'), `${tag}: new title listed as in review`);
  await p.click('[data-act="viewers"][data-id="salt"]');
  check((await p.$$('[data-act="revoke"]')).length > 0, `${tag}: viewer log`);
  await p.click('[data-close]');

  // Back as the voter: approved title now plays, new title is on the home page
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="rosa@screenguild.org"]');
  const newId = await p.evaluate(() => JSON.parse(localStorage.getItem('sidus.v9')).titles.find(t => t.title === 'Smoke Signal').id);
  check(!(await p.$(`.thumb[data-open="${newId}"]`)), `${tag}: a submitted film stays offline until approved`);
  await p.click('.thumb[data-open="kestrel"]');
  check(!!(await p.$('.m-art [data-play="kestrel"]')), `${tag}: approval grants access`);
  await p.click('[data-close]');
  check(!!(await p.$('.rail.ppl .pcard')), `${tag}: actors row on home`);
  await p.click('.rail.ppl .pcard:has-text("Noor Brandt")');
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
  await p.click('[data-go="home"]'); await p.click('.thumb[data-open="salt"]');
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

  // PR: client list and headshots
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="claire@lumierepr.com"]');
  check((await p.textContent('.st-head h1')) === 'Your clients' && (await p.$$('.studio tbody tr')).length === 3, `${tag}: PR client list`);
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
  await p.click('#filmQ [data-open]');
  check(!!(await p.$('.m-art [data-play]')), `${tag}: 11:11 can preview a film in review`);
  await p.click('[data-close]');
  await p.click('#filmQ [data-act="film-ok"]');
  await shot('admissions', { fullPage: true });
  await p.click('.req:has-text("Ines Duarte") [data-act="app-ok"]');
  await p.click('.req:has-text("Kenji Morita") [data-act="app-no"]');
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="ines@duartecasting.pt"]');
  check(!!(await p.$('.bill')) && !!(await p.$('[data-go="talent"]')), `${tag}: approved guest signs in`);
  check(!!(await p.$(`.thumb[data-open="${newId}"]`)), `${tag}: approved film is online for viewers`);
  await ctx.close();
}
await b.close();
if (errors.length) { console.error('✗ ' + errors.join('\n✗ ')); process.exit(1); }
console.log('✓ Sidus smoke test passed (390px and 1280px)');
