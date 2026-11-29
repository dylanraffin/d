#!/usr/bin/env node
/* Builds the deployable Sidus site: sidus/site/index.html, a complete HTML document ready for any static host.
   Usage: node tools/build-sidus.mjs [domain]   (a domain also writes sidus/site/CNAME for GitHub Pages) */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const src = fs.readFileSync(path.join(root, 'sidus/index.html'), 'utf8');
const cut = src.indexOf('<div id="app">');
if (cut < 0) throw new Error('sidus/index.html: <div id="app"> not found');
const head = src.slice(0, cut).replace('<title>Sidus</title>', '<title>Sidus by 11:11</title>'), body = src.slice(cut);
const icon = `data:image/svg+xml,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><rect width="24" height="24" rx="5" fill="#0a0a0b"/><path transform="translate(4 4) scale(.667)" fill="#3d7bff" d="M12 0c.8 7 4.2 10.6 12 12-7.8 1.4-11.2 5-12 12-.8-7-4.2-10.6-12-12C7.8 10.6 11.2 7 12 0z"/></svg>')}`;
/* Content Security Policy: only this exact script may run, nothing may be loaded from or sent to another site */
const script = body.slice(body.indexOf('<script>') + 8, body.lastIndexOf('</script>'));
const sha = crypto.createHash('sha256').update(script).digest('base64');
const csp = `default-src 'none'; script-src 'sha256-${sha}'; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src data: blob:; media-src blob:; connect-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'`;
const desc = "Actors from everywhere in the world, and the international films they're in. A private streaming platform for the film industry.";
const html = `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="description" content="${desc}">
<meta http-equiv="Content-Security-Policy" content="${csp}">
<meta name="referrer" content="no-referrer">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#0a0a0b">
<meta property="og:title" content="Sidus by 11:11">
<meta property="og:description" content="${desc}">
<link rel="icon" href="${icon}">
${head.trim()}
</head>
<body>
${body.trim()}
</body>
</html>
`;
const out = path.join(root, 'sidus/site');
fs.mkdirSync(out, { recursive: true });
fs.writeFileSync(path.join(out, 'index.html'), html);
/* response headers for hosts that read a _headers file (Netlify, Cloudflare Pages) */
fs.writeFileSync(path.join(out, '_headers'), `/*
  Strict-Transport-Security: max-age=63072000; includeSubDomains; preload
  Content-Security-Policy: ${csp}; frame-ancestors 'none'
  X-Frame-Options: DENY
  X-Content-Type-Options: nosniff
  Referrer-Policy: no-referrer
  Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), display-capture=()
  Cross-Origin-Opener-Policy: same-origin
  X-Robots-Tag: noindex, nofollow
`);
/* the same protections for Apache hosts such as IONOS web hosting */
fs.writeFileSync(path.join(out, '.htaccess'), `# Sidus by 11:11: HTTPS and security headers (Apache, IONOS web hosting)
Options -Indexes
RewriteEngine On
RewriteCond %{HTTPS} !=on
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
<IfModule mod_headers.c>
Header always set Strict-Transport-Security "max-age=63072000"
Header always set Content-Security-Policy "${csp}; frame-ancestors 'none'"
Header always set X-Frame-Options "DENY"
Header always set X-Content-Type-Options "nosniff"
Header always set Referrer-Policy "no-referrer"
Header always set Permissions-Policy "camera=(), microphone=(), geolocation=(), payment=(), usb=(), display-capture=()"
Header always set Cross-Origin-Opener-Policy "same-origin"
Header always set X-Robots-Tag "noindex, nofollow"
</IfModule>
`);
const domain = process.argv[2];
if (domain) fs.writeFileSync(path.join(out, 'CNAME'), domain.trim() + '\n');
console.log(`sidus/site/index.html written (${Math.round(html.length / 1024)} KB)${domain ? ', CNAME: ' + domain : ''}`);
