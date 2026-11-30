#!/usr/bin/env node
/* Sidus films test: the built site on PHP's own web server, with a throwaway database.
   A sales agent adds a film with every file and its proof, 11:11 asks for more proof, then approves it,
   and each kind of member gets exactly the access the rules give them, file by file.
   Also checks the fixes from the security review: email confirmation, films owned by the agent who added them,
   approved films going back to 11:11 when changed, plays counted and limited on the server, withdrawal, pictures by address.
   With S3_ENDPOINT set (for example a local S3 test server), the screener goes to Object Storage in parts. */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn, execSync, execFileSync } from 'node:child_process';
import zlib from 'node:zlib';
import { root, launch } from './pw.mjs';

execSync('node tools/build-sidus.mjs', { cwd: root, stdio: 'ignore' });
const data = fs.mkdtempSync(path.join(os.tmpdir(), 'sidus-films-')), PORT = 8767, BASE = `http://127.0.0.1:${PORT}`, TOKEN = 'films-setup-token-0123456789abcdef';
const S3 = process.env.S3_ENDPOINT ? JSON.stringify({ endpoint: process.env.S3_ENDPOINT, region: 'us-east-1', bucket: 'sidus-test', key: 'test', secret: 'test', path_style: true }) : '';
const MAIL = path.join(data, 'mail.log');
const php = spawn('php', ['-d', `sendmail_path=cat >> ${MAIL}`, '-S', `127.0.0.1:${PORT}`, '-t', path.join(root, 'sidus/site'), path.join(root, 'sidus/site/index.php')], { env: { ...process.env, SIDUS_DATA: data, SIDUS_SETUP_TOKEN: TOKEN, PHP_CLI_SERVER_WORKERS: '4', SIDUS_MAIL_FROM: 'no-reply@sidus.test', SIDUS_SITE_URL: BASE, ...(S3 ? { SIDUS_S3: S3 } : {}) }, stdio: 'ignore' });
await new Promise(r => setTimeout(r, 900));
/* a fresh local S3 test server has no bucket: create it, and let browsers upload parts and read their ETag */
if (process.env.S3_ENDPOINT) {
  await fetch(process.env.S3_ENDPOINT + '/sidus-test', { method: 'PUT' }).catch(() => {});
  await fetch(process.env.S3_ENDPOINT + '/sidus-test?cors', { method: 'PUT', headers: { 'Content-Type': 'application/xml' }, body: '<CORSConfiguration><CORSRule><AllowedOrigin>*</AllowedOrigin><AllowedMethod>PUT</AllowedMethod><AllowedMethod>GET</AllowedMethod><AllowedMethod>HEAD</AllowedMethod><AllowedHeader>*</AllowedHeader><ExposeHeader>ETag</ExposeHeader></CORSRule></CORSConfiguration>' }).catch(() => {});
}
const sql = q => execFileSync('php', ['-r', `$p = new PDO('sqlite:${data}/sidus.sqlite'); $p->exec(${JSON.stringify(q)});`]);
const mailLink = email => { const m = fs.existsSync(MAIL) ? fs.readFileSync(MAIL, 'utf8').split(/(?=^To: )/m).filter(x => x.startsWith('To: ' + email)).pop() || '' : ''; return (m.match(/\/verify\?t=[a-f0-9]{40}/) || [''])[0]; };
const errors = [], check = (c, m) => { if (!c) errors.push(m); else if (process.env.VERBOSE) console.log('  ok', m); };
const pdf = name => ({ name, mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n% Sidus test\n') });
const png = name => ({ name, mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAFElEQVR4nGP8z8Dwn4GBgYGJAQoAHxcCAr7cJ3kAAAAASUVORK5CYII=', 'base64') });
/* a real PNG of any size, plain black: small on disk, decodable by browsers and by PHP */
const hdPng = (name, w, h) => { const zl = zlib, crc = b => zl.crc32(b) >>> 0, chunk = (t, d) => { const l = Buffer.alloc(4); l.writeUInt32BE(d.length); const td = Buffer.concat([Buffer.from(t), d]), c = Buffer.alloc(4); c.writeUInt32BE(crc(td)); return Buffer.concat([l, td, c]); }; const ih = Buffer.alloc(13); ih.writeUInt32BE(w, 0); ih.writeUInt32BE(h, 4); ih[8] = 8; ih[9] = 2; return { name, mimeType: 'image/png', buffer: Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ih), chunk('IDAT', zl.deflateSync(Buffer.alloc(h * (1 + w * 3)))), chunk('IEND', Buffer.alloc(0))]) }; };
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
  let firstApproval = true;
  for (const [name, email, co, role] of [['Lena Sales', 'lena@harboursales.test', 'Harbour Sales', 'rights'], ['Ines Duarte', 'ines@duartecasting.test', 'Duarte Casting', 'casting'], ['Bo Buyer', 'bo@buyers.test', 'Buyers Ltd', 'buyer'], ['Lars Copy', 'lars@copycat.test', 'harbour sales', 'rights']]) {
    await guest.goto(BASE + '/request');
    await guest.fill('[name=name]', name); await guest.fill('[name=email]', email); await guest.fill('[name=company]', co); await guest.fill('[name=country]', 'Ireland'); await guest.check(`[name=role][value=${role}]`);
    await guest.fill('[name=pw]', 'member-password-1'); await guest.fill('[name=pw2]', 'member-password-1'); await guest.check('[name=terms]'); await guest.click('button.pri');
    if (firstApproval) {
      check((await guest.textContent('h1')).includes('Request received') && (await guest.textContent('.card')).includes('Check your inbox'), 'applicants are asked to confirm their email');
      await adm.goto(BASE + '/admin'); check((await adm.textContent(`.row:has-text("${name}")`)).includes('Email not confirmed'), 'admissions shows the email is not confirmed');
      await adm.click(`.row:has-text("${name}") button[value=approve]`);
      check((await adm.textContent('.ok')).includes('has not confirmed'), 'an unconfirmed applicant cannot be approved');
      firstApproval = false;
    }
    const link = mailLink(email); check(!!link, 'a confirmation link was emailed to ' + email);
    await guest.goto(BASE + link); check((await guest.textContent('h1')).includes('Email confirmed'), 'the link confirms the email');
    await guest.goto(BASE + link); check((await guest.textContent('h1')).includes('does not work'), 'a confirmation link works once');
    await adm.goto(BASE + '/admin'); await adm.click(`.row:has-text("${name}") button[value=approve]`);
  }
  check((await adm.textContent('#storage')).includes(S3 ? 'Object Storage' : 'data folder'), 'admissions page shows where files are stored');
  // a second application with an address that is already a member changes nothing
  await guest.goto(BASE + '/request'); await guest.fill('[name=name]', 'Fake Ines'); await guest.fill('[name=email]', 'ines@duartecasting.test'); await guest.fill('[name=company]', 'X'); await guest.fill('[name=country]', 'X'); await guest.check('[name=role][value=rights]'); await guest.fill('[name=pw]', 'attacker-password-1'); await guest.fill('[name=pw2]', 'attacker-password-1'); await guest.check('[name=terms]'); await guest.click('button.pri');
  await login(guest, 'ines@duartecasting.test', 'attacker-password-1'); check((await guest.textContent('.err').catch(() => '')).includes('do not match'), 'applying again with a member address does not change their password');
  // no session file is created for calls without a session
  const sess = () => fs.readdirSync(path.join(data, 'sessions')).length, s0 = sess();
  for (let i = 0; i < 5; i++) await fetch(BASE + '/api/titles');
  check(sess() === s0 && (await fetch(BASE + '/api/titles')).status === 401, 'anonymous API calls get 401 and leave no session file');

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
  await sa.setInputFiles('[data-up="poster"]', hdPng('small-poster.png', 600, 900));
  await sa.waitForTimeout(300);
  check((await toastText(sa)).includes('1000 × 1500') && (await sa.$$('#f-poster li')).length === 0, 'a poster that is not HD is refused in the form');
  await sa.setInputFiles('[data-up="poster"]', hdPng('poster.png', 2000, 3000));
  await sa.setInputFiles('[data-up="art"]', hdPng('key-art.png', 3840, 2160));
  await sa.setInputFiles('[data-up="stills"]', [hdPng('still-1.png', 1920, 1080), hdPng('still-2.png', 2048, 858)]);
  await sa.waitForSelector('#f-art li'); await sa.waitForSelector('#f-poster li');
  check((await sa.textContent('#f-art')).includes('3840 × 2160'), 'the form shows the resolution of each picture');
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
  check(mine.status === 'review' && U.screener.length === 1 && U.stills.length === 2 && U.press.length === 1 && U.release.length === 1 && U.rights.length === 1 && mine.poster.startsWith('/api/art/') && mine.img.startsWith('/api/art/'), 'every file reached the server');
  check(mine.castList.length === 2 && mine.castList[0].agent === 'Atlantic Talent' && mine.castingBy === 'Ana Casting, Rory Cast' && mine.director === 'Aoife Ní Bhriain, Tom Ward' && mine.proof.byName === 'Lena Sales', 'cast, directors, casting directors and proof are stored');
  check((await apiGet(sa, '/api/files/' + U.rights[0].k)).status === 206, 'the sales agent opens their own proof');
  const tid = mine.id;
  check(mine.img.startsWith('/api/art/' + tid + '/img?v=') && mine.poster.startsWith('/api/art/'), 'pictures are sent as addresses, not inside the film list');
  const art = await apiGet(sa, mine.img); check(art.status === 200 && art.type === 'image/jpeg', 'the key art is served at its address');
  const rd = await sa.evaluate(async u => (await fetch(u)).headers.get('content-disposition'), '/api/files/' + U.rights[0].k);
  check(/^attachment/.test(rd || ''), 'proof documents download rather than open in the browser');
  const cp = await page(); await login(cp, 'lars@copycat.test', 'member-password-1'); await cp.waitForTimeout(500);
  const cps = (await apiGet(cp, '/api/titles')).json.titles.find(t => t.id === tid);
  check(!cps && (await apiGet(cp, '/api/files/' + U.rights[0].k)).status === 403 && (await apiPost(cp, '/api/titles/state', { id: tid, do: 'delete' })).status === 403, 'another sales agent with the same company name cannot see, open or change the film');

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
  const th = await apiGet(cd, '/api/files/' + U.stills[0].k + '?w=1280');
  check(th.status === 200 && th.type === 'image/jpeg', 'pages get a lighter copy of HD stills');
  check(U.art.length === 1 && U.poster.length === 1 && (await apiGet(cd, '/api/files/' + U.poster[0].k)).type === 'image/png', 'the HD cover and poster originals are kept and served');
  const dl = await cd.evaluate(async u => (await fetch(u)).headers.get('content-disposition'), '/api/files/' + U.poster[0].k + '?dl=1');
  check(/^attachment/.test(dl || ''), 'press can download the HD poster as a file');
  check((await apiGet(cd, '/api/files/' + U.screener[0].k)).status === 403, 'the screener cannot be fetched without starting a play');
  const pl = await apiPost(cd, '/api/titles/play', { id: tid, accept: true });
  check(pl.status === 200 && pl.json.plays === 1 && /\?p=\d{10}\.[a-f0-9]{32}$/.test(pl.json.src), 'a play is counted and gives a signed address');
  const sc = await apiGet(cd, pl.json.src);
  check(S3 ? sc.status === 200 || sc.status === 206 : sc.status === 206 && /bytes 0-99\//.test(sc.range) && sc.type === 'video/mp4', 'the screener streams in ranges (' + sc.status + ' ' + sc.range + ')');
  await cd.click(`.thumb[data-open="${tid}"]`);
  check(!!(await cd.$('.side img.poster')) && (await cd.textContent('.syn')).includes('thirty years') && (await cd.textContent('#sec-credits')).includes('Directors') && (await cd.textContent('#sec-credits')).includes('Rory Cast'), 'the film page shows the poster, synopsis, directors and casting directors');
  check((await cd.textContent('#sec-cast')).includes('Maeve, the pilot · Atlantic Talent'), 'the cast shows roles and agents');
  const pp = await cd.textContent('#sec-press');
  check(pp.includes('Embargo') && pp.includes('Press release (PDF)') && pp.includes('Download the poster') && pp.includes('Watch the trailer') && pp.includes('Niamh PR') && (await cd.$$('#sec-press .still img')).length === 1, 'the press pack is complete');
  if (shots) await cd.screenshot({ path: shots + '/srv-film.png', fullPage: true });
  await cd.click('.m-art [data-play]'); if (await cd.$('#termsOk')) await cd.click('#termsOk');
  await cd.waitForSelector('.player video', { timeout: 8000 }).catch(() => {});
  check(((await cd.getAttribute('.player video', 'src')) || '').includes('/api/files/' + U.screener[0].k + '?p='), 'the player streams the screener through a counted play');
  await cd.keyboard.press('Escape'); await cd.waitForTimeout(300);
  check((await apiPost(cd, '/api/titles/play', { id: tid, accept: true })).json.plays === 1, 'coming back within 12 hours continues the same viewing');
  sql(`UPDATE views SET started = started - 50000, plays = 3 WHERE title_id = '${tid}'`);
  const over = await apiPost(cd, '/api/titles/play', { id: tid, accept: true });
  check(over.status === 403 && /as many times/.test(over.json.error), 'the play limit is enforced by the server');
  sql(`UPDATE views SET plays = 1 WHERE title_id = '${tid}'`);
  // the sales agent sees the viewer, withdraws access, then restores it
  const vw = await apiGet(sa, '/api/titles/viewers?id=' + tid);
  check(vw.status === 200 && vw.json.viewers.some(v => v.name === 'Ines Duarte' && v.plays === 1), 'the sales agent sees who watched');
  await apiPost(sa, '/api/titles/revoke', { id: tid, email: 'ines@duartecasting.test' });
  const rv = await apiPost(cd, '/api/titles/play', { id: tid, accept: true });
  check(rv.status === 403 && /withdrew/.test(rv.json.error) && (await apiGet(cd, pl.json.src)).status === 403, 'withdrawn access stops new plays and the open address');
  await apiPost(sa, '/api/titles/revoke', { id: tid, email: 'ines@duartecasting.test' });
  check((await apiPost(cd, '/api/titles/play', { id: tid, accept: true })).status === 200, 'restored access works again');
  check((await apiGet(cd, '/api/titles/viewers?id=' + tid)).status === 403, 'only the sales agent sees the viewers');

  // a buyer it was not opened to sees it listed, but on request only
  const by = await page(); await login(by, 'bo@buyers.test', 'member-password-1'); await by.waitForTimeout(600);
  const bt = (await apiGet(by, '/api/titles')).json.titles.find(t => t.id === tid);
  check(bt && bt.canWatch === false && (await apiGet(by, '/api/files/' + U.screener[0].k)).status === 403 && (await apiGet(by, '/api/files/' + U.stills[0].k)).status === 403, 'a member it was not opened to cannot watch or download');

  // changing what 11:11 checked sends the film back; adding a festival does not
  const live = (await apiGet(sa, '/api/titles')).json.titles.find(t => t.id === tid), keepAll = Object.values(live.up).flat().map(f => f.k);
  const small = await apiPost(sa, '/api/titles/save', { title: { ...live, fests: [['Galway Film Fleadh', 'Competition', '2026', 'Selected']], proof: { ...live.proof, declared: true } }, keep: keepAll });
  check(small.status === 200 && small.json.title.status === 'live', 'adding a festival keeps the film online');
  const big = await apiPost(sa, '/api/titles/save', { title: { ...live, castList: [{ name: 'Someone Else', role: '', agent: '' }], proof: { ...live.proof, declared: true } }, keep: keepAll });
  check(big.status === 200 && big.json.title.status === 'review' && big.json.title.changed.includes('cast'), 'changing the cast of an approved film sends it back to 11:11');
  check(!(await apiGet(cd, '/api/titles')).json.titles.some(t => t.id === tid), 'the changed film leaves Sidus until approved again');
  const noProof = await apiPost(sa, '/api/titles/save', { title: { ...live, proof: { links: [], basis: '', holder: '', declared: false } }, keep: keepAll.filter(k => !live.up.rights.some(f => f.k === k)) });
  check(noProof.status === 422, 'proof cannot be removed from a film');
  await open(adm, '#admin'); await adm.waitForSelector('#filmQ .req.film', { timeout: 8000 });
  check((await adm.textContent('#filmQ')).includes('Changed after approval: cast'), '11:11 sees what changed');
  await adm.click('#filmQ [data-act="film-ok"]'); await adm.waitForTimeout(500);

  // pausing withdraws access at once; deleting removes every file
  await open(sa, '#studio'); await sa.waitForSelector('.studio table');
  await sa.click(`[data-act="pause"][data-id="${tid}"]`); await sa.waitForTimeout(500);
  const pl2 = await apiPost(cd, '/api/titles/play', { id: tid, accept: true });
  check(pl2.status === 403, 'a paused film can no longer be started');
  const del = await apiPost(sa, '/api/titles/state', { id: tid, do: 'delete' });
  check(del.status === 200 && (await apiGet(sa, '/api/files/' + U.press[0].k)).status === 404, 'deleting a film removes its files');

  // uploads are limited per heading and for films that were never saved
  const up = (id, cat, n) => sa.evaluate(async ([id, cat, n]) => { const fd = new FormData(); fd.append('title', id); fd.append('cat', cat); fd.append('file', new Blob(['%PDF-1.4 x'], { type: 'application/pdf' }), n + '.pdf'); return (await fetch('/api/files', { method: 'POST', headers: { 'X-CSRF': window.SIDUS_USER.csrf }, body: fd })).status; }, [id, cat, n]);
  const r3 = [await up('ulimits01', 'press', 'a'), await up('ulimits01', 'press', 'b'), await up('ulimits01', 'press', 'c')];
  check(r3[0] === 200 && r3[1] === 200 && r3[2] === 400, 'too many files under one heading are refused (' + r3 + ')');
  // a file that is not what it claims is refused
  const fake = await sa.evaluate(async () => { const fd = new FormData(); fd.append('title', 'ufaketest01'); fd.append('cat', 'press'); fd.append('file', new Blob(['<html><script>alert(1)</script>'], { type: 'application/pdf' }), 'evil.pdf'); const r = await fetch('/api/files', { method: 'POST', headers: { 'X-CSRF': window.SIDUS_USER.csrf }, body: fd }); return r.status; });
  check(fake === 415, 'a file pretending to be a PDF is refused (' + fake + ')');
  const lowres = await sa.evaluate(async b64 => { const bin = Uint8Array.from(atob(b64), c => c.charCodeAt(0)), fd = new FormData(); fd.append('title', 'ufaketest02'); fd.append('cat', 'stills'); fd.append('file', new Blob([bin], { type: 'image/png' }), 'small.png'); const r = await fetch('/api/files', { method: 'POST', headers: { 'X-CSRF': window.SIDUS_USER.csrf }, body: fd }); return [r.status, (await r.json()).error || '']; }, hdPng('small.png', 1280, 720).buffer.toString('base64'));
  check(lowres[0] === 422 && lowres[1].includes('1280 × 720'), 'the server refuses a still that is not HD, whatever the page says (' + lowres.join(' ') + ')');

  // the activity log keeps the story
  await adm.goto(BASE + '/admin');
  const log = await adm.textContent('#storage + .panel, .adm');
  check(/sent a new film for approval: Harbour Lights/.test(log) && /asked for more proof on Harbour Lights/.test(log) && /approved the film Harbour Lights/.test(log), 'the activity log records the film decisions');
} finally {
  await b.close(); php.kill();
}
if (errors.length) { console.error('✗ ' + errors.join('\n✗ ')); process.exit(1); }
console.log('✓ Sidus films test passed (upload, proof, review, approval, access rules' + (S3 ? ', Object Storage' : '') + ')');
