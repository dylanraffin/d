#!/usr/bin/env node
/* Sidus server test: runs the built site (sidus/site) on PHP's own web server with a throwaway database and checks
   the gate end to end: nothing visible signed out, setup, request access, pending and wrong-password log-ins,
   admissions, the app for an approved member, log out, lockout, CSRF.
   Apache rules in .htaccess are not exercised here: check those on the real host after deploying. */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn, execSync } from 'node:child_process';
import { root, launch } from './pw.mjs';

execSync('node tools/build-sidus.mjs', { cwd: root, stdio: 'ignore' });
const data = fs.mkdtempSync(path.join(os.tmpdir(), 'sidus-data-')), PORT = 8765, URL = `http://127.0.0.1:${PORT}`, TOKEN = 'test-setup-token-0123456789abcdef';
const php = spawn('php', ['-S', `127.0.0.1:${PORT}`, '-t', path.join(root, 'sidus/site'), path.join(root, 'sidus/site/index.php')], { env: { ...process.env, SIDUS_DATA: data, SIDUS_SETUP_TOKEN: TOKEN }, stdio: 'ignore' });
await new Promise(r => setTimeout(r, 900));
const errors = [], check = (c, m) => { if (!c) errors.push(m); };
const b = await launch();
try {
  const ctx = await b.newContext({ viewport: { width: 1280, height: 860 } });
  const outside = new Set(); ctx.on('request', r => { const h = r.url().split('/')[2]; if (h !== `127.0.0.1:${PORT}` && !r.url().startsWith('data:') && !r.url().startsWith('blob:')) outside.add(h); });
  const p = await ctx.newPage();
  p.on('pageerror', e => errors.push('JS error: ' + e.message));
  p.on('console', m => { if (/Content Security Policy/i.test(m.text()) && !/fonts\.g/.test(m.text())) errors.push('CSP blocked: ' + m.text().slice(0, 140)); });
  const text = async sel => ((await p.textContent(sel).catch(() => '')) || '');

  // No admin yet: the front door sends the owner to setup; a wrong code is refused
  await p.goto(URL + '/');
  check(p.url().endsWith('/setup'), 'first visit goes to setup');
  await p.fill('[name=token]', 'wrong-code-wrong-code-wrong'); await p.fill('[name=name]', 'Dylan'); await p.fill('[name=email]', 'team@1111.test'); await p.fill('[name=pw]', 'admin-password-1'); await p.fill('[name=pw2]', 'admin-password-1');
  await p.click('button.pri');
  check((await text('.err')).includes('setup code'), 'wrong setup code refused');
  await p.fill('[name=token]', TOKEN); await p.fill('[name=pw]', 'admin-password-1'); await p.fill('[name=pw2]', 'admin-password-1');
  await p.click('button.pri');
  check(p.url().endsWith('/admin') && (await text('h1')).includes('Access requests'), 'setup creates the admin and opens admissions');
  await p.goto(URL + '/setup');
  check(!p.url().endsWith('/setup'), 'setup closes once an admin exists');
  await p.goto(URL + '/admin'); await p.click('.top form button');

  // Signed out: nothing of the app is reachable
  const r0 = await p.goto(URL + '/');
  const html0 = await p.content(), h = r0.headers();
  check((await text('h1')).includes('Actors from everywhere') && !!(await p.$('a[href="/request"]')) && !!(await p.$('a[href="/login"]')), 'front door shows Request access and Log in');
  check(await p.evaluate(() => getComputedStyle(document.body).backgroundColor === 'rgb(11, 11, 12)' && document.documentElement.scrollWidth <= innerWidth), 'front door uses the gallery look and fits the screen');
  check(await p.evaluate(() => { const l = document.querySelector('a[href="/request"]'), r = l.getBoundingClientRect(); return document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2) === l; }), 'Request access button is on top and clickable');
  check(!html0.includes('The Salt Year') && !html0.includes('<script'), 'signed out: no film data and no script in the page');
  check(/default-src 'none'/.test(h['content-security-policy'] || '') && h['x-frame-options'] === 'DENY' && h['x-content-type-options'] === 'nosniff', 'security headers on the gate');
  for (const u of ['/app.html', '/config.php', '/config.sample.php', '/data/sidus.sqlite', '/index.php', '/admin']) { await p.goto(URL + u); check(!(await p.content()).includes('The Salt Year') && !(await p.content()).includes('SQLite format'), `signed out: ${u} gives nothing away`); }

  // Request access
  await p.goto(URL + '/request');
  await p.fill('[name=name]', 'Ines Duarte'); await p.fill('[name=email]', 'ines@duartecasting.test'); await p.fill('[name=company]', 'Duarte Casting'); await p.check('[name=role][value=casting]'); await p.fill('[name=country]', 'Portugal'); await p.fill('[name=note]', '<b>Casting</b> a series in Porto.');
  await p.fill('[name=pw]', 'short'); await p.fill('[name=pw2]', 'short'); await p.check('[name=terms]');
  await p.evaluate(() => document.querySelector('[name=pw]').removeAttribute('minlength'));
  await p.click('button.pri');
  check((await text('.err')).includes('at least 10'), 'short password refused by the server');
  await p.fill('[name=pw]', 'ines-password-1'); await p.fill('[name=pw2]', 'ines-password-1'); await p.check('[name=terms]');
  await p.click('button.pri');
  check((await text('h1')).includes('Request received'), 'request received');
  await p.goto(URL + '/request');
  check((await p.$$('.kinds .kind')).length === 9 && (await text('.kinds')).includes('Sales agent') && (await text('.kinds')).includes('Add films'), 'request page lists the nine kinds of account with what each can do');

  // Log in before approval: right password says "being reviewed", wrong password says nothing useful
  const login = async (email, pw) => { await p.goto(URL + '/login'); await p.fill('[name=email]', email); await p.fill('[name=pw]', pw); await p.click('button.pri'); };
  await login('ines@duartecasting.test', 'ines-password-1');
  check((await text('.err')).includes('still being reviewed'), 'pending member cannot log in');
  await login('ines@duartecasting.test', 'not-the-password');
  const wrong = await text('.err');
  await login('nobody@nowhere.test', 'not-the-password');
  check(wrong.includes('do not match') && (await text('.err')) === wrong, 'wrong password and unknown email get the same answer');

  // Admissions
  await login('team@1111.test', 'admin-password-1');
  check((await text('.adm')).includes('Ines Duarte') && !(await p.$('.adm b b')), 'admin sees the request, with its text escaped');
  check(await p.evaluate(() => getComputedStyle(document.body).backgroundColor === 'rgb(245, 245, 247)' && getComputedStyle(document.querySelector('.panel')).borderRadius === '28px'), 'admissions page uses the light back-office look');
  await p.click('.row:has-text("Ines Duarte") button[value=approve]');
  check((await text('.ok')).includes('approved'), 'admin approves');
  await p.click('.top form button');

  // Approved member: the app, with their identity
  await login('ines@duartecasting.test', 'ines-password-1');
  await p.waitForSelector('.bill', { timeout: 8000 }).catch(() => {});
  check((await text('.bill h1')) === 'The Salt Year', 'approved member gets the app');
  check(await p.evaluate(() => window.SIDUS_USER && window.SIDUS_USER.email === 'ines@duartecasting.test' && window.SIDUS_USER.role === 'casting'), 'app knows who is signed in');
  check(!(await p.$('.who')) && !!(await p.$('[data-go="talent"]')), 'no demo profile picker on the server');
  check(await p.evaluate(() => getComputedStyle(document.body).backgroundColor === 'rgb(11, 11, 12)' && !document.querySelector('.rail')), 'member side uses the gallery look');
  await p.click('.bill [data-open="salt"]'); await p.click('.m-art [data-play]'); await p.waitForTimeout(800);
  check((await text('.wm')).includes('Ines Duarte'), 'watermark carries the signed-in member');
  await p.keyboard.press('Escape');
  await p.goto(URL + '/admin');
  check(!(await text('h1')).includes('Access requests'), 'member cannot open admissions');
  await p.goto(URL + '/');
  await p.click('#meBtn'); await p.click('#menu form button');
  check(p.url().endsWith('/login'), 'log out from the app');
  await p.goto(URL + '/');
  check(!(await p.content()).includes('The Salt Year'), 'after log out the app is gone');

  // Suspended members lose access at once
  await login('ines@duartecasting.test', 'ines-password-1');
  const ctx2 = await b.newContext(); const a = await ctx2.newPage();
  await a.goto(URL + '/login'); await a.fill('[name=email]', 'team@1111.test'); await a.fill('[name=pw]', 'admin-password-1'); await a.click('button.pri');
  // the 11:11 team changes a member's kind of account; nobody can be made an admin this way
  await a.selectOption('.row:has-text("Ines Duarte") select[name=role]', 'pr');
  await a.click('.row:has-text("Ines Duarte") button[value=role]');
  check((await a.textContent('.ok')).includes('Publicist') && (await a.textContent('#k-pr + .row')).includes('Ines Duarte'), 'admin changes a kind of account, and members are grouped by kind');
  await p.goto(URL + '/'); await p.waitForSelector('.studio', { timeout: 8000 }).catch(() => {});
  check(await p.evaluate(() => window.SIDUS_USER && window.SIDUS_USER.role === 'pr' && !!document.querySelector('.studio') && document.body.classList.contains('desk')), 'the member gets the space of their new kind at once');
  const tok = await a.getAttribute('.row:has-text("Ines Duarte") input[name=csrf]', 'value');
  await ctx2.request.post(URL + '/admin', { form: { csrf: tok, email: 'ines@duartecasting.test', do: 'role', role: 'admin' } });
  await a.goto(URL + '/admin');
  check((await a.inputValue('.row:has-text("Ines Duarte") select[name=role]')) === 'pr', 'a member cannot be turned into an admin');
  await a.click('.row:has-text("Ines Duarte") button[value=suspend]');
  await p.goto(URL + '/');
  check(!(await p.content()).includes('The Salt Year'), 'suspended member is signed out at once');
  await ctx2.close();

  // Privacy and hardening
  check(outside.size === 0, 'no request leaves the site (found: ' + [...outside].join(', ') + ')');
  const font = await ctx.request.get(URL + '/fonts/inter-latin-wght-normal.woff2');
  check(font.status() === 200 && font.headers()['content-type'] === 'font/woff2' && (await font.body()).length > 40000, 'the site serves its own fonts');
  for (const f of ['bodoni-moda-latin-opsz-normal.woff2', 'playfair-display-vietnamese-wght-normal.woff2']) check((await ctx.request.get(URL + '/fonts/' + f)).status() === 200, 'font file served: ' + f);
  check((await ctx.request.get(URL + '/fonts/../config.php')).headers()['content-type'] !== 'font/woff2', 'the font route serves fonts only');
  check((await ctx.request.fetch(URL + '/', { method: 'DELETE' })).status() === 405, 'unexpected methods are refused');

  // CSRF and lockout
  const res = await ctx.request.post(URL + '/login', { form: { email: 'team@1111.test', pw: 'admin-password-1' } });
  check(res.status() === 403, 'a form without its token is refused');
  for (let i = 0; i < 6; i++) await login('lock@out.test', 'guess-' + i);
  check((await text('.err')).includes('Too many attempts'), 'repeated wrong passwords lock the address out');
  const c3 = await b.newContext(); const a3 = await c3.newPage();
  await a3.goto(URL + '/login'); await a3.fill('[name=email]', 'team@1111.test'); await a3.fill('[name=pw]', 'admin-password-1'); await a3.click('button.pri');
  const logTxt = (await a3.textContent('.adm')) || '';
  check(logTxt.includes('failed sign-in') && logTxt.includes('locked out'), 'failed sign-ins and lockouts appear in the activity log');
  await c3.close();
  await ctx.close();
} finally {
  await b.close(); php.kill();
}
if (errors.length) { console.error('✗ ' + errors.join('\n✗ ')); process.exit(1); }
console.log('✓ Sidus server test passed (gate, admissions, member app, lockout)');
