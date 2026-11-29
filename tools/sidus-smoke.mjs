#!/usr/bin/env node
/* Sidus smoke test: sign in, request access, NDA + watermarked playback, distributor studio, approval round trip.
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
  const ctx = await b.newContext({ viewport: { width: w, height: h }, colorScheme: 'dark' });
  await ctx.route(/fonts\.(googleapis|gstatic)\.com/, r => r.abort());
  const p = await ctx.newPage();
  const tag = `${w}px`;
  p.on('pageerror', e => errors.push(`${tag}: ${e.message}`));
  await p.goto('file://' + file);
  await p.waitForTimeout(300);
  if (shots) await p.screenshot({ path: `${shots}/login-${w}.png` });

  // Awards voter
  await p.click('[data-demo="rosa@screenguild.org"]');
  await p.waitForTimeout(300);
  check((await p.textContent('.bill h1')) === 'The Salt Year', `${tag}: billboard title`);
  check((await p.$$('.card')).length >= 12, `${tag}: rails rendered`);
  check(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${tag}: horizontal page overflow`);
  check(!!(await p.$('.rail.top .topi')), `${tag}: Top 10 row`);
  if (shots) await p.screenshot({ path: `${shots}/browse-${w}.png` });
  if (shots) { await p.evaluate(() => scrollTo(0, innerHeight * .9)); await p.waitForTimeout(200); await p.screenshot({ path: `${shots}/rails-${w}.png` }); await p.evaluate(() => scrollTo(0, 0)); }
  await p.click('[data-region="asia"]');
  check((await p.textContent('.grid-h h1')) === 'Asia & Pacific' && (await p.$$('.grid .card')).length >= 3, `${tag}: region filter`);
  await p.click('[data-region=""]');
  await p.waitForTimeout(200);

  // Locked title -> request access
  await p.click('.pos[data-open="kestrel"]');
  await p.fill('#reqNote', 'Second-round voting committee');
  await p.click('#reqF button[type=submit]');
  await p.waitForTimeout(200);
  check((await p.textContent('.access .pill')).includes('Requested'), `${tag}: request recorded`);
  await p.click('[data-close]');

  // NDA + playback
  await p.click('.pos[data-open="orbit"]');
  if (shots) await p.screenshot({ path: `${shots}/title-${w}.png` });
  await p.click('.access [data-play="orbit"]');
  await p.check('#ndaOk');
  await p.click('#ndaF button[type=submit]');
  await p.waitForTimeout(1600);
  check(!!(await p.$('.player canvas')), `${tag}: player canvas`);
  check((await p.textContent('.wm')).includes('Rosa Lindqvist'), `${tag}: watermark names viewer`);
  check((await p.textContent('[data-cc]')).includes('English'), `${tag}: English subtitles on by default`);
  await p.click('[data-cc]');
  check((await p.textContent('[data-cc]')).includes('French'), `${tag}: subtitle track cycles`);
  await p.waitForTimeout(6500);
  check(!(await p.textContent('#tc')).startsWith('0:00 '), `${tag}: playback clock advances`);
  await p.click('[data-sk="10"]');
  if (shots) await p.screenshot({ path: `${shots}/player-${w}.png` });
  await p.keyboard.press('Escape');
  await p.waitForTimeout(200);
  const v = await p.evaluate(() => JSON.parse(localStorage.getItem('sidus.v2')).views.orbit['rosa@screenguild.org']);
  check(v && v.plays === 1 && v.maxPos >= 10, `${tag}: play and progress saved ${JSON.stringify(v)}`);

  // Distributor
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="maya@northlight.film"]');
  await p.waitForTimeout(300);
  check(!!(await p.$('.studio')), `${tag}: studio opens for rights holder`);
  if (shots) await p.screenshot({ path: `${shots}/studio-${w}.png`, fullPage: true });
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
  if (shots) await p.screenshot({ path: `${shots}/editor-${w}.png` });
  await p.click('#edF button[type=submit]');
  await p.waitForTimeout(300);
  check((await p.textContent('.studio table')).includes('Smoke Signal'), `${tag}: new screener listed`);
  await p.click('[data-act="viewers"][data-id="salt"]');
  check((await p.$$('[data-act="revoke"]')).length > 0, `${tag}: viewer log`);
  await p.click('[data-close]');

  // Back as the voter: approved title now plays
  await p.click('#meBtn'); await p.click('[data-act="logout"]');
  await p.click('[data-demo="rosa@screenguild.org"]');
  await p.click('.pos[data-open="kestrel"]');
  check((await p.textContent('.access .pill')).includes('Cleared'), `${tag}: approval grants access`);
  await ctx.close();
}
await b.close();
if (errors.length) { console.error('✗ ' + errors.join('\n✗ ')); process.exit(1); }
console.log('✓ Sidus smoke test passed (390px and 1280px)');
