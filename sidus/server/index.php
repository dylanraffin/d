<?php
declare(strict_types=1);
define('SIDUS', 1);
ini_set('display_errors', '0');
/* Sidus by 11:11: server gate.
   Every request comes through this file. Sign-in, access requests and approvals are checked here, on the server,
   and the application (app.html) is only ever sent to a signed-in, approved member. */

$CFG = array_merge([
    'data_dir'     => dirname(__DIR__) . '/sidus-data', // database, sessions and files, outside the web folder
    'setup_token'  => '',                // one-time code for creating the first 11:11 admin at /setup
    'site_name'    => 'Sidus by 11:11',
    'site_url'     => '',                // e.g. https://sidus.1111masterclass.com (used in emails)
    'mail_from'    => '',                // e.g. no-reply@1111masterclass.com; empty = no emails are sent
    'notify'       => '',                // who hears about new applications
    'contact'      => '',                // shown on the request page for privacy questions
    'idle_minutes' => 120,               // signed out after this long without activity
    'max_hours'    => 12,                // signed out after this long whatever happens
    'sample_content' => true,            // show the fictional sample films and actors next to the real ones; set to false once real films are in
    's3'           => [],                // Object Storage for screeners: endpoint, region, bucket, key, secret (see config.sample.php)
], is_file(__DIR__ . '/config.php') ? (array) require __DIR__ . '/config.php' : []);
foreach (['data_dir' => 'SIDUS_DATA', 'setup_token' => 'SIDUS_SETUP_TOKEN'] as $k => $env) {
    if (getenv($env)) $CFG[$k] = getenv($env);
}
if (getenv('SIDUS_S3')) $CFG['s3'] = (array) json_decode((string) getenv('SIDUS_S3'), true); // tests only
foreach (['mail_from' => 'SIDUS_MAIL_FROM', 'site_url' => 'SIDUS_SITE_URL'] as $k => $env) if (getenv($env)) $CFG[$k] = getenv($env); // tests only

/* Fonts are served from this site, never from a third party. They are public, so this runs before any session starts. */
$reqPath = trim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');
if (preg_match('#^fonts/([a-z0-9-]+\.woff2)$#', $reqPath, $fm) && is_file(__DIR__ . '/fonts/' . $fm[1])) {
    header('Content-Type: font/woff2');
    header('Cache-Control: public, max-age=31536000, immutable');
    header('X-Content-Type-Options: nosniff');
    readfile(__DIR__ . '/fonts/' . $fm[1]);
    exit;
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD', 'POST'], true)) { http_response_code(405); header('Allow: GET, HEAD, POST'); exit; }
require __DIR__ . '/s3.php';
require __DIR__ . '/api.php';

const ROLES = ['rights' => 'Sales agent', 'agent' => 'Talent agent', 'pr' => 'Publicist / PR', 'casting' => 'Casting director', 'actor' => 'Actor', 'press' => 'Journalist or critic', 'buyer' => 'Acquisitions buyer', 'programmer' => 'Festival programmer', 'voter' => 'Awards voter'];
/* what each kind of account is for, shown when someone asks for access */
const ROLE_HELP = [
    'rights' => 'Add films, choose who can watch them and see who did.',
    'agent' => 'Keep a roster, edit your actors’ pages and answer casting enquiries.',
    'pr' => 'Manage your clients’ headshots and pages, and receive interview requests.',
    'casting' => 'Watch, search actors by language and availability, shortlist and enquire.',
    'actor' => 'Have your own page and watch the films you are in.',
    'press' => 'Watch press screenings, read press kits and request interviews.',
    'buyer' => 'Watch market premieres, with the rights available and box office.',
    'programmer' => 'Watch festival titles and follow selections.',
    'voter' => 'Watch the award contenders.',
];
const DUMMY_HASH = '$2y$10$.vGA1O9wmRjrwAVXD98HNOgsNpDczlqm3Jq7KnEd1rVAGv3Fykk1a';

function e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function https(): bool { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'); }
function ip(): string { return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'); }
function go(string $to): void { header('Location: ' . $to, true, 303); exit; }
function post(string $k, int $max = 600, bool $lines = false): string {
    $v = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    $v = (string) preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $v);
    $v = (string) preg_replace($lines ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]+/', $lines ? '' : ' ', $v);
    $v = trim($v);
    return function_exists('mb_substr') ? mb_substr($v, 0, $max) : substr($v, 0, $max);
}
/* bcrypt at a fixed cost, so a real account and an unknown address take the same time */
function pw_hash(string $pw): string { return password_hash($pw, PASSWORD_BCRYPT, ['cost' => 10]); }

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    global $CFG;
    $dir = $CFG['data_dir'];
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    $pdo = new PDO('sqlite:' . $dir . '/sidus.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('CREATE TABLE IF NOT EXISTS users (email TEXT PRIMARY KEY, name TEXT, company TEXT, role TEXT, country TEXT, link TEXT, note TEXT, pw TEXT, status TEXT, created INTEGER, decided INTEGER, decided_by TEXT, last_login INTEGER)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS attempts (k TEXT, ts INTEGER)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS log (ts INTEGER, who TEXT, what TEXT, ip TEXT)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS titles (id TEXT PRIMARY KEY, owner TEXT, company TEXT, status TEXT, data TEXT, created INTEGER, updated INTEGER)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS files (k TEXT PRIMARY KEY, title_id TEXT, owner TEXT, cat TEXT, name TEXT, size INTEGER, type TEXT, store TEXT, path TEXT, upload_id TEXT, done INTEGER, created INTEGER)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS files_title ON files (title_id)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS views (email TEXT, title_id TEXT, plays INTEGER, max_pos INTEGER, dur INTEGER, last INTEGER, started INTEGER, revoked INTEGER, nda_at INTEGER, PRIMARY KEY (email, title_id))');
    $cols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
    if (!in_array('verified', $cols, true)) { $pdo->exec('ALTER TABLE users ADD COLUMN verified INTEGER DEFAULT 0'); $pdo->exec("ALTER TABLE users ADD COLUMN vtoken TEXT DEFAULT ''"); $pdo->exec('ALTER TABLE users ADD COLUMN vexp INTEGER DEFAULT 0'); }
    return $pdo;
}
function user(string $email): ?array { $st = db()->prepare('SELECT * FROM users WHERE email = ?'); $st->execute([strtolower($email)]); return $st->fetch() ?: null; }
function hits(string $k, int $window): int { $st = db()->prepare('SELECT COUNT(*) FROM attempts WHERE k = ? AND ts > ?'); $st->execute([$k, time() - $window]); return (int) $st->fetchColumn(); }
function hit(string $k): void {
    db()->prepare('INSERT INTO attempts (k, ts) VALUES (?, ?)')->execute([$k, time()]);
    if (random_int(1, 40) === 1) db()->prepare('DELETE FROM attempts WHERE ts < ?')->execute([time() - 86400]);
}
function audit(string $who, string $what): void { db()->prepare('INSERT INTO log (ts, who, what, ip) VALUES (?, ?, ?, ?)')->execute([time(), $who, $what, ip()]); }
function site_url(): string { global $CFG; return rtrim((string) $CFG['site_url'], '/'); }
/* emails go out only when a sending address and the site's address are both set */
function mail_on(): bool { global $CFG; return $CFG['mail_from'] !== '' && site_url() !== ''; }
function send(string $to, string $subject, string $body): void {
    global $CFG;
    if (!$CFG['mail_from'] || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;
    @mail($to, $subject, $body, 'From: ' . $CFG['site_name'] . ' <' . $CFG['mail_from'] . ">\r\nContent-Type: text/plain; charset=UTF-8");
}
function csrf(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24)); return $_SESSION['csrf']; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf()) . '">'; }
function need_csrf(): void {
    if (hash_equals((string) ($_SESSION['csrf'] ?? ''), (string) ($_POST['csrf'] ?? '')) && !empty($_SESSION['csrf'])) return;
    http_response_code(403);
    page('Page expired', '<div class="card"><h1>That page had expired</h1><p class="muted">Nothing was sent. Please go back and try again.</p><p><a class="btn pri" href="/">Back to Sidus</a></p></div>');
    exit;
}
function security_headers(string $csp): void {
    header('Content-Security-Policy: ' . $csp);
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), display-capture=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    if (https()) header('Strict-Transport-Security: max-age=63072000');
}
/* The signed-in member, or null. Suspended or removed accounts lose access at once; sessions expire. */
function member(): ?array {
    global $CFG;
    if (empty($_SESSION['email'])) return null;
    $now = time();
    $u = user($_SESSION['email']);
    if (!$u || $u['status'] !== 'approved' || $now - ($_SESSION['t'] ?? 0) > $CFG['idle_minutes'] * 60 || $now - ($_SESSION['t0'] ?? 0) > $CFG['max_hours'] * 3600) {
        $_SESSION = [];
        return null;
    }
    $_SESSION['t'] = $now;
    return $u;
}

const STAR = '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M12 0c.8 7 4.2 10.6 12 12-7.8 1.4-11.2 5-12 12-.8-7-4.2-10.6-12-12C7.8 10.6 11.2 7 12 0z"/></svg>';
const SCENE = '<svg class="scene" viewBox="0 0 1600 900" preserveAspectRatio="xMidYMid slice" aria-hidden="true"><defs><linearGradient id="g" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#140b08"/><stop offset="1" stop-color="#6d2a13"/></linearGradient></defs><rect width="1600" height="900" fill="url(#g)"/><g fill="#ffd2a6"><circle cx="210" cy="120" r="2.4" opacity=".7"/><circle cx="520" cy="70" r="1.8" opacity=".5"/><circle cx="760" cy="210" r="2.2" opacity=".6"/><circle cx="980" cy="90" r="1.6" opacity=".8"/><circle cx="1320" cy="150" r="2.6" opacity=".6"/><circle cx="1480" cy="60" r="1.8" opacity=".5"/><circle cx="380" cy="300" r="1.6" opacity=".5"/><circle cx="1180" cy="280" r="2" opacity=".4"/></g><circle cx="1120" cy="500" r="243" fill="#ff5a1f"/><g fill="#140b08" opacity=".92"><rect y="529" width="1600" height="5"/><rect y="566" width="1600" height="10"/><rect y="602" width="1600" height="16"/><rect y="639" width="1600" height="21"/></g><rect y="576" width="1600" height="324" fill="#140b08"/><g stroke="#ff5a1f"><line x2="1600" y1="580" y2="580" stroke-opacity=".5"/><line x2="1600" y1="600" y2="600" stroke-opacity=".42" stroke-width="1.6"/><line x2="1600" y1="640" y2="640" stroke-opacity=".34" stroke-width="2.4"/><line x2="1600" y1="700" y2="700" stroke-opacity=".26" stroke-width="3.2"/><line x2="1600" y1="790" y2="790" stroke-opacity=".18" stroke-width="4"/></g></svg>';

function page(string $title, string $body, string $class = ''): void {
    security_headers("default-src 'none'; style-src 'unsafe-inline'; font-src 'self'; img-src data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    header('Content-Type: text/html; charset=UTF-8');
    $me = member();
    $nav = $me ? '<form method="post" action="/logout">' . csrf_field() . '<button class="btn sm">Log out</button></form>' : '<a class="btn sm pri" href="/login">Log in</a>';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="robots" content="noindex, nofollow"><meta name="theme-color" content="#0b0b0c"><title>' . e($title) . ' · Sidus by 11:11</title>'
        . '<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 24 24%27%3E%3Crect width=%2724%27 height=%2724%27 rx=%275%27 fill=%27%230b0b0c%27/%3E%3Cpath transform=%27translate(4 4) scale(.667)%27 fill=%27%238fb0ff%27 d=%27M12 0c.8 7 4.2 10.6 12 12-7.8 1.4-11.2 5-12 12-.8-7-4.2-10.6-12-12C7.8 10.6 11.2 7 12 0z%27/%3E%3C/svg%3E"><style>' . (string) @file_get_contents(__DIR__ . '/fonts/fonts.css') . CSS . '</style></head>'
        . '<body class="' . e($class) . '"><header class="top"><a class="logo" href="/">' . STAR . '<span>Sidus</span><small>by 11:11</small></a>' . $nav . '</header><main>' . $body . '</main>'
        . '<footer>Private platform for accredited film and television professionals. Content is confidential and marked to each viewer.</footer></body></html>';
}

const CSS = <<<'CSS'
/* Member-facing pages (front door, log in, request access) use the dark gallery look.
   The admissions page (body.desk) uses the light back-office look. */
:root{color-scheme:dark;--bg:#0b0b0c;--card:#101011;--line:#2e2c29;--line2:#6b665d;--ink:#ebe6dc;--mute:#a39e93;--acc:#8fb0ff;--bad:#f0907f;--g:max(4vw,16px);
  --font:Inter,'Helvetica Neue',Arial,sans-serif;--disp:'Bodoni Moda','Playfair Display',Didot,'Bodoni 72',Georgia,serif;--dw:400;--dls:-.012em;
  --r:0px;--rf:0px;--rb:0px;--bt:uppercase;--bls:.16em;--bfs:12px;--bfw:500;--pfw:600;--pri:#ebe6dc;--pri-ink:#0b0b0c;--field:transparent;
  --lt:uppercase;--lls:.2em;--lfs:11px;--logo-ls:.34em;--logo-fs:22px;--focus:#ebe6dc}
body.desk{color-scheme:light;--bg:#f5f5f7;--card:#fff;--line:#e6e6e8;--line2:#86868b;--ink:#1d1d1f;--mute:#707070;--acc:#0066cc;--bad:#b3261e;
  --font:-apple-system,BlinkMacSystemFont,'SF Pro Text',Inter,'Helvetica Neue',Arial,sans-serif;--disp:-apple-system,BlinkMacSystemFont,'SF Pro Display',Inter,'Helvetica Neue',Arial,sans-serif;--dw:600;--dls:-.02em;
  --r:28px;--rf:14px;--rb:9999px;--bt:none;--bls:-.01em;--bfs:14px;--bfw:400;--pfw:400;--pri:#0071e3;--pri-ink:#fff;--field:#fff;
  --lt:none;--lls:0;--lfs:12px;--logo-ls:0;--logo-fs:19px;--focus:#0071e3}
*{box-sizing:border-box;min-width:0}
html{background:#0b0b0c}
html:has(body.desk){background:#f5f5f7}
html,body{margin:0}
body{background:var(--bg);color:var(--ink);font:16px/1.5 var(--font);min-height:100svh;display:flex;flex-direction:column;-webkit-font-smoothing:antialiased}
a{color:var(--ink)}
:focus-visible{outline:2px solid var(--focus);outline-offset:2px}
h1,h2{margin:0 0 12px;font-family:var(--disp);font-weight:var(--dw);line-height:1.05;letter-spacing:var(--dls)}
.muted{color:var(--mute)}
.lab{margin:0 0 14px;font-size:var(--lfs);font-weight:500;letter-spacing:var(--lls);text-transform:var(--lt);color:var(--mute)}
.top{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:calc(env(safe-area-inset-top,0px) + 14px) var(--g) 14px;border-bottom:1px solid var(--line)}
.top form{margin:0}
.logo{display:flex;align-items:center;gap:12px;min-height:44px;font-family:var(--disp);font-weight:var(--dw);font-size:var(--logo-fs);letter-spacing:var(--logo-ls);text-transform:var(--lt);line-height:1;color:var(--ink);text-decoration:none}
.logo svg{width:15px;height:15px;flex:none;color:var(--acc)}
.logo small{font-family:var(--font);font-size:10.5px;font-weight:500;letter-spacing:.2em;text-transform:uppercase;color:var(--mute);white-space:nowrap}
main{flex:1;display:grid;place-items:center;padding:clamp(24px,4vw,48px) var(--g) 56px}
footer{padding:16px var(--g) calc(24px + env(safe-area-inset-bottom,0px));border-top:1px solid var(--line);color:var(--mute);font-size:12.5px}
.btn{display:inline-flex;align-items:center;justify-content:center;min-height:48px;padding:0 24px;border-radius:var(--rb);border:1px solid var(--line2);background:transparent;color:var(--ink);font-family:var(--font);font-size:var(--bfs);font-weight:var(--bfw);letter-spacing:var(--bls);text-transform:var(--bt);text-decoration:none;cursor:pointer;white-space:nowrap}
.btn:hover{border-color:var(--ink)}
.btn.pri{background:var(--pri);color:var(--pri-ink);border-color:var(--pri);font-weight:var(--pfw)}
.btn.sm{min-height:40px;padding:0 16px}
.card{width:min(100%,480px);background:var(--card);border:1px solid var(--line);border-radius:var(--r);padding:clamp(24px,4vw,40px)}
.card.wide{width:min(100%,720px)}
.card h1{font-size:clamp(34px,4vw,44px)}
form.f{display:grid;gap:16px;margin-top:20px}
label{display:grid;gap:6px;font-size:13px;font-weight:500;color:var(--mute)}
input,select,textarea{width:100%;min-height:48px;padding:10px 14px;border:1px solid var(--line2);border-radius:var(--rf);background:var(--field);color:var(--ink);font:16px var(--font)}
select{background:var(--card)}
textarea{min-height:88px;resize:vertical}
.two{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:14px}
@media(max-width:560px){.two{grid-template-columns:1fr}.logo small{display:none}}
.chk{display:flex;gap:10px;align-items:flex-start;color:var(--ink);font-weight:400;font-size:14px}
.chk input{flex:none;width:20px;min-height:20px;height:20px;margin-top:1px;padding:0;accent-color:var(--pri)}
.err,.ok{border:1px solid var(--line2);border-radius:var(--rf);padding:12px 16px;font-size:14.5px;margin:16px 0 0}
.err{border-color:var(--bad);color:var(--bad)}
.small{font-size:13px;color:var(--mute);margin:14px 0 0}
.door{width:min(100%,1320px);align-self:start;display:grid;gap:clamp(22px,3vw,34px)}
.plate{width:100%;height:clamp(190px,min(30vh,42vw),480px);overflow:hidden;background:#140b08}
.scene{width:100%;height:100%;display:block}
.hero{max-width:1100px}
.hero h1{font-size:clamp(32px,4.2vw,54px);line-height:1.04;margin:0;text-wrap:balance}
.hero p{font-size:clamp(16px,1.5vw,19px);color:var(--mute);max-width:56ch;margin:18px 0 28px}
.hero p.lab{font-size:var(--lfs);max-width:none;margin:0 0 14px}
.cta{display:flex;flex-wrap:wrap;gap:10px}
.kinds{border:0;padding:0;margin:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,250px),1fr));gap:8px}
.kinds legend{padding:0;margin-bottom:8px;font-size:13px;font-weight:500;color:var(--mute)}
.kind{display:flex;gap:12px;align-items:flex-start;padding:14px 16px;border:1px solid var(--line2);border-radius:var(--rf);color:var(--ink);cursor:pointer}
.kind input{flex:none;width:18px;min-height:18px;height:18px;margin-top:2px;padding:0;accent-color:var(--pri)}
.kind b{display:block;font-size:15px;font-weight:600}
.kind small{display:block;margin-top:2px;font-size:13px;line-height:1.4;font-weight:400;color:var(--mute)}
.kind:has(input:checked){border-color:var(--ink);box-shadow:inset 0 0 0 1px var(--ink)}
.adm{width:min(100%,1040px);align-self:start}
.adm a:not(.btn){color:var(--acc)}
.kindsum{display:flex;flex-wrap:wrap;gap:6px 20px;margin:4px 0 6px;font-size:14px}
.kindsum a{text-decoration:none}
.kindsum b{color:var(--ink)}
.grp{margin:18px 0 0;padding-top:16px;border-top:1px solid var(--line);font-family:var(--font);font-size:13px;font-weight:600;letter-spacing:0;color:var(--mute)}
.grp span{font-weight:400}
.grp+.row{border-top:0;padding-top:8px}
.row form.kindf{align-items:center;margin-top:8px}
label.inl{display:flex;align-items:center;gap:10px;font-size:13px}
label.inl select{width:auto;min-height:40px;padding:6px 12px}
.adm h1{font-size:clamp(32px,4vw,40px)}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(9em,1fr));gap:20px;margin:22px 0 20px}
.kpi{background:var(--card);border-radius:var(--r);padding:22px 26px}
.kpi b{display:block;font-family:var(--disp);font-size:40px;font-weight:var(--dw);line-height:1.1;letter-spacing:var(--dls)}
.kpi span{color:var(--mute);font-size:14px}
.panel{background:var(--card);border-radius:var(--r);padding:28px;margin-bottom:20px}
.panel h2{font-size:21px;margin-bottom:6px}
.row{display:grid;gap:6px;padding:14px 0;border-top:1px solid var(--line)}
.panel h2+.row{border-top:0}
.row p{margin:0;font-size:14.5px;overflow-wrap:anywhere}
.row form{display:flex;gap:8px;flex-wrap:wrap;margin:6px 0 0}
.pill{font-size:12.5px;font-weight:600}
@media(max-width:640px){.panel{padding:22px 18px}.kpis{gap:12px}}
CSS;

/* ---------- start ---------- */
try {
    db();
} catch (Throwable $ex) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Sidus is not set up yet: the data folder cannot be used. Check data_dir in config.php and that PHP has SQLite.";
    exit;
}
$sess = $CFG['data_dir'] . '/sessions';
if (!is_dir($sess)) @mkdir($sess, 0700, true);
if (is_dir($sess) && is_writable($sess)) session_save_path($sess);
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.gc_maxlifetime', (string) ($CFG['max_hours'] * 3600));
ini_set('session.gc_probability', '1'); ini_set('session.gc_divisor', '100'); // some hosts never clean sessions otherwise
if (strpos($reqPath, 'api/') === 0 && empty($_COOKIE[https() ? '__Host-sidus' : 'sidus'])) api_fail('Please log in again.', 401); // no session file for anonymous calls
session_name(https() ? '__Host-sidus' : 'sidus'); // the __Host- prefix ties the cookie to this exact site over HTTPS
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => https(), 'httponly' => true, 'samesite' => 'Lax']);
session_start();

$path = trim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$me = member();
$hasAdmin = (int) db()->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() > 0;

/* ---------- films, files and approvals: JSON for the application, members only ---------- */
if (strpos($path, 'api/') === 0) {
    if (!$me) api_fail('Please log in again.', 401);
    api_route($path, $me, $isPost);
}

/* ---------- first-run setup: create the 11:11 admin, once ---------- */
if ($path === 'setup') {
    if ($hasAdmin) go('/');
    $err = '';
    if ($isPost) {
        need_csrf();
        $email = strtolower(post('email', 190)); $name = post('name', 80); $pw = (string) ($_POST['pw'] ?? '');
        if (hits('setup:' . ip(), 900) >= 10) $err = 'Too many attempts. Wait 15 minutes.';
        elseif (strlen((string) $CFG['setup_token']) < 20 || !hash_equals((string) $CFG['setup_token'], post('token', 200))) { hit('setup:' . ip()); $err = 'That setup code is not right.'; }
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($name) < 2) $err = 'Enter your name and a valid email.';
        elseif (strlen($pw) < 12) $err = 'Use at least 12 characters for the admin password.';
        elseif ($pw !== (string) ($_POST['pw2'] ?? '')) $err = 'The two passwords are different.';
        else {
            db()->prepare("INSERT INTO users (email, name, company, role, country, link, note, pw, status, created, decided, decided_by) VALUES (?, ?, '11:11', 'admin', '', '', '', ?, 'approved', ?, ?, 'setup')")->execute([$email, $name, pw_hash($pw), time(), time()]);
            audit($email, 'created the first admin account');
            session_regenerate_id(true);
            $_SESSION = ['email' => $email, 't0' => time(), 't' => time()];
            go('/admin');
        }
    }
    page('Set up', '<div class="card"><h1>Set up Sidus</h1><p class="muted">Create the 11:11 admin account. This page works once, then closes for good.</p>' . ($err ? '<p class="err" role="alert">' . e($err) . '</p>' : '')
        . '<form class="f" method="post" action="/setup">' . csrf_field() . '<label>Setup code <input name="token" required autocomplete="off"></label><label>Your name <input name="name" required maxlength="80" value="' . e(post('name', 80)) . '"></label><label>Email <input name="email" type="email" required maxlength="190" value="' . e(post('email', 190)) . '"></label><label>Password, at least 12 characters <input name="pw" type="password" required minlength="12" autocomplete="new-password"></label><label>Password again <input name="pw2" type="password" required autocomplete="new-password"></label><button class="btn pri">Create admin account</button></form></div>');
    exit;
}

/* ---------- log out ---------- */
if ($path === 'logout') {
    if ($isPost) { need_csrf(); if ($me) audit($me['email'], 'signed out'); $_SESSION = []; session_regenerate_id(true); }
    go('/login');
}

/* ---------- log in ---------- */
if ($path === 'login') {
    if ($me) go('/');
    $err = '';
    if ($isPost) {
        need_csrf();
        $email = strtolower(post('email', 190)); $pw = (string) ($_POST['pw'] ?? '');
        /* Each attempt is recorded before the password is checked, so attempts sent at the same moment cannot slip past the limit.
           The tight limit is per address and connection, so a stranger cannot lock the owner out from elsewhere;
           a looser limit per address slows guessing spread over many connections. */
        $kE = 'login:' . sha1($email . '|' . ip()); $kA = 'loginall:' . sha1($email); $kI = 'ip:' . ip();
        hit($kE); hit($kA); hit($kI);
        if (hits($kE, 900) > 5 || hits($kA, 900) > 50 || hits($kI, 900) > 30) {
            $err = 'Too many attempts. Please wait 15 minutes and try again.';
            if (hits('lockmark:' . sha1($email), 900) === 0) { hit('lockmark:' . sha1($email)); audit($email, 'locked out after repeated wrong passwords'); }
        } else {
            $u = user($email);
            $good = password_verify($pw, $u['pw'] ?? DUMMY_HASH) && $u;
            if ($good && $u['status'] === 'approved') {
                db()->prepare('DELETE FROM attempts WHERE k IN (?, ?)')->execute([$kE, $kA]); // a correct password clears this address's count
                session_regenerate_id(true);
                $_SESSION = ['email' => $u['email'], 't0' => time(), 't' => time()];
                db()->prepare('UPDATE users SET last_login = ? WHERE email = ?')->execute([time(), $u['email']]);
                audit($u['email'], 'signed in');
                go($u['role'] === 'admin' ? '/admin' : '/');
            }
            audit($email !== '' ? $email : '(no email)', 'failed sign-in');
            if ($good && $u['status'] === 'pending') $err = 'Your application is still being reviewed by the 11:11 team. You will be able to log in once it is approved.';
            elseif ($good) $err = 'This account is not active. Please contact the 11:11 team.';
            else $err = 'That email and password do not match a Sidus account.';
        }
    }
    page('Log in', '<div class="card"><h1>Log in</h1><p class="muted">For accredited members of Sidus.</p>' . ($err ? '<p class="err" role="alert">' . e($err) . '</p>' : '')
        . '<form class="f" method="post" action="/login">' . csrf_field() . '<label>Email <input name="email" type="email" required maxlength="190" autocomplete="username" value="' . e(post('email', 190)) . '"></label><label>Password <input name="pw" type="password" required autocomplete="current-password"></label><button class="btn pri">Log in</button></form>'
        . '<p class="small">Not a member yet? <a href="/request">Request access</a>. Forgotten your password? ' . ($CFG['contact'] ? 'Write to ' . e((string) $CFG['contact']) . '.' : 'Contact the 11:11 team.') . '</p></div>', 'gate');
    exit;
}

/* ---------- request access ---------- */
if ($path === 'request') {
    if ($me) go('/');
    $err = ''; $done = false;
    if ($isPost) {
        need_csrf();
        $f = ['name' => post('name', 80), 'email' => strtolower(post('email', 190)), 'company' => post('company', 80), 'role' => post('role', 20), 'country' => post('country', 60), 'link' => post('link', 200), 'note' => post('note', 600, true)];
        $pw = (string) ($_POST['pw'] ?? '');
        if (hits('req:' . ip(), 3600) >= 5) $err = 'Too many requests from this connection. Please try again in an hour.';
        elseif (strlen($f['name']) < 2 || !filter_var($f['email'], FILTER_VALIDATE_EMAIL) || $f['company'] === '' || $f['country'] === '') $err = 'Please fill in your name, a valid work email, your company and your country.';
        elseif (!isset(ROLES[$f['role']])) $err = 'Please choose your kind of account.';
        elseif (strlen($pw) < 10 || strlen($pw) > 200) $err = 'Choose a password of at least 10 characters.';
        elseif ($pw !== (string) ($_POST['pw2'] ?? '')) $err = 'The two passwords are different.';
        elseif (empty($_POST['terms'])) $err = 'Please confirm that you work in the industry and accept the confidentiality terms.';
        else {
            hit('req:' . ip());
            $old = user($f['email']); $hash = pw_hash($pw); // hashed whoever applies, so the answer takes the same time
            /* A new request replaces an earlier one that was never confirmed: whoever can open the mailbox confirms it.
               An address that is confirmed or already a member gets the same answer, and nothing changes. */
            if (!$old || ($old['status'] === 'pending' && !(int) $old['verified'])) {
                $tok = bin2hex(random_bytes(20));
                $vals = [$f['name'], $f['company'], $f['role'], $f['country'], $f['link'], $f['note'], $hash, time(), hash('sha256', $tok), time() + 48 * 3600];
                if ($old) db()->prepare('UPDATE users SET name = ?, company = ?, role = ?, country = ?, link = ?, note = ?, pw = ?, created = ?, vtoken = ?, vexp = ? WHERE email = ?')->execute(array_merge($vals, [$f['email']]));
                else db()->prepare("INSERT INTO users (name, company, role, country, link, note, pw, created, vtoken, vexp, email, status, verified) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 0)")->execute(array_merge($vals, [$f['email']]));
                audit($f['email'], 'requested access as ' . $f['role']);
                if (mail_on()) send($f['email'], 'Confirm your email for Sidus', 'Hello ' . $f['name'] . ",\n\nTo confirm that this address is yours, open this link within 48 hours:\n" . site_url() . '/verify?t=' . $tok . "\n\nThe 11:11 team reviews your request once it is confirmed. If you did not ask for access to Sidus, ignore this email.\n\nThe 11:11 team");
                else send((string) $CFG['notify'], 'Sidus: new access request', "A new access request is waiting.\n");
            }
            $done = true;
        }
    }
    if ($done) {
        page('Request received', '<div class="card"><h1>Request received</h1>' . (mail_on() ? '<p>Thank you. <b>Check your inbox:</b> we sent a link to confirm that this email address is yours. The 11:11 team reviews requests once they are confirmed.</p>' : '<p>Thank you. The 11:11 team reviews every request by hand.</p>') . '<p class="muted">Once you are approved, log in with the email and password you just chose.</p><p><a class="btn pri" href="/">Back to Sidus</a></p></div>', 'gate');
        exit;
    }
    $v = fn(string $k) => e(post($k, 600));
    $kinds = ''; foreach (ROLES as $k => $l) $kinds .= '<label class="kind"><input type="radio" name="role" value="' . $k . '" required' . (post('role', 20) === $k ? ' checked' : '') . '><span><b>' . e($l) . '</b><small>' . e(ROLE_HELP[$k]) . '</small></span></label>';
    page('Request access', '<div class="card wide"><h1>Request access</h1><p class="muted">Sidus is open to people working in film and television. Tell us who you are and the 11:11 team will review your request.</p>' . ($err ? '<p class="err" role="alert">' . e($err) . '</p>' : '')
        . '<form class="f" method="post" action="/request">' . csrf_field()
        . '<div class="two"><label>Full name <input name="name" required maxlength="80" autocomplete="name" value="' . $v('name') . '"></label><label>Work email <input name="email" type="email" required maxlength="190" autocomplete="email" value="' . $v('email') . '"></label></div>'
        . '<div class="two"><label>Company or organisation <input name="company" required maxlength="80" autocomplete="organization" value="' . $v('company') . '"></label><label>Country <input name="country" required maxlength="60" autocomplete="country-name" value="' . $v('country') . '"></label></div>'
        . '<fieldset class="kinds"><legend>Your kind of account</legend>' . $kinds . '</fieldset>'
        . '<div class="two" style="grid-template-columns:1fr"><label>Professional link, optional <input name="link" maxlength="200" placeholder="Company site, IMDb or LinkedIn page" value="' . $v('link') . '"></label></div>'
        . '<label>What brings you to Sidus? <textarea name="note" maxlength="600">' . $v('note') . '</textarea></label>'
        . '<div class="two"><label>Choose a password, at least 10 characters <input name="pw" type="password" required minlength="10" autocomplete="new-password"></label><label>Password again <input name="pw2" type="password" required autocomplete="new-password"></label></div>'
        . '<label class="chk"><input type="checkbox" name="terms" value="1" required> <span>I work in the film or television industry. I will not share my access, and I will not record or pass on anything I watch here.</span></label>'
        . '<button class="btn pri">Send request</button></form>'
        . '<p class="small">We keep what you enter here only to decide on your request and to run your account. It is seen by the 11:11 team and nobody else. To have it removed' . ($CFG['contact'] ? ', write to ' . e((string) $CFG['contact']) : ', contact the 11:11 team') . '.</p><p class="small">Already a member? <a href="/login">Log in</a>.</p></div>', 'gate');
    exit;
}

/* ---------- confirming an applicant's email address ---------- */
if ($path === 'verify') {
    $t = (string) ($_GET['t'] ?? ''); $ok = false;
    if (hits('verify:' . ip(), 3600) < 30 && preg_match('/^[a-f0-9]{40}$/', $t)) {
        hit('verify:' . ip());
        $st = db()->prepare("SELECT * FROM users WHERE vtoken = ? AND vexp > ? AND status = 'pending'"); $st->execute([hash('sha256', $t), time()]);
        if ($u = $st->fetch()) {
            db()->prepare("UPDATE users SET verified = 1, vtoken = '', vexp = 0 WHERE email = ?")->execute([$u['email']]);
            audit($u['email'], 'confirmed their email address'); $ok = true;
            send((string) $CFG['notify'], 'Sidus: new access request from ' . $u['name'], $u['name'] . ' (' . (ROLES[$u['role']] ?? $u['role']) . ', ' . $u['company'] . ', ' . $u['country'] . ") has requested access and confirmed their email.\n\nReview it: " . site_url() . '/admin');
        }
    }
    page('Email confirmed', '<div class="card">' . ($ok ? '<h1>Email confirmed</h1><p>Thank you. The 11:11 team will now review your request.</p>' : '<h1>This link does not work</h1><p class="muted">It has expired or was already used. You can send your request again.</p><p><a class="btn" href="/request">Request access</a></p>') . '</div>', 'gate');
    exit;
}

/* ---------- admissions: the 11:11 team approves, declines, suspends, removes ---------- */
if ($path === 'admin') {
    if (!$me) go('/login');
    if ($me['role'] !== 'admin') go('/');
    $flash = '';
    if ($isPost) {
        need_csrf();
        $t = user(post('email', 190)); $do = post('do', 20);
        if ($do === 's3check' || $do === 's3cors') {
            $c = s3_cfg();
            if (!$c) $flash = 'Object Storage is not set up in config.php.';
            elseif ($do === 's3cors' && site_url() === '') $flash = 'Set site_url in config.php first.';
            else {
                $r = $do === 's3check' ? s3_check($c) : s3_set_cors($c, site_url());
                $flash = s3_ok($r) ? ($do === 's3check' ? 'Object Storage answers: the settings work.' : 'Object Storage now accepts uploads from ' . site_url() . '.') : 'Object Storage refused: ' . s3_error($r) . '.';
                audit($me['email'], ($do === 's3check' ? 'checked' : 'prepared') . ' Object Storage: ' . (s3_ok($r) ? 'ok' : s3_error($r)));
            }
        }
        if ($t && $t['role'] !== 'admin') {
            $set = ['approve' => 'approved', 'decline' => 'declined', 'suspend' => 'suspended'][$do] ?? null;
            if ($set === 'approved' && $t['status'] === 'pending' && mail_on() && !(int) $t['verified']) { $set = null; $flash = $t['name'] . ' has not confirmed their email yet, so they cannot be approved.'; }
            if ($set) {
                db()->prepare('UPDATE users SET status = ?, decided = ?, decided_by = ? WHERE email = ?')->execute([$set, time(), $me['email'], $t['email']]);
                audit($me['email'], $do . ' ' . $t['email']);
                if ($set === 'approved') send($t['email'], 'Your access to Sidus is approved', 'Hello ' . $t['name'] . ",\n\nYour request to join Sidus by 11:11 has been approved. Log in with the email and password you chose:\n" . site_url() . "/login\n\nThe 11:11 team");
                $flash = $t['name'] . ': ' . $set . '.';
            } elseif ($do === 'role') {
                $nr = post('role', 20);
                if (isset(ROLES[$nr]) && $nr !== $t['role']) { // ROLES has no admin entry, so nobody can be promoted to the 11:11 team here
                    db()->prepare('UPDATE users SET role = ? WHERE email = ?')->execute([$nr, $t['email']]);
                    audit($me['email'], 'changed ' . $t['email'] . ' from ' . $t['role'] . ' to ' . $nr);
                    $flash = $t['name'] . ' is now: ' . ROLES[$nr] . '.';
                }
            } elseif ($do === 'remove' && $t['status'] !== 'approved') {
                db()->prepare('DELETE FROM users WHERE email = ?')->execute([$t['email']]);
                audit($me['email'], 'removed ' . sha1($t['email']));
                $flash = 'Removed, with the personal details they entered.';
            }
        }
    }
    $all = db()->query('SELECT * FROM users ORDER BY created DESC')->fetchAll();
    $by = fn(string $s) => array_values(array_filter($all, fn($u) => $u['status'] === $s && $u['role'] !== 'admin'));
    $btn = fn(string $email, string $do, string $label, bool $pri = false) => '<button class="btn sm' . ($pri ? ' pri' : '') . '" name="do" value="' . $do . '">' . $label . '</button>';
    $card = function (array $u, array $acts) use ($btn): string {
        $b = ''; foreach ($acts as [$do, $label, $pri]) $b .= $btn($u['email'], $do, $label, $pri);
        return '<div class="row"><p><b>' . e($u['name']) . '</b> <span class="muted">' . e(ROLES[$u['role']] ?? $u['role']) . ' · ' . e($u['company']) . ' · ' . e($u['country']) . '</span>' . ($u['status'] === 'pending' ? ((int) $u['verified'] ? ' <span class="pill" style="color:#1a7f37">Email confirmed</span>' : ' <span class="pill" style="color:var(--bad)">Email not confirmed</span>') : '') . '</p>'
            . ($u['note'] ? '<p>“' . e($u['note']) . '”</p>' : '') . '<p class="muted">' . e($u['email']) . ($u['link'] ? ' · ' . e($u['link']) : '') . ' · requested ' . e(date('j M Y, H:i', (int) $u['created'])) . ($u['last_login'] ? ' · last login ' . e(date('j M Y', (int) $u['last_login'])) : '') . '</p>'
            . '<form method="post" action="/admin">' . csrf_field() . '<input type="hidden" name="email" value="' . e($u['email']) . '">' . $b . '</form>'
            . '<form method="post" action="/admin" class="kindf">' . csrf_field() . '<input type="hidden" name="email" value="' . e($u['email']) . '"><label class="inl">Kind of account <select name="role">' . implode('', array_map(fn($k) => '<option value="' . $k . '"' . ($k === $u['role'] ? ' selected' : '') . '>' . e(ROLES[$k]) . '</option>', array_keys(ROLES))) . '</select></label><button class="btn sm" name="do" value="role">Change</button></form></div>';
    };
    /* members listed kind by kind, with a count for each */
    $grouped = function (array $us, array $acts, string $empty) use ($card): string {
        if (!$us) return '<p class="muted">' . $empty . '</p>';
        $out = '';
        foreach (ROLES as $k => $l) { $g = array_values(array_filter($us, fn($u) => $u['role'] === $k)); if ($g) $out .= '<h3 class="grp" id="k-' . $k . '">' . e($l) . ' <span>' . count($g) . '</span></h3>' . implode('', array_map(fn($u) => $card($u, $acts), $g)); }
        return $out;
    };
    $sum = function (array $us): string { $o = ''; foreach (ROLES as $k => $l) { $n = count(array_filter($us, fn($u) => $u['role'] === $k)); if ($n) $o .= '<a href="#k-' . $k . '">' . e($l) . ' <b>' . $n . '</b></a>'; } return $o ? '<p class="kindsum">' . $o . '</p>' : ''; };
    $list = fn(array $us, array $acts, string $empty) => $us ? implode('', array_map(fn($u) => $card($u, $acts), $us)) : '<p class="muted">' . $empty . '</p>';
    $log = db()->query('SELECT * FROM log ORDER BY ts DESC LIMIT 25')->fetchAll();
    $pend = $by('pending'); $appr = $by('approved'); $off = array_merge($by('declined'), $by('suspended'));
    page('Admissions', '<div class="adm"><p class="muted" style="margin:0 0 6px">Admissions · 11:11</p><h1>Access requests</h1>' . ($flash ? '<p class="ok" role="status">' . e($flash) . '</p>' : '')
        . '<div class="kpis"><div class="kpi"><b>' . count($pend) . '</b><span>Waiting for review</span></div><div class="kpi"><b>' . count($appr) . '</b><span>Members</span></div><div class="kpi"><b>' . count($off) . '</b><span>Declined or suspended</span></div></div>'
        . (mail_on() ? '' : '<p class="err" role="note"><b>Email is not set up,</b> so Sidus cannot check that applicants own the address they typed. Someone could apply in another person’s name. Before approving, check each person yourself (their company’s website, a phone call). Set <code>mail_from</code> and <code>site_url</code> in config.php to turn on email confirmation.</p>')
        . '<p class="muted" style="margin:0 0 14px;font-size:14px">Sales agents can change only the films they added themselves. Check the company before approving one.</p>'
        . '<div class="panel"><h2>Waiting for review</h2>' . $list($pend, [['approve', 'Approve', true], ['decline', 'Decline', false]], 'Nothing waiting.') . '</div>'
        . '<div class="panel"><h2>Members by kind of account</h2>' . $sum($appr) . $grouped($appr, [['suspend', 'Suspend access', false]], 'No members yet.') . '</div>'
        . '<div class="panel"><h2>Declined or suspended</h2>' . $list($off, [['approve', 'Approve', false], ['remove', 'Remove and delete details', false]], 'Nobody.') . '</div>'
        . (function () { $c = s3_cfg(); $dir = files_dir(); $free = @disk_free_space($dir); $form = fn(string $do, string $label) => '<form method="post" action="/admin" style="display:inline">' . csrf_field() . '<button class="btn sm" name="do" value="' . $do . '">' . $label . '</button></form>';
            return '<div class="panel" id="storage"><h2>Storage</h2>'
            . '<div class="row"><p><b>Documents, stills and press packs</b> are kept in the data folder, outside the website' . (is_writable($dir) ? '' : ' <span class="pill" style="color:var(--bad)">not writable</span>') . ($free ? ' · ' . round($free / 1073741824, 1) . ' GB free' : '') . '.</p></div>'
            . '<div class="row"><p><b>Screeners</b> ' . ($c ? 'go to Object Storage: bucket ' . e($c['bucket']) . ' at ' . e($c['endpoint']) . '.' : 'go to the data folder too, up to ' . round(php_limit() / MBYTE) . ' MB each. Real screeners are larger: set up Object Storage in config.php.') . '</p>'
            . ($c ? '<form method="post" action="/admin">' . csrf_field() . '<button class="btn sm" name="do" value="s3check">Check the connection</button><button class="btn sm" name="do" value="s3cors">Allow uploads from this site</button></form>' : '') . '</div></div>'; })()
        . '<div class="panel"><h2>Activity log</h2>' . implode('', array_map(fn($l) => '<div class="row"><p><span class="muted">' . e(date('j M, H:i', (int) $l['ts'])) . '</span> ' . e($l['who']) . ' ' . e($l['what']) . ' <span class="muted">· ' . e($l['ip']) . '</span></p></div>', $log)) . '</div>'
        . '<p><a class="btn" href="/">Open Sidus</a></p></div>', 'desk');
    exit;
}

/* ---------- anything else that is not the front door goes back to it ---------- */
if ($path !== '' && $path !== 'index.php') go('/');

/* ---------- front door ---------- */
if (!$me) {
    if (!$hasAdmin && strlen((string) $CFG['setup_token']) >= 20) go('/setup');
    page('Welcome', '<div class="door"><div class="plate">' . SCENE . '</div><div class="hero"><p class="lab">Private screenings for the industry</p><h1>Actors from everywhere in the world, and the international films they’re in.</h1><p>A private screening room for casting directors, buyers, programmers, sales agents, talent agents and press.</p><div class="cta"><a class="btn pri" href="/request">Request access</a><a class="btn" href="/login">Log in</a></div></div></div>', 'gate');
    exit;
}

/* ---------- the application, for approved members only ---------- */
$app = @file_get_contents(__DIR__ . '/app.html');
if ($app === false) { http_response_code(500); echo 'app.html is missing.'; exit; }
$nonce = base64_encode(random_bytes(18));
$s3 = s3_cfg(); $s3o = $s3 ? ' ' . s3_origin($s3) : '';
$boot = json_encode(['email' => $me['email'], 'name' => $me['name'], 'company' => $me['company'], 'role' => $me['role'], 'csrf' => csrf(), 's3' => (bool) $s3, 'maxUpload' => php_limit(), 'sample' => (bool) $CFG['sample_content']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
security_headers("default-src 'none'; script-src 'nonce-$nonce'; style-src 'unsafe-inline'; font-src 'self'; img-src data: blob: 'self'; media-src 'self' blob:$s3o; connect-src 'self'$s3o; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Content-Type: text/html; charset=UTF-8');
echo str_replace(['<!--SIDUS_BOOT-->', '__SIDUS_NONCE__'], ['<script nonce="' . $nonce . '">window.SIDUS_USER=' . $boot . ';</script>', $nonce], $app);
