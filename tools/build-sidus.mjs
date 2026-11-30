#!/usr/bin/env node
/* Builds the Sidus site for IONOS web hosting (Apache + PHP) into sidus/site/:
     index.php           the server gate: log in, request access, admissions, and the only way to the app
     app.html            the application, sent by index.php to signed-in members only
     .htaccess           HTTPS, every request through index.php, no direct file access
     config.sample.php   copy to config.php on the server and fill in
     fonts/              the site's own font files (no third-party font requests)
     data/.htaccess      keeps the database folder private if it stays inside the web folder
   Usage: node tools/build-sidus.mjs */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const src = fs.readFileSync(path.join(root, 'sidus/index.html'), 'utf8');
const cut = src.indexOf('<div id="app">');
if (cut < 0) throw new Error('sidus/index.html: <div id="app"> not found');
const fontCss = fs.readFileSync(path.join(root, 'sidus/server/fonts/fonts.css'), 'utf8');
const head = src.slice(0, cut).replace('<title>Sidus</title>', '<title>Sidus by 11:11</title>')
  .replace(/<link[^>]+fonts\.googleapis\.com[^>]*>\s*/g, '')            // no third-party font requests on the live site
  .replace('<style>', '<style>\n' + fontCss);
if (/fonts\.g(oogleapis|static)\.com/.test(head)) throw new Error('a third-party font link survived the build');
let body = src.slice(cut);
const tag = body.indexOf('<script>');
if (tag < 0 || body.indexOf('<!--SIDUS_BOOT-->') >= 0) throw new Error('sidus/index.html: unexpected script layout');
/* index.php swaps the marker for the member's identity and gives both scripts a one-time nonce */
body = body.slice(0, tag) + '<!--SIDUS_BOOT--><script nonce="__SIDUS_NONCE__">' + body.slice(tag + 8);
const icon = `data:image/svg+xml,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><rect width="24" height="24" rx="5" fill="#0b0b0c"/><path transform="translate(4 4) scale(.667)" fill="#8fb0ff" d="M12 0c.8 7 4.2 10.6 12 12-7.8 1.4-11.2 5-12 12-.8-7-4.2-10.6-12-12C7.8 10.6 11.2 7 12 0z"/></svg>')}`;
const app = `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="referrer" content="no-referrer">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#0b0b0c">
<link rel="icon" href="${icon}">
${head.trim()}
</head>
<body>
${body.trim()}
</body>
</html>
`;
const out = path.join(root, 'sidus/site');
fs.mkdirSync(path.join(out, 'data'), { recursive: true });
for (const old of ['index.html', '_headers', 'CNAME']) fs.rmSync(path.join(out, old), { force: true }); // files of the earlier static build
fs.writeFileSync(path.join(out, 'app.html'), app);
for (const f of ['index.php', 'api.php', 's3.php']) fs.copyFileSync(path.join(root, 'sidus/server', f), path.join(out, f));
fs.rmSync(path.join(out, 'fonts'), { recursive: true, force: true });
fs.cpSync(path.join(root, 'sidus/server/fonts'), path.join(out, 'fonts'), { recursive: true });
fs.writeFileSync(path.join(out, 'data/.htaccess'), 'Require all denied\n');
fs.writeFileSync(path.join(out, '.htaccess'), `# Sidus by 11:11 (Apache, IONOS web hosting)
Options -Indexes
DirectoryIndex index.php
RewriteEngine On
RewriteCond %{HTTPS} !=on
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
# Nothing is served directly. Every request goes through index.php, which decides who may see what.
RewriteRule ^index\\.php$ - [L]
RewriteRule ^ index.php [L]
# If rewriting were ever switched off, these files still stay private.
<FilesMatch "^(app\\.html|api\\.php|s3\\.php|config(\\.sample)?\\.php|.*\\.sqlite.*)$">
  Require all denied
</FilesMatch>
`);
fs.writeFileSync(path.join(out, 'config.sample.php'), `<?php
/* Copy this file to config.php on the server and fill it in. config.php is never served to visitors. */
return [
    // Where the member database and sessions live. Best outside the web folder, so no address can ever reach it.
    'data_dir'    => dirname(__DIR__) . '/sidus-data',
    // A long random code, used once at /setup to create the 11:11 admin account. Empty it afterwards.
    'setup_token' => '',
    'site_url'    => 'https://sidus.1111masterclass.com',
    // Emails: leave mail_from empty to send none.
    'mail_from'   => '',   // e.g. no-reply@1111masterclass.com
    'notify'      => '',   // who is told about new access requests
    'contact'     => '',   // shown on the request page for privacy questions
    // Show the fictional sample films and actors next to the real ones. Set to false once real films are in.
    'sample_content' => true,
    // Object Storage for screeners (IONOS Object Storage or any S3-compatible service). Leave empty to keep
    // screeners in the data folder, which only works for files as large as PHP accepts.
    // Copy the endpoint and region shown for your bucket in IONOS. The key and secret are secrets: type them here on
    // the server only, never in a chat, an email or the repository.
    's3' => [
        'endpoint'   => '',     // e.g. https://s3.eu-central-1.ionoscloud.com
        'region'     => '',     // e.g. eu-central-1
        'bucket'     => '',     // e.g. sidus-screeners
        'key'        => '',
        'secret'     => '',
        'path_style' => true,
    ],
];
`);
console.log(`sidus/site written: index.php, api.php, s3.php, app.html (${Math.round(app.length / 1024)} KB), fonts/, .htaccess, config.sample.php, data/.htaccess`);
