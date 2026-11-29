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
  await p.goto('file://' + file);
  await p.waitForTimeout(300);
  await shot('who');

  // Awards voter: streaming home
  await p.click('[data-demo="rosa@screenguild.org"]');
  await p.waitForTimeout(400);
  check((await p.textContent('.bill h1')) === 'The Salt Year', `${tag}: hero title`);
  check((await p.$$('.bill-art svg')).length === 3, `${tag}: hero preview shots`);
  check((await p.$$('.row')).length >= 10, `${tag}: at least 10 rows`);
  check((await p.$$('.tile')).length >= 40, `${tag}: rails filled`);
  check(!!(await p.$('.rail.top .topi')), `${tag}: Top 10 row`);
  check(!(await p.$('.rows .row:first-child .tile.dim')), `${tag}: locked titles kept out of the first row`);
  check(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${tag}: horizontal page overflow`);
  await shot('home');
  if (shots) { await p.evaluate(() => scrollTo(0, innerHeight * .85)); await p.waitForTimeout(200); await shot('rails'); await p.evaluate(() => scrollTo(0, 0)); }

  // Hover card (pointer devices only)
  if (w >= 600) {
    await p.evaluate(() => scrollTo(0, innerHeight * .7));
    await p.hover('.row:nth-child(2) .tile:nth-child(2)');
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
  const v = await p.evaluate(() => JSON.parse(localStorage.getItem('sidus.v3')).views.orbit['rosa@screenguild.org']);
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
  await p.selectOption('#e-region', 'americas');
  await p.selectOption('#e-mode', 'all');
  await shot('editor');
  await p.click('#edF button[type=submit]');
  await p.waitForTimeout(300);
  check((await p.textContent('.studio table')).includes('Smoke Signal'), `${tag}: new title listed`);
  await p.click('[data-act="viewers"][data-id="salt"]');
  check((await p.$$('[data-act="revoke"]')).length > 0, `${tag}: viewer log`);
  await p.click('[data-close]');

  // Back as the voter: approved title now plays, new title is on the home page
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="rosa@screenguild.org"]');
  check(!!(await p.$('.thumb[data-open^="u"]')), `${tag}: distributor's new title appears for viewers`);
  await p.click('.thumb[data-open="kestrel"]');
  check(!!(await p.$('.m-art [data-play="kestrel"]')), `${tag}: approval grants access`);
  await ctx.close();
}
await b.close();
if (errors.length) { console.error('✗ ' + errors.join('\n✗ ')); process.exit(1); }
console.log('✓ Sidus smoke test passed (390px and 1280px)');
