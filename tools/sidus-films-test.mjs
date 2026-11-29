#!/usr/bin/env node
/* Sidus films test: the built site on PHP's own web server, with a throwaway database.
   A sales agent adds a film with every file and its proof, 11:11 asks for more proof, then approves it,
   and each kind of member gets exactly the access the rules give them, file by file.
   With S3_ENDPOINT set (for example a local S3 test server), the screener goes to Object Storage in parts. */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn, execSync } from 'node:child_process';
import { root, launch } from './pw.mjs';

execSync('node tools/build-sidus.mjs', { cwd: root, stdio: 'ignore' });
const data = fs.mkdtempSync(path.join(os.tmpdir(), 'sidus-films-')), PORT = 8767, BASE = `http://127.0.0.1:${PORT}`, TOKEN = 'films-setup-token-0123456789abcdef';
const S3 = process.env.S3_ENDPOINT ? JSON.stringify({ endpoint: process.env.S3_ENDPOINT, region: 'us-east-1', bucket: 'sidus-test', key: 'test', secret: 'test', path_style: true }) : '';
const php = spawn('php', ['-S', `127.0.0.1:${PORT}`, '-t', path.join(root, 'sidus/site'), path.join(root, 'sidus/site/index.php')], { env: { ...process.env, SIDUS_DATA: data, SIDUS_SETUP_TOKEN: TOKEN, PHP_CLI_SERVER_WORKERS: '4', ...(S3 ? { SIDUS_S3: S3 } : {}) }, stdio: 'ignore' });
await new Promise(r => setTimeout(r, 900));
const errors = [], check = (c, m) => { if (!c) errors.push(m); else if (process.env.VERBOSE) console.log('  ok', m); };
const pdf = name => ({ name, mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n% Sidus test\n') });
const png = name => ({ name, mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAFElEQVR4nGP8z8Dwn4GBgYGJAQoAHxcCAr7cJ3kAAAAASUVORK5CYII=', 'base64') });
const mp4 = { name: 'harbour-lights.mp4', mimeType: 'video/mp4', buffer: Buffer.concat([Buffer.from([0, 0, 0, 0x18]), Buffer.from('ftypisom'), Buffer.alloc(120000, 7)]) };
const b = await launch();
const shots = process.env.SHOTS;
try {
  const page = async () => { const ctx = await b.newContext({ viewport: { width: 1280, height: 900 } }); const p = await ctx.newPage(); p.on('pageerror', e => errors.push('JS error: ' + e.message)); p.on('console', m => { if (/Content Security Policy/i.test(m.text())) errors.push('CSP blocked: ' + m.text().slice(0, 160)); }); return p; };
  const login = async (p, email, pw) => { await p.goto(BASE + '/login'); await p.fill('[name=email]', email); await p.fill('[name=pw]', pw); await p.click('button.pri'); };
  const open = async (p, hash) => { await p.goto(BASE + '/' + hash); await p.reload(); await p.waitForTimeout(400); };
  const toastText = p => p.evaluate(() => { const t = [...document.querySelectorAll('.toast')].pop(); return t ? t.textContent : ''; });
  const apiGet = (p, u) => p.evaluate(async u => { const r = await fetch(u, { headers: { Range: 'bytes=0-99' } }); const t = r.headers.get('content-type') || ''; return { status: r.status, type: t, range: r.headers.get('content-range') || '', json: /json/.test(t) ? await r.json() : null }; }, u);
  const apiPost = (p, u, body, csrf = true) => p.evaluate(async ([u, body, csrf]) => { const r = await fetch(u, { method: 'POST', headers: { 'Content-Type': 'application/json', ...(csrf ? { 'X-CSRF': window.SIDUS_USER.csrf } : {}) }, body: JSON.stringify(body) }); return { status: r.status, json: await r.json().catch(() => null) }; }, [u, body, csrf]);

  // the 11:11 admin, and three members of different kinds
  const adm = await page();
  await adm.goto(BASE + '/');
  await adm.fill('[name=token]', TOKEN); await adm.fill('[name=name]', 'Dylan'); await adm.fill('[name=email]', 'team@1111.test'); await adm.fill('[name=pw]', 'admin-password-1'); await adm.fill('[name=pw2]', 'admin-password-1'); await adm.click('button.pri');
  const guest = await page();
  for (const [name, email, co, role] of [['Lena Sales', 'lena@harboursales.test', 'Harbour Sales', 'rights'], ['Ines Duarte', 'ines@duartecasting.test', 'Duarte Casting', 'casting'], ['Bo Buyer', 'bo@buyers.test', 'Buyers Ltd', 'buyer']]) {
    await guest.goto(BASE + '/request');
    await guest.fill('[name=name]', name); await guest.fill('[name=email]', email); await guest.fill('[name=company]', co); await guest.fill('[name=country]', 'Ireland'); await guest.check(`[name=role][value=${role}]`);
    await guest.fill('[name=pw]', 'member-password-1'); await guest.fill('[name=pw2]', 'member-password-1'); await guest.check('[name=terms]'); await guest.click('button.pri');
    await adm.goto(BASE + '/admin'); await adm.click(`.row:has-text("${name}") button[value=approve]`);
  }
  check((await adm.textContent('#storage')).includes(S3 ? 'Object Storage' : 'data folder'), 'admissions page shows where files are stored');

  // the sales agent adds a film with every file and its proof
  const sa = await page();
  await login(sa, 'lena@harboursales.test', 'member-password-1');
  await sa.waitForSelector('.studio');
  const bad = await apiPost(sa, '/api/titles/save', { title: { id: 'uapitest01', title: 'No proof', country: 'Ireland' }, keep: [] });
  check(bad.status === 422 && /exists/.test(bad.json.error), 'the server refuses a film without proof (' + bad.status + ')');
  check((await apiPost(sa, '/api/titles/save', { title: { id: 'uapitest02', title: 'X', country: 'Y' } }, false)).status === 403, 'the server refuses a change without its one-time token');
  await sa.click('[data-act="new"]');
  await sa.fill('#e-title', 'Harbour Lights'); await sa.fill('#e-orig', 'Soilse an Chuain'); await sa.fill('#e-country', 'Ireland'); await sa.fill('#e-lang', 'Irish, English');
  await sa.fill('#e-log', 'A ferry pilot keeps the last crossing to the islands running through one winter.');
  await sa.fill('#e-syn', 'Maeve has piloted the island ferry for thirty years.\n\nWhen the company announces the route will close, she decides to keep it running alone.');
  await sa.fill('#e-dir', 'Aoife Ní Bhriain, Tom Ward'); await sa.fill('#e-cby', 'Ana Casting, Rory Cast');
  await sa.fill('#e-castl', 'Maeve Doyle | Maeve, the pilot | Atlantic Talent\nPádraig Ó Sé | Her brother');
  await sa.setInputFiles('[data-up="screener"]', mp4);
  await sa.setInputFiles('[data-up="poster"]', png('poster.png'));
  await sa.setInputFiles('[data-up="art"]', png('key-art.png'));
  await sa.setInputFiles('[data-up="stills"]', [png('still-1.png'), png('still-2.png')]);
  await sa.setInputFiles('[data-up="press"]', pdf('press-kit.pdf'));
  await sa.setInputFiles('[data-up="release"]', pdf('press-release.pdf'));
  await sa.fill('#e-trailer', 'https://example.org/trailer'); await sa.fill('#e-pcon', 'Niamh PR, press@harboursales.test'); await sa.fill('#e-emb', '2030-01-15');
  await sa.fill('#e-links', 'https://www.example.org/harbour-lights');
  await sa.setInputFiles('[data-up="rights"]', pdf('sales-agreement.pdf'));
  await sa.selectOption('#e-basis', 'sales'); await sa.fill('#e-holder', 'Currach Pictures'); await sa.check('#e-decl');
  await sa.selectOption('#e-mode', 'roles'); for (const r of ['voter', 'casting']) { const c = await sa.$(`#e-roles input[value=${r}]`); if (r === 'casting') await c.check(); else await c.uncheck(); }
  await sa.waitForSelector('#f-stills li:nth-child(2)');
  await sa.click('#edF button[type=submit]');
  await sa.waitForSelector('#edF', { state: 'detached', timeout: 20000 }).catch(() => {});
  check((await toastText(sa)).includes('sent to 11:11'), 'the film is sent with its files (' + (await toastText(sa)) + ')');
  check((await sa.textContent('.studio table')).includes('Harbour Lights') && (await sa.textContent('.studio table')).includes('In review'), 'the film is in review in the Studio');
  const mine = (await apiGet(sa, '/api/titles')).json.titles.find(t => t.title === 'Harbour Lights');
  const U = mine.up;
  check(mine.status === 'review' && U.screener.length === 1 && U.stills.length === 2 && U.press.length === 1 && U.release.length === 1 && U.rights.length === 1 && mine.poster.startsWith('data:image/jpeg') && mine.img.startsWith('data:image/jpeg'), 'every file reached the server');
  check(mine.castList.length === 2 && mine.castList[0].agent === 'Atlantic Talent' && mine.castingBy === 'Ana Casting, Rory Cast' && mine.director === 'Aoife Ní Bhriain, Tom Ward' && mine.proof.byName === 'Lena Sales', 'cast, directors, casting directors and proof are stored');
  check((await apiGet(sa, '/api/files/' + U.rights[0].k)).status === 206, 'the sales agent opens their own proof');
  const tid = mine.id;

  // other members cannot see a film in review, nor its files
  const cd = await page(); await login(cd, 'ines@duartecasting.test', 'member-password-1'); await cd.waitForSelector('.bill, .page, .studio', { timeout: 8000 }).catch(() => {});
  check(!(await apiGet(cd, '/api/titles')).json.titles.some(t => t.id === tid), 'a film in review is hidden from members');
  check((await apiGet(cd, '/api/files/' + U.stills[0].k)).status === 403, 'its files are refused while in review');
  check((await apiPost(cd, '/api/titles/save', { title: { id: 'ucasting01', title: 'Mine', country: 'Spain' } })).status === 403, 'only sales agents add films');
  check((await apiPost(cd, '/api/titles/decide', { id: tid, do: 'approve' })).status === 403, 'only 11:11 approves');

  // 11:11 reviews: the proof is there; asks for more
  await open(adm, '#admin'); await adm.waitForSelector('#filmQ .req.film', { timeout: 8000 });
  const pr = await adm.textContent('#filmQ .proof');
  check(pr.includes('example.org') && pr.includes('sales-agreement.pdf') && pr.includes('Currach Pictures') && (await adm.textContent('#filmQ')).includes('Confirmed by Lena Sales'), '11:11 sees the proof');
  if (shots) await adm.screenshot({ path: shots + '/srv-queue.png', fullPage: true });
  await adm.click('#filmQ [data-act="askproof"]'); await adm.fill('#ap-note', 'Please add the certificate of nationality.'); await adm.click('#apF button[type=submit]');
  await adm.waitForSelector('#proofQ', { timeout: 8000 }).catch(() => {});
  check((await adm.textContent('#proofQ')).includes('certificate of nationality'), '11:11 asks for more proof');

  // the sales agent adds it and sends the film back
  await open(sa, '#studio'); await sa.waitForSelector('#askQ', { timeout: 8000 }).catch(() => {});
  check((await sa.textContent('#askQ')).includes('certificate of nationality'), 'the sales agent sees the request');
  await sa.click('#askQ [data-act="edit"]');
  check((await sa.$$('#f-stills li')).length === 2 && (await sa.$$('#f-rights li')).length === 1, 'the form shows the files already on the server');
  await sa.setInputFiles('[data-up="exist"]', pdf('certificate-of-nationality.pdf'));
  await sa.click('[data-rmf="stills|1"]');
  await sa.click('#edF button[type=submit]');
  await sa.waitForSelector('#edF', { state: 'detached', timeout: 20000 }).catch(() => {});
  check((await toastText(sa)).includes('sent back to 11:11'), 'the film goes back to 11:11');
  const again = (await apiGet(sa, '/api/titles')).json.titles.find(t => t.id === tid);
  check(again.status === 'review' && again.up.exist.length === 1 && again.up.stills.length === 1, 'the new proof is stored and the removed still is gone');
  check((await apiGet(sa, '/api/files/' + U.stills[1].k)).status === 404, 'a removed file is deleted from the server');

  // 11:11 approves
  await open(adm, '#admin'); await adm.waitForSelector('#filmQ .req.film', { timeout: 8000 });
  await adm.click('#filmQ [data-act="film-ok"]');
  await adm.waitForTimeout(600);
  check((await toastText(adm)).includes('is now online'), '11:11 approves the film');

  // the casting director, who it was opened to, gets the film and its press pack, not the proof
  await open(cd, '#films'); await cd.waitForSelector(`.thumb[data-open="${tid}"]`, { timeout: 8000 }).catch(() => {});
  check(!!(await cd.$(`.thumb[data-open="${tid}"]`)), 'the approved film is listed for the casting director');
  const seen = (await apiGet(cd, '/api/titles')).json.titles.find(t => t.id === tid);
  check(seen.canWatch && !seen.proof && !seen.up.rights && seen.up.exist === undefined && seen.access.invites.length === 0, 'members never receive the proof or the invite list');
  check((await apiGet(cd, '/api/files/' + U.rights[0].k)).status === 403, 'proof documents stay private after approval');
  const st = await apiGet(cd, '/api/files/' + U.stills[0].k);
  check(st.status === 206 && st.type === 'image/png', 'stills are served to members who may watch');
  const sc = await apiGet(cd, '/api/files/' + U.screener[0].k);
  check(S3 ? sc.status === 200 || sc.status === 206 : sc.status === 206 && /bytes 0-99\//.test(sc.range) && sc.type === 'video/mp4', 'the screener streams in ranges (' + sc.status + ' ' + sc.range + ')');
  await cd.click(`.thumb[data-open="${tid}"]`);
  check(!!(await cd.$('.side img.poster')) && (await cd.textContent('.syn')).includes('thirty years') && (await cd.textContent('#sec-credits')).includes('Directors') && (await cd.textContent('#sec-credits')).includes('Rory Cast'), 'the film page shows the poster, synopsis, directors and casting directors');
  check((await cd.textContent('#sec-cast')).includes('Maeve, the pilot · Atlantic Talent'), 'the cast shows roles and agents');
  const pp = await cd.textContent('#sec-press');
  check(pp.includes('Embargo') && pp.includes('Press release (PDF)') && pp.includes('Download the poster') && pp.includes('Watch the trailer') && pp.includes('Niamh PR') && (await cd.$$('#sec-press .still img')).length === 1, 'the press pack is complete');
  if (shots) await cd.screenshot({ path: shots + '/srv-film.png', fullPage: true });
  await cd.click('.m-art [data-play]'); if (await cd.$('#termsOk')) await cd.click('#termsOk');
  await cd.waitForSelector('.player video', { timeout: 8000 }).catch(() => {});
  check(((await cd.getAttribute('.player video', 'src')) || '').includes('/api/files/' + U.screener[0].k), 'the player streams the screener from the server');
  await cd.keyboard.press('Escape');

  // a buyer it was not opened to sees it listed, but on request only
  const by = await page(); await login(by, 'bo@buyers.test', 'member-password-1'); await by.waitForTimeout(600);
  const bt = (await apiGet(by, '/api/titles')).json.titles.find(t => t.id === tid);
  check(bt && bt.canWatch === false && (await apiGet(by, '/api/files/' + U.screener[0].k)).status === 403 && (await apiGet(by, '/api/files/' + U.stills[0].k)).status === 403, 'a member it was not opened to cannot watch or download');

  // pausing withdraws access at once; deleting removes every file
  await open(sa, '#studio'); await sa.waitForSelector('.studio table');
  await sa.click(`[data-act="pause"][data-id="${tid}"]`); await sa.waitForTimeout(500);
  check((await apiGet(cd, '/api/files/' + U.screener[0].k)).status === 403, 'a paused film can no longer be watched');
  const del = await apiPost(sa, '/api/titles/state', { id: tid, do: 'delete' });
  check(del.status === 200 && (await apiGet(sa, '/api/files/' + U.press[0].k)).status === 404, 'deleting a film removes its files');

  // a file that is not what it claims is refused
  const fake = await sa.evaluate(async () => { const fd = new FormData(); fd.append('title', 'ufaketest01'); fd.append('cat', 'press'); fd.append('file', new Blob(['<html><script>alert(1)</script>'], { type: 'application/pdf' }), 'evil.pdf'); const r = await fetch('/api/files', { method: 'POST', headers: { 'X-CSRF': window.SIDUS_USER.csrf }, body: fd }); return r.status; });
  check(fake === 415, 'a file pretending to be a PDF is refused (' + fake + ')');

  // the activity log keeps the story
  await adm.goto(BASE + '/admin');
  const log = await adm.textContent('#storage + .panel, .adm');
  check(/sent a new film for approval: Harbour Lights/.test(log) && /asked for more proof on Harbour Lights/.test(log) && /approved the film Harbour Lights/.test(log), 'the activity log records the film decisions');
} finally {
  await b.close(); php.kill();
}
if (errors.length) { console.error('✗ ' + errors.join('\n✗ ')); process.exit(1); }
console.log('✓ Sidus films test passed (upload, proof, review, approval, access rules' + (S3 ? ', Object Storage' : '') + ')');
