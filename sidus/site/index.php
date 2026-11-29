<?php
declare(strict_types=1);
/* Sidus by 11:11: server gate.
   Every request comes through this file. Sign-in, access requests and approvals are checked here, on the server,
   and the application (app.html) is only ever sent to a signed-in, approved member. */

$CFG = array_merge([
    'data_dir'     => __DIR__ . '/data', // database and sessions; safest outside the web folder, e.g. dirname(__DIR__) . '/sidus-data'
    'setup_token'  => '',                // one-time code for creating the first 11:11 admin at /setup
    'site_name'    => 'Sidus by 11:11',
    'site_url'     => '',                // e.g. https://sidus.1111masterclass.com (used in emails)
    'mail_from'    => '',                // e.g. no-reply@1111masterclass.com; empty = no emails are sent
    'notify'       => '',                // who hears about new applications
    'contact'      => '',                // shown on the request page for privacy questions
    'idle_minutes' => 120,               // signed out after this long without activity
    'max_hours'    => 12,                // signed out after this long whatever happens
], is_file(__DIR__ . '/config.php') ? (array) require __DIR__ . '/config.php' : []);
foreach (['data_dir' => 'SIDUS_DATA', 'setup_token' => 'SIDUS_SETUP_TOKEN'] as $k => $env) {
    if (getenv($env)) $CFG[$k] = getenv($env);
}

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

const ROLES = ['voter' => 'Awards voter', 'programmer' => 'Festival programmer', 'buyer' => 'Acquisitions buyer', 'press' => 'Press & critics', 'casting' => 'Casting director', 'rights' => 'Sales agent', 'agent' => 'Talent agent', 'pr' => 'Publicist / PR', 'actor' => 'Actor'];
const DUMMY_HASH = '$2y$10$.vGA1O9wmRjrwAVXD98HNOgsNpDczlqm3Jq7KnEd1rVAGv3Fykk1a';

function e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function https(): bool { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'); }
function ip(): string { return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'); }
function go(string $to): void { header('Location: ' . $to, true, 303); exit; }
function post(string $k, int $max = 600): string { $v = trim((string) ($_POST[$k] ?? '')); return function_exists('mb_substr') ? mb_substr($v, 0, $max) : substr($v, 0, $max); }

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
    return $pdo;
}
function user(string $email): ?array { $st = db()->prepare('SELECT * FROM users WHERE email = ?'); $st->execute([strtolower($email)]); return $st->fetch() ?: null; }
function hits(string $k, int $window): int { $st = db()->prepare('SELECT COUNT(*) FROM attempts WHERE k = ? AND ts > ?'); $st->execute([$k, time() - $window]); return (int) $st->fetchColumn(); }
function hit(string $k): void {
    db()->prepare('INSERT INTO attempts (k, ts) VALUES (?, ?)')->execute([$k, time()]);
    if (random_int(1, 40) === 1) db()->prepare('DELETE FROM attempts WHERE ts < ?')->execute([time() - 86400]);
}
function audit(string $who, string $what): void { db()->prepare('INSERT INTO log (ts, who, what, ip) VALUES (?, ?, ?, ?)')->execute([time(), $who, $what, ip()]); }
function site_url(): string {
    global $CFG;
    if ($CFG['site_url']) return rtrim($CFG['site_url'], '/');
    $h = (string) ($_SERVER['HTTP_HOST'] ?? '');
    return preg_match('/^[a-z0-9.-]+(:\d+)?$/i', $h) ? (https() ? 'https://' : 'http://') . $h : '';
}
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
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="robots" content="noindex, nofollow"><meta name="theme-color" content="#0a0a0b"><title>' . e($title) . ' · Sidus by 11:11</title>'
        . '<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 24 24%27%3E%3Crect width=%2724%27 height=%2724%27 rx=%275%27 fill=%27%230a0a0b%27/%3E%3Cpath transform=%27translate(4 4) scale(.667)%27 fill=%27%233d7bff%27 d=%27M12 0c.8 7 4.2 10.6 12 12-7.8 1.4-11.2 5-12 12-.8-7-4.2-10.6-12-12C7.8 10.6 11.2 7 12 0z%27/%3E%3C/svg%3E"><style>' . (string) @file_get_contents(__DIR__ . '/fonts/fonts.css') . CSS . '</style></head>'
        . '<body class="' . e($class) . '"><header class="top"><a class="logo" href="/">' . STAR . '<span>SIDUS</span><small>by 11:11</small></a>' . $nav . '</header><main>' . $body . '</main>'
        . '<footer>Private platform for accredited film and television professionals. Content is confidential and marked to each viewer.</footer></body></html>';
}

const CSS = <<<'CSS'
:root{color-scheme:dark;--bg:#0a0a0b;--bg2:#17171a;--line:#34343a;--ink:#fff;--mute:#a9a9b2;--acc:#3d7bff;--g:max(4vw,16px)}
*{box-sizing:border-box;min-width:0}
html,body{margin:0;background:var(--bg)}
body{color:var(--ink);font:16px/1.5 Inter,'Helvetica Neue',Arial,sans-serif;min-height:100svh;display:flex;flex-direction:column;-webkit-font-smoothing:antialiased}
a{color:#fff}
h1,h2{margin:0 0 10px;font-family:Didot,'Bodoni Moda','Bodoni 72',Georgia,serif;font-weight:700;line-height:1.06;letter-spacing:0}
.muted{color:var(--mute)}
.top{position:relative;z-index:2;display:flex;justify-content:space-between;align-items:center;gap:12px;padding:calc(env(safe-area-inset-top,0px) + 16px) var(--g) 12px}
.top form{margin:0}
.logo{display:flex;align-items:center;gap:7px;font-family:Didot,'Bodoni Moda','Bodoni 72',Georgia,serif;font-weight:700;font-size:25px;letter-spacing:.14em;color:var(--acc);text-decoration:none}
.logo small{font-size:12px;font-weight:500;letter-spacing:.02em;color:#d0d0d6;align-self:flex-end;margin:0 0 4px 1px}
main{position:relative;z-index:1;flex:1;display:grid;place-items:center;padding:24px var(--g) 48px}
footer{position:relative;z-index:1;padding:16px var(--g) calc(24px + env(safe-area-inset-bottom,0px));color:#808088;font-size:12.5px}
.btn{display:inline-flex;align-items:center;justify-content:center;min-height:46px;padding:0 24px;border-radius:6px;border:0;background:#6d6d74b3;color:#fff;font:600 16px Inter,Arial,sans-serif;text-decoration:none;cursor:pointer;white-space:nowrap}
.btn.pri{background:#fff;color:#000}
.btn.sm{min-height:36px;padding:0 14px;font-size:14px}
.btn:focus-visible,input:focus-visible,select:focus-visible,textarea:focus-visible{outline:2px solid #fff;outline-offset:2px}
.card{width:min(100%,460px);background:#17171aee;border-radius:10px;padding:clamp(22px,4vw,36px)}
.card.wide{width:min(100%,640px)}
.card h1{font-size:30px}
form.f{display:grid;gap:14px;margin-top:18px}
label{display:grid;gap:5px;font-size:13px;font-weight:600;color:var(--mute)}
input,select,textarea{width:100%;min-height:46px;padding:10px 12px;border:1px solid #5a5a62;border-radius:4px;background:#101012;color:#fff;font:16px Inter,Arial,sans-serif}
textarea{min-height:84px;resize:vertical}
.two{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:14px}
@media(max-width:560px){.two{grid-template-columns:1fr}}
.chk{display:flex;gap:10px;align-items:flex-start;color:#fff;font-weight:400;font-size:14px}
.chk input{flex:none;width:20px;min-height:20px;height:20px;margin-top:1px;accent-color:var(--acc)}
.err{background:#3a1410;border-left:3px solid #ff6b57;padding:10px 14px;border-radius:0 4px 4px 0;font-size:14.5px;margin:14px 0 0}
.ok{background:#10233f;border-left:3px solid var(--acc);padding:10px 14px;border-radius:0 4px 4px 0;font-size:14.5px;margin:14px 0 0}
.small{font-size:13px;color:var(--mute);margin:14px 0 0}
.scene{position:fixed;inset:0;width:100%;height:100%;z-index:0}
.shade{position:fixed;inset:0;z-index:0;background:linear-gradient(0deg,#0a0a0b 4%,#0a0a0b99 42%,#0a0a0b40 100%)}
.hero{position:relative;z-index:1;justify-self:start;align-self:end;max-width:820px}
.hero h1{font-size:clamp(34px,5.6vw,70px);text-shadow:0 2px 20px #0008}
.hero p{font-size:clamp(16px,1.6vw,20px);color:#e0e0e4;max-width:56ch;margin:16px 0 26px}
.cta{display:flex;flex-wrap:wrap;gap:10px}
.adm{width:min(100%,980px);align-self:start}
.adm h1{font-size:clamp(30px,4vw,44px)}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(8em,1fr));gap:1px;background:var(--line);border-radius:8px;overflow:hidden;margin:18px 0 24px}
.kpi{background:var(--bg2);padding:14px 16px}
.kpi b{display:block;font-family:Didot,'Bodoni Moda','Bodoni 72',Georgia,serif;font-size:34px;font-weight:700;line-height:1.1}
.kpi span{color:var(--mute);font-size:13px}
.panel{background:var(--bg2);border-radius:8px;padding:18px;margin-bottom:20px}
.panel h2{font-size:18px;font-weight:600;letter-spacing:0}
.row{display:grid;gap:6px;padding:14px 0;border-top:1px solid #ffffff14}
.row p{margin:0;font-size:14.5px;overflow-wrap:anywhere}
.row form{display:flex;gap:6px;flex-wrap:wrap;margin:4px 0 0}
.pill{display:inline-block;padding:1px 9px;border-radius:99px;font-size:12px;font-weight:600;background:#ffffff1a}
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
session_name(https() ? '__Host-sidus' : 'sidus'); // the __Host- prefix ties the cookie to this exact site over HTTPS
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => https(), 'httponly' => true, 'samesite' => 'Lax']);
session_start();

$path = trim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$me = member();
$hasAdmin = (int) db()->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() > 0;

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
            db()->prepare("INSERT INTO users (email, name, company, role, country, link, note, pw, status, created, decided, decided_by) VALUES (?, ?, '11:11', 'admin', '', '', '', ?, 'approved', ?, ?, 'setup')")->execute([$email, $name, password_hash($pw, PASSWORD_DEFAULT), time(), time()]);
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
        $kE = 'login:' . sha1($email); $kI = 'ip:' . ip();
        if (hits($kE, 900) >= 5 || hits($kI, 900) >= 30) {
            $err = 'Too many attempts. Please wait 15 minutes and try again.';
            if (hits($kE, 900) === 5 && hits('lockmark:' . sha1($email), 900) === 0) { hit('lockmark:' . sha1($email)); audit($email, 'locked out after repeated wrong passwords'); }
        } else {
            $u = user($email);
            $good = password_verify($pw, $u['pw'] ?? DUMMY_HASH) && $u;
            if ($good && $u['status'] === 'approved') {
                session_regenerate_id(true);
                $_SESSION = ['email' => $u['email'], 't0' => time(), 't' => time()];
                db()->prepare('UPDATE users SET last_login = ? WHERE email = ?')->execute([time(), $u['email']]);
                audit($u['email'], 'signed in');
                go($u['role'] === 'admin' ? '/admin' : '/');
            }
            hit($kE); hit($kI);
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
        $f = ['name' => post('name', 80), 'email' => strtolower(post('email', 190)), 'company' => post('company', 80), 'role' => post('role', 20), 'country' => post('country', 60), 'link' => post('link', 200), 'note' => post('note', 600)];
        $pw = (string) ($_POST['pw'] ?? '');
        if (hits('req:' . ip(), 3600) >= 5) $err = 'Too many requests from this connection. Please try again in an hour.';
        elseif (strlen($f['name']) < 2 || !filter_var($f['email'], FILTER_VALIDATE_EMAIL) || $f['company'] === '' || $f['country'] === '') $err = 'Please fill in your name, a valid work email, your company and your country.';
        elseif (!isset(ROLES[$f['role']])) $err = 'Please choose the role you are applying as.';
        elseif (strlen($pw) < 10 || strlen($pw) > 200) $err = 'Choose a password of at least 10 characters.';
        elseif ($pw !== (string) ($_POST['pw2'] ?? '')) $err = 'The two passwords are different.';
        elseif (empty($_POST['terms'])) $err = 'Please confirm that you work in the industry and accept the confidentiality terms.';
        else {
            hit('req:' . ip());
            if (!user($f['email'])) { // an existing address gets the same answer, so the form cannot be used to find out who is a member
                db()->prepare("INSERT INTO users (email, name, company, role, country, link, note, pw, status, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)")->execute([$f['email'], $f['name'], $f['company'], $f['role'], $f['country'], $f['link'], $f['note'], password_hash($pw, PASSWORD_DEFAULT), time()]);
                audit($f['email'], 'requested access as ' . $f['role']);
                send((string) $CFG['notify'], 'Sidus: new access request from ' . $f['name'], $f['name'] . ' (' . ROLES[$f['role']] . ', ' . $f['company'] . ', ' . $f['country'] . ") has requested access.\n\nReview it: " . site_url() . '/admin');
            }
            $done = true;
        }
    }
    if ($done) {
        page('Request received', '<div class="card"><h1>Request received</h1><p>Thank you. The 11:11 team reviews every request by hand.</p><p class="muted">Once you are approved, log in with the email and password you just chose.</p><p><a class="btn pri" href="/">Back to Sidus</a></p></div>', 'gate');
        exit;
    }
    $v = fn(string $k) => e(post($k, 600));
    $opts = ''; foreach (ROLES as $k => $l) $opts .= '<option value="' . $k . '"' . (post('role', 20) === $k ? ' selected' : '') . '>' . e($l) . '</option>';
    page('Request access', '<div class="card wide"><h1>Request access</h1><p class="muted">Sidus is open to people working in film and television. Tell us who you are and the 11:11 team will review your request.</p>' . ($err ? '<p class="err" role="alert">' . e($err) . '</p>' : '')
        . '<form class="f" method="post" action="/request">' . csrf_field()
        . '<div class="two"><label>Full name <input name="name" required maxlength="80" autocomplete="name" value="' . $v('name') . '"></label><label>Work email <input name="email" type="email" required maxlength="190" autocomplete="email" value="' . $v('email') . '"></label></div>'
        . '<div class="two"><label>Company or organisation <input name="company" required maxlength="80" autocomplete="organization" value="' . $v('company') . '"></label><label>I am applying as <select name="role" required>' . $opts . '</select></label></div>'
        . '<div class="two"><label>Country <input name="country" required maxlength="60" autocomplete="country-name" value="' . $v('country') . '"></label><label>Professional link, optional <input name="link" maxlength="200" placeholder="Company site, IMDb or LinkedIn page" value="' . $v('link') . '"></label></div>'
        . '<label>What brings you to Sidus? <textarea name="note" maxlength="600">' . $v('note') . '</textarea></label>'
        . '<div class="two"><label>Choose a password, at least 10 characters <input name="pw" type="password" required minlength="10" autocomplete="new-password"></label><label>Password again <input name="pw2" type="password" required autocomplete="new-password"></label></div>'
        . '<label class="chk"><input type="checkbox" name="terms" value="1" required> <span>I work in the film or television industry. I will not share my access, and I will not record or pass on anything I watch here.</span></label>'
        . '<button class="btn pri">Send request</button></form>'
        . '<p class="small">We keep what you enter here only to decide on your request and to run your account. It is seen by the 11:11 team and nobody else. To have it removed' . ($CFG['contact'] ? ', write to ' . e((string) $CFG['contact']) : ', contact the 11:11 team') . '.</p><p class="small">Already a member? <a href="/login">Log in</a>.</p></div>', 'gate');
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
        if ($t && $t['role'] !== 'admin') {
            $set = ['approve' => 'approved', 'decline' => 'declined', 'suspend' => 'suspended'][$do] ?? null;
            if ($set) {
                db()->prepare('UPDATE users SET status = ?, decided = ?, decided_by = ? WHERE email = ?')->execute([$set, time(), $me['email'], $t['email']]);
                audit($me['email'], $do . ' ' . $t['email']);
                if ($set === 'approved') send($t['email'], 'Your access to Sidus is approved', 'Hello ' . $t['name'] . ",\n\nYour request to join Sidus by 11:11 has been approved. Log in with the email and password you chose:\n" . site_url() . "/login\n\nThe 11:11 team");
                $flash = $t['name'] . ': ' . $set . '.';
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
        return '<div class="row"><p><b>' . e($u['name']) . '</b> <span class="muted">' . e(ROLES[$u['role']] ?? $u['role']) . ' · ' . e($u['company']) . ' · ' . e($u['country']) . '</span></p>'
            . ($u['note'] ? '<p>“' . e($u['note']) . '”</p>' : '') . '<p class="muted">' . e($u['email']) . ($u['link'] ? ' · ' . e($u['link']) : '') . ' · requested ' . e(date('j M Y, H:i', (int) $u['created'])) . ($u['last_login'] ? ' · last login ' . e(date('j M Y', (int) $u['last_login'])) : '') . '</p>'
            . '<form method="post" action="/admin">' . csrf_field() . '<input type="hidden" name="email" value="' . e($u['email']) . '">' . $b . '</form></div>';
    };
    $list = fn(array $us, array $acts, string $empty) => $us ? implode('', array_map(fn($u) => $card($u, $acts), $us)) : '<p class="muted">' . $empty . '</p>';
    $log = db()->query('SELECT * FROM log ORDER BY ts DESC LIMIT 25')->fetchAll();
    $pend = $by('pending'); $appr = $by('approved'); $off = array_merge($by('declined'), $by('suspended'));
    page('Admissions', '<div class="adm"><p class="muted" style="margin:0 0 6px">Admissions · 11:11</p><h1>Access requests</h1>' . ($flash ? '<p class="ok" role="status">' . e($flash) . '</p>' : '')
        . '<div class="kpis"><div class="kpi"><b>' . count($pend) . '</b><span>Waiting for review</span></div><div class="kpi"><b>' . count($appr) . '</b><span>Members</span></div><div class="kpi"><b>' . count($off) . '</b><span>Declined or suspended</span></div></div>'
        . '<div class="panel"><h2>Waiting for review</h2>' . $list($pend, [['approve', 'Approve', true], ['decline', 'Decline', false]], 'Nothing waiting.') . '</div>'
        . '<div class="panel"><h2>Members</h2>' . $list($appr, [['suspend', 'Suspend access', false]], 'No members yet.') . '</div>'
        . '<div class="panel"><h2>Declined or suspended</h2>' . $list($off, [['approve', 'Approve', false], ['remove', 'Remove and delete details', false]], 'Nobody.') . '</div>'
        . '<div class="panel"><h2>Activity log</h2>' . implode('', array_map(fn($l) => '<div class="row"><p><span class="muted">' . e(date('j M, H:i', (int) $l['ts'])) . '</span> ' . e($l['who']) . ' ' . e($l['what']) . ' <span class="muted">· ' . e($l['ip']) . '</span></p></div>', $log)) . '</div>'
        . '<p><a class="btn" href="/">Open Sidus</a></p></div>');
    exit;
}

/* ---------- anything else that is not the front door goes back to it ---------- */
if ($path !== '' && $path !== 'index.php') go('/');

/* ---------- front door ---------- */
if (!$me) {
    if (!$hasAdmin && strlen((string) $CFG['setup_token']) >= 20) go('/setup');
    page('Welcome', SCENE . '<div class="shade"></div><div class="hero"><h1>Actors from everywhere in the world, and the international films they’re in.</h1><p>A private streaming platform for casting directors, buyers, programmers, sales agents, talent agents and press.</p><div class="cta"><a class="btn pri" href="/request">Request access</a><a class="btn" href="/login">Log in</a></div></div>', 'gate');
    exit;
}

/* ---------- the application, for approved members only ---------- */
$app = @file_get_contents(__DIR__ . '/app.html');
if ($app === false) { http_response_code(500); echo 'app.html is missing.'; exit; }
$nonce = base64_encode(random_bytes(18));
$boot = json_encode(['email' => $me['email'], 'name' => $me['name'], 'company' => $me['company'], 'role' => $me['role'], 'csrf' => csrf()], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
security_headers("default-src 'none'; script-src 'nonce-$nonce'; style-src 'unsafe-inline'; font-src 'self'; img-src data: blob:; media-src blob:; connect-src 'none'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Content-Type: text/html; charset=UTF-8');
echo str_replace(['<!--SIDUS_BOOT-->', '__SIDUS_NONCE__'], ['<script nonce="' . $nonce . '">window.SIDUS_USER=' . $boot . ';</script>', $nonce], $app);
