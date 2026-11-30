<?php
declare(strict_types=1);
/* Sidus by 11:11: films, their files and their approval, kept on the server.
   Every rule is checked here, whatever the page in the browser says:
   - only sales agents add films, and only their own company's films can be changed by them;
   - a film reaches members only after the 11:11 team approves it, and only with complete proof
     (that the film exists, that the sales agent holds the rights, and their signed confirmation);
   - proof documents are seen only by the 11:11 team and the film's own sales agent;
   - other files (screener, stills, press pack) only by members the sales agent opened the film to.
   Small files are kept in the data folder, outside the web folder. Screeners can go to Object Storage (see s3.php).
   Loaded by index.php only; requesting this file directly does nothing. */
if (!defined('SIDUS')) { http_response_code(404); exit; }

const T_REGIONS = ['europe', 'asia', 'americas', 'africa'];
const T_GEN = ['drama', 'thrill', 'doc', 'comedy', 'family'];
const T_COLL = ['fyc', 'festival', 'market', 'series'];
const T_KINDS = ['Feature', 'Documentary', 'Animation', 'Series', 'Short'];
const T_MOTIFS = ['sun', 'orbit', 'peaks', 'waves', 'rooms', 'bird', 'lantern', 'figure'];
const T_PAL = ['ember', 'tide', 'moss', 'rose', 'gold', 'ice', 'clay', 'mono'];
const T_SUBS = ['en', 'fr', 'es', 'de', 'pt'];
const T_WATCH = ['voter', 'programmer', 'buyer', 'press', 'casting'];
const T_BASIS = ['producer', 'sales', 'distributor', 'other'];
const MBYTE = 1048576;
/* category => [most files per film, largest file in bytes, what it may be] */
const UPLOADS = [
    'screener' => [1, 200 * 1024 * MBYTE, 'video'],
    'art'      => [1, 50 * MBYTE, 'image'],
    'poster'   => [1, 50 * MBYTE, 'image'],
    'stills'   => [6, 40 * MBYTE, 'image'],
    'press'    => [1, 50 * MBYTE, 'pdf'],
    'release'  => [1, 30 * MBYTE, 'pdf'],
    'exist'    => [5, 30 * MBYTE, 'doc'],
    'rights'   => [5, 30 * MBYTE, 'doc'],
];
const PRIVATE_CATS = ['exist', 'rights'];
/* pictures must be HD: [smallest width, smallest height, smallest long side, how to say it] */
const HD_MIN = ['art' => [1920, 0, 0, 'at least 1920 px wide'], 'poster' => [1000, 1500, 0, 'at least 1000 × 1500 px'], 'stills' => [0, 0, 1920, 'at least 1920 px on the long side']];
function hd_problem(string $cat, string $file): string {
    if (!isset(HD_MIN[$cat])) return '';
    $s = @getimagesize($file); if (!$s) return 'This picture could not be read.';
    [$w, $h] = [(int) $s[0], (int) $s[1]]; [$mw, $mh, $ml, $say] = HD_MIN[$cat];
    return $w >= $mw && $h >= $mh && max($w, $h) >= $ml ? '' : "This picture is $w × $h px. It must be HD: $say.";
}

function api_out(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function api_fail(string $msg, int $code = 400): void { api_out(['error' => $msg], $code); }
function api_body(): array {
    $raw = (string) file_get_contents('php://input', false, null, 0, 8 * MBYTE);
    $j = json_decode($raw, true);
    if (!is_array($j)) api_fail('The request could not be read.');
    return $j;
}
function str_cut($v, int $max): string {
    $s = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', is_scalar($v) ? (string) $v : '') ?? '');
    return function_exists('mb_substr') ? mb_substr($s, 0, $max) : substr($s, 0, $max);
}
function one_of($v, array $allowed, string $default): string { return in_array($v, $allowed, true) ? $v : $default; }
function a_date($v): string { $s = is_string($v) ? $v : ''; return preg_match('/^\d{4}-\d\d-\d\d$/', $s) && strtotime($s) ? $s : ''; }
function a_https($v, int $max = 300): string { $s = str_cut($v, $max); return preg_match('#^https://[^\s<>"\']+$#', $s) ? $s : ''; }
function rows_of($v, int $maxRows, array $widths): array {
    $out = [];
    foreach (array_slice(is_array($v) ? $v : [], 0, $maxRows) as $r) {
        if (!is_array($r)) continue;
        $row = []; foreach ($widths as $i => $w) $row[] = str_cut($r[$i] ?? '', $w);
        if ($row[0] !== '') $out[] = $row;
    }
    return $out;
}
function a_image($v, string $old = ''): string {
    if (is_string($v) && strpos($v, '/api/art/') === 0) return $old; // unchanged: the page sends back the address it was given
    return is_string($v) && strlen($v) <= 3000000 && preg_match('#^data:image/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+$#', $v) ? $v : '';
}

function title_row(string $id): ?array {
    $st = db()->prepare('SELECT * FROM titles WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(); if (!$r) return null;
    $r['data'] = json_decode((string) $r['data'], true) ?: [];
    return $r;
}
function files_of(string $id, bool $doneOnly = true): array {
    $st = db()->prepare('SELECT * FROM files WHERE title_id = ?' . ($doneOnly ? ' AND done = 1' : '') . ' ORDER BY created'); $st->execute([$id]);
    return $st->fetchAll();
}
function file_row(string $k): ?array { $st = db()->prepare('SELECT * FROM files WHERE k = ?'); $st->execute([$k]); return $st->fetch() ?: null; }
/* A film belongs to the sales agent who added it. Sharing a company's films between colleagues needs organisations
   checked by 11:11 (not built yet): a company name typed by an applicant proves nothing. */
function can_edit(?array $row, array $me): bool { return $me['role'] === 'admin' || ($row && $me['role'] === 'rights' && (string) $row['owner'] === (string) $me['email']); }
function can_watch(array $row, array $me): bool {
    if (can_edit($row, $me)) return true;
    $d = $row['data'];
    if ($row['status'] !== 'live' || (($d['expires'] ?? '') !== '' && $d['expires'] < date('Y-m-d'))) return false;
    $a = $d['access'] ?? [];
    if (($a['mode'] ?? '') === 'all') return true;
    if (($a['mode'] ?? '') === 'roles' && in_array($me['role'], $a['roles'] ?? [], true)) return true;
    $e = strtolower((string) $me['email']);
    foreach ($a['invites'] ?? [] as $x) { $x = strtolower(trim((string) $x)); if ($x !== '' && ($x === $e || ($x[0] === '@' && substr($e, -strlen($x)) === $x))) return true; }
    return false;
}
function proof_state(array $d, array $files): array {
    $n = array_count_values(array_column($files, 'cat'));
    $p = $d['proof'] ?? [];
    $r = ['exist' => count($p['links'] ?? []) + ($n['exist'] ?? 0) > 0, 'rights' => ($n['rights'] ?? 0) > 0 && in_array($p['basis'] ?? '', T_BASIS, true), 'declared' => !empty($p['at'])];
    $r['ok'] = $r['exist'] && $r['rights'] && $r['declared'];
    return $r;
}
function proof_message(array $s): string {
    if (!$s['exist']) return 'Add a link or a document showing that the film exists.';
    if (!$s['rights']) return 'Add a document showing your rights, and say what your rights are.';
    return 'Tick the confirmation before sending the film to 11:11.';
}

/* Everything a sales agent may set on a film, checked and trimmed. The server decides the rest. */
function clean_title(array $t, ?array $old, array $me): array {
    $o = $old ?? [];
    $cast = [];
    foreach (array_slice(is_array($t['castList'] ?? null) ? $t['castList'] : [], 0, 40) as $c) {
        if (!is_array($c)) continue;
        $name = str_cut($c['name'] ?? '', 80); if ($name === '') continue;
        $cast[] = ['name' => $name, 'role' => str_cut($c['role'] ?? '', 80), 'agent' => str_cut($c['agent'] ?? '', 100)];
    }
    if (!$cast) foreach (array_slice(array_filter(array_map('trim', explode(',', str_cut($t['cast'] ?? '', 400)))), 0, 40) as $n) $cast[] = ['name' => str_cut($n, 80), 'role' => '', 'agent' => ''];
    $cats = array_values(array_unique(array_filter(array_map(fn($c) => str_cut($c, 80), array_slice(is_array($t['cats'] ?? null) ? $t['cats'] : [], 0, 12)))));
    $noms = [];
    foreach ((is_array($t['noms'] ?? null) ? $t['noms'] : []) as $c => $n) if (in_array($c, $cats, true) && str_cut($n, 80) !== '') $noms[$c] = str_cut($n, 80);
    $acc = is_array($t['access'] ?? null) ? $t['access'] : [];
    $invites = [];
    foreach (array_slice(is_array($acc['invites'] ?? null) ? $acc['invites'] : [], 0, 300) as $x) { $x = strtolower(str_cut($x, 120)); if (filter_var($x, FILTER_VALIDATE_EMAIL) || preg_match('/^@[a-z0-9.-]+\.[a-z]{2,}$/', $x)) $invites[] = $x; }
    $links = [];
    foreach (array_slice(is_array($t['proof']['links'] ?? null) ? $t['proof']['links'] : [], 0, 8) as $l) if (($l = a_https($l)) !== '') $links[] = $l;
    $declared = !empty($t['proof']['declared']);
    $pOld = $o['proof'] ?? [];
    $d = [
        'title' => str_cut($t['title'] ?? '', 60), 'orig' => str_cut($t['orig'] ?? '', 80), 'country' => str_cut($t['country'] ?? '', 40),
        'region' => one_of($t['region'] ?? '', T_REGIONS, 'europe'), 'lang' => str_cut($t['lang'] ?? '', 60) ?: 'Original language',
        'subs' => array_values(array_intersect(T_SUBS, is_array($t['subs'] ?? null) ? $t['subs'] : [])),
        'kind' => one_of($t['kind'] ?? '', T_KINDS, 'Feature'), 'genre' => str_cut($t['genre'] ?? '', 40), 'g' => one_of($t['g'] ?? '', T_GEN, 'drama'), 'coll' => one_of($t['coll'] ?? '', T_COLL, 'fyc'),
        'year' => max(1900, min(2100, (int) ($t['year'] ?? date('Y')))), 'runtime' => max(1, min(600, (int) ($t['runtime'] ?? 90))),
        'motif' => one_of($t['motif'] ?? '', T_MOTIFS, 'sun'), 'pal' => one_of($t['pal'] ?? '', T_PAL, 'ember'),
        'img' => a_image($t['img'] ?? '', (string) ($o['img'] ?? '')), 'poster' => a_image($t['poster'] ?? '', (string) ($o['poster'] ?? '')),
        'logline' => str_cut($t['logline'] ?? '', 200), 'synopsis' => str_cut($t['synopsis'] ?? '', 3000),
        'director' => str_cut($t['director'] ?? '', 160), 'castList' => $cast, 'cast' => implode(', ', array_column($cast, 'name')),
        'crew' => rows_of($t['crew'] ?? [], 20, [40, 80]), 'castingBy' => str_cut($t['castingBy'] ?? '', 160), 'castingNote' => str_cut($t['castingNote'] ?? '', 1200),
        'annHead' => str_cut($t['annHead'] ?? '', 120), 'annDate' => a_date($t['annDate'] ?? ''), 'annText' => str_cut($t['annText'] ?? '', 600),
        'pressNote' => str_cut($t['pressNote'] ?? '', 900), 'pressUrl' => a_https($t['pressUrl'] ?? '', 200), 'trailer' => a_https($t['trailer'] ?? '', 300),
        'pressContact' => str_cut($t['pressContact'] ?? '', 160), 'embargo' => a_date($t['embargo'] ?? ''),
        'fests' => rows_of($t['fests'] ?? [], 20, [80, 60, 4, 60]), 'box' => rows_of($t['box'] ?? [], 40, [40, 10, 20, 20]),
        'cats' => $cats, 'noms' => (object) $noms,
        'access' => ['mode' => one_of($acc['mode'] ?? '', ['all', 'roles', 'invite'], 'roles'), 'roles' => array_values(array_intersect(T_WATCH, is_array($acc['roles'] ?? null) ? $acc['roles'] : [])), 'invites' => $invites],
        'expires' => a_date($t['expires'] ?? '') ?: date('Y-m-d', time() + 30 * 86400), 'maxPlays' => max(0, min(20, (int) ($t['maxPlays'] ?? 3))), 'nda' => !empty($t['nda']),
        'proof' => ['links' => $links, 'basis' => one_of($t['proof']['basis'] ?? '', T_BASIS, ''), 'holder' => str_cut($t['proof']['holder'] ?? '', 100),
            'at' => $declared ? ((int) ($pOld['at'] ?? 0) ?: time() * 1000) : 0, 'by' => $declared ? ((string) ($pOld['by'] ?? '') ?: $me['email']) : ''],
    ];
    foreach (['added', 'proofAsk', 'resent', 'changed'] as $k) if (isset($o[$k])) $d[$k] = $o[$k]; // set by the server, never by the browser
    return $d;
}

/* A film as one member is allowed to see it. */
function title_out(array $row, array $me): array {
    $full = can_edit($row, $me);
    $files = files_of($row['id']);
    $up = [];
    foreach (array_keys(UPLOADS) as $c) if ($full || !in_array($c, PRIVATE_CATS, true)) $up[$c] = []; // members are not even told that proof exists
    foreach ($files as $f) if ($full || !in_array($f['cat'], PRIVATE_CATS, true)) $up[$f['cat']][] = ['k' => $f['k'], 'name' => $f['name'], 'size' => (int) $f['size'], 'type' => $f['type'], 'at' => (int) $f['created'] * 1000];
    $watch = can_watch($row, $me);
    if (!$full && !$watch) foreach ($up as $c => $l) $up[$c] = []; // members it is not opened to learn nothing about its files
    $t = $row['data'] + ['added' => date('Y-m-d', (int) $row['created'])];
    foreach (['img', 'poster'] as $k) if (!empty($t[$k])) $t[$k] = '/api/art/' . $row['id'] . '/' . $k . '?v=' . substr(sha1((string) $t[$k]), 0, 12);
    $t = ['id' => $row['id'], 'dist' => $row['company'], 'status' => $row['status'], 'srv' => true, 'mine' => $full, 'up' => $up, 'video' => count($up['screener']) > 0, 'canWatch' => $watch] + $t;
    $v = view_row($row['id'], $me['email']);
    $t['myView'] = ['plays' => (int) ($v['plays'] ?? 0), 'maxPos' => (int) ($v['max_pos'] ?? 0), 'revoked' => !empty($v['revoked']), 'nda' => !empty($v['nda_at'])];
    if ($full) {
        $o = user((string) $row['owner']); $t['ownerName'] = $o ? $o['name'] : $row['owner'];
        if (!empty($t['proof']['by'])) { $b = user((string) $t['proof']['by']); $t['proof']['byName'] = $b ? $b['name'] : $t['proof']['by']; }
        $t['proofState'] = proof_state($row['data'], $files);
        $st = db()->prepare('SELECT COUNT(*) n, COALESCE(SUM(plays), 0) p, COALESCE(AVG(CASE WHEN dur > 0 THEN MIN(1.0, max_pos * 1.0 / dur) END), 0) c FROM views WHERE title_id = ? AND plays > 0'); $st->execute([$row['id']]);
        $vs = $st->fetch(); $t['viewStats'] = ['viewers' => (int) $vs['n'], 'plays' => (int) $vs['p'], 'completion' => (int) round(100 * (float) $vs['c'])];
    } else {
        unset($t['proof'], $t['proofAsk'], $t['resent']);
        $t['access']['invites'] = [];
    }
    return $t;
}
/* What 11:11 checked before approving: if any of it changes, the film goes back to 11:11 and leaves Sidus until approved again. */
function changed_since_approval(array $o, array $n, array $oldFiles, array $newFiles): array {
    $what = [];
    foreach (['title' => 'title', 'orig' => 'original title', 'director' => 'director', 'castingBy' => 'casting director', 'img' => 'key art', 'poster' => 'poster'] as $k => $l) if ((string) ($o[$k] ?? '') !== (string) ($n[$k] ?? '')) $what[] = $l;
    if (array_map('strtolower', array_column($o['castList'] ?? [], 'name')) !== array_map('strtolower', array_column($n['castList'] ?? [], 'name'))) $what[] = 'cast';
    $oa = $o['access'] ?? []; $na = $n['access'] ?? [];
    if ((($na['mode'] ?? '') === 'all' && ($oa['mode'] ?? '') !== 'all') || array_diff($na['roles'] ?? [], $oa['roles'] ?? []) || array_diff($na['invites'] ?? [], $oa['invites'] ?? []) || (($na['mode'] ?? '') !== ($oa['mode'] ?? '') && ($na['mode'] ?? '') !== 'invite')) $what[] = 'audience';
    $po = $o['proof'] ?? []; $pn = $n['proof'] ?? [];
    if (($po['links'] ?? []) !== ($pn['links'] ?? []) || ($po['basis'] ?? '') !== ($pn['basis'] ?? '') || ($po['holder'] ?? '') !== ($pn['holder'] ?? '')) $what[] = 'proof';
    $ks = fn(array $fs, string $c) => implode(',', array_column(array_filter($fs, fn($f) => $f['cat'] === $c), 'k'));
    if ($ks($oldFiles, 'screener') !== $ks($newFiles, 'screener')) $what[] = 'screener';
    if ($ks($oldFiles, 'exist') . '|' . $ks($oldFiles, 'rights') !== $ks($newFiles, 'exist') . '|' . $ks($newFiles, 'rights')) $what[] = 'proof documents';
    return array_values(array_unique($what));
}
function save_title(string $id, string $owner, string $company, string $status, array $data, bool $new): void {
    if ($new) db()->prepare('INSERT INTO titles (id, owner, company, status, data, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$id, $owner, $company, $status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time(), time()]);
    else db()->prepare('UPDATE titles SET status = ?, data = ?, updated = ? WHERE id = ?')->execute([$status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time(), $id]);
}

/* ---------- viewing: counted on the server ---------- */
function view_row(string $id, string $email): ?array { $st = db()->prepare('SELECT * FROM views WHERE title_id = ? AND email = ?'); $st->execute([$id, $email]); return $st->fetch() ?: null; }
function app_secret(): string {
    global $CFG; $f = $CFG['data_dir'] . '/secret.key';
    $k = is_file($f) ? (string) file_get_contents($f) : '';
    if (strlen($k) < 32) { $k = bin2hex(random_bytes(32)); @file_put_contents($f, $k, LOCK_EX); @chmod($f, 0600); }
    return $k;
}
/* A screener opens only through a play the server has counted: the address carries an expiry and a signature for this member. */
function play_token(string $k, string $email, int $exp): string { return $exp . '.' . substr(hash_hmac('sha256', "$k|$email|$exp", app_secret()), 0, 32); }
function play_ok(string $k, string $email, string $tok): int {
    if (!preg_match('/^(\d{10})\.([a-f0-9]{32})$/', $tok, $m) || (int) $m[1] < time()) return 0;
    return hash_equals(play_token($k, $email, (int) $m[1]), $tok) ? (int) $m[1] : 0;
}

/* ---------- files ---------- */
function files_dir(): string { global $CFG; $d = $CFG['data_dir'] . '/files'; if (!is_dir($d)) @mkdir($d, 0700, true); return $d; }
/* What the first bytes say the file is. Only these kinds are ever stored. */
function sniff(string $head): string {
    if (strncmp($head, '%PDF', 4) === 0) return 'application/pdf';
    if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) return 'image/jpeg';
    if (strncmp($head, "\x89PNG\r\n\x1A\n", 8) === 0) return 'image/png';
    if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') return 'image/webp';
    if (substr($head, 4, 4) === 'ftyp') return substr($head, 8, 2) === 'qt' ? 'video/quicktime' : 'video/mp4';
    if (strncmp($head, "\x1A\x45\xDF\xA3", 4) === 0) return 'video/webm';
    return '';
}
function kind_ok(string $kind, string $type): bool {
    return ['video' => strpos($type, 'video/') === 0, 'image' => strpos($type, 'image/') === 0, 'pdf' => $type === 'application/pdf', 'doc' => $type === 'application/pdf' || strpos($type, 'image/') === 0][$kind] ?? false;
}
function clean_name(string $n): string { $n = str_cut(basename(str_replace('\\', '/', $n)), 120); $n = preg_replace('/[^\p{L}\p{N} ._()-]+/u', '_', $n) ?? 'file'; return $n !== '' ? $n : 'file'; }
function drop_file(array $f): void {
    if ($f['store'] === 's3') { $c = s3_cfg(); if ($c) { if (!(int) $f['done'] && $f['upload_id']) s3_abort_upload($c, $f['path'], $f['upload_id']); else s3_delete($c, $f['path']); } }
    elseif (preg_match('/^[a-f0-9]{24}$/', (string) $f['path'])) { @unlink(files_dir() . '/' . $f['path']); @unlink(files_dir() . '/' . $f['path'] . '-w1280.jpg'); }
    db()->prepare('DELETE FROM files WHERE k = ?')->execute([$f['k']]);
}
/* uploads for films that were never saved are removed after a day */
function sweep_files(): void {
    if (random_int(1, 20) !== 1) return;
    $st = db()->prepare('SELECT f.* FROM files f LEFT JOIN titles t ON t.id = f.title_id WHERE t.id IS NULL AND f.created < ?'); $st->execute([time() - 86400]);
    foreach ($st->fetchAll() as $f) drop_file($f);
}
function may_upload_to(string $id, array $me): ?array {
    if (!preg_match('/^u[a-z0-9]{6,14}$/', $id)) api_fail('Unknown film.');
    $row = title_row($id);
    if ($row ? !can_edit($row, $me) : $me['role'] !== 'rights') api_fail('You cannot add files to this film.', 403);
    return $row;
}
function upload_check(string $id, string $cat, int $size, array $me): void {
    if (!isset(UPLOADS[$cat])) api_fail('Unknown kind of file.');
    if ($size <= 0) api_fail('The file is empty.');
    if ($size > UPLOADS[$cat][1]) api_fail('This file is larger than ' . round(UPLOADS[$cat][1] / MBYTE) . ' MB.');
    $st = db()->prepare('SELECT COUNT(*) FROM files WHERE title_id = ? AND cat = ?'); $st->execute([$id, $cat]);
    if ((int) $st->fetchColumn() >= 2 * UPLOADS[$cat][0]) api_fail('Too many files under this heading. Save the film, or remove some first.');
    $st = db()->prepare('SELECT COUNT(*) FROM files f LEFT JOIN titles t ON t.id = f.title_id WHERE t.id IS NULL AND f.owner = ?'); $st->execute([$me['email']]);
    if (!title_row($id) && (int) $st->fetchColumn() >= 30) api_fail('Too many files waiting for a film that was never saved. Save or cancel it first.');
}
function file_rec(array $f): array { return ['k' => $f['k'], 'name' => $f['name'], 'size' => (int) $f['size'], 'type' => $f['type'], 'at' => (int) $f['created'] * 1000]; }
function php_limit(): int {
    $b = function (string $v): int { $n = (int) $v; $u = strtolower(substr(trim($v), -1)); return $u === 'g' ? $n * 1024 * MBYTE : ($u === 'm' ? $n * MBYTE : ($u === 'k' ? $n * 1024 : $n)); };
    $a = $b((string) ini_get('upload_max_filesize')); $p = $b((string) ini_get('post_max_size'));
    return max(0, min($a ?: PHP_INT_MAX, $p ?: PHP_INT_MAX));
}
function ini_bytes(string $v): int { $n = (int) $v; $u = strtolower(substr(trim($v), -1)); return $u === 'g' ? $n * 1024 * MBYTE : ($u === 'm' ? $n * MBYTE : ($u === 'k' ? $n * 1024 : $n)); }
/* A lighter copy of an HD picture for pages, made once and kept next to the original. Without the GD extension, or for a picture
   too large for the server's memory, the original is served instead. */
function thumb_of(array $f, int $w = 1280): string {
    if ($f['store'] !== 'local' || !preg_match('/^[a-f0-9]{24}$/', (string) $f['path'])) return '';
    $src = files_dir() . '/' . $f['path']; $dst = $src . '-w' . $w . '.jpg';
    if (is_file($dst)) return $dst;
    $open = ['image/jpeg' => 'imagecreatefromjpeg', 'image/png' => 'imagecreatefrompng', 'image/webp' => 'imagecreatefromwebp'][$f['type']] ?? '';
    if ($open === '' || !function_exists($open) || !function_exists('imagecopyresampled')) return '';
    $s = @getimagesize($src); if (!$s || $s[0] * $s[1] > 80000000) return '';
    if ($s[0] <= $w) return '';
    $need = $s[0] * $s[1] * 6 + memory_get_usage() + 48 * MBYTE; $lim = ini_bytes((string) ini_get('memory_limit'));
    if ($lim > 0 && $lim < $need) { @ini_set('memory_limit', (string) (int) ceil($need / MBYTE) . 'M'); $lim = ini_bytes((string) ini_get('memory_limit')); if ($lim > 0 && $lim < $need) return ''; }
    $g = @$open($src); if (!$g) return '';
    $nh = max(1, (int) round($s[1] * $w / $s[0])); $t = imagecreatetruecolor($w, $nh);
    imagefill($t, 0, 0, imagecolorallocate($t, 0, 0, 0)); imagecopyresampled($t, $g, 0, 0, 0, 0, $w, $nh, $s[0], $s[1]); imagedestroy($g);
    $ok = imagejpeg($t, $dst . '.part', 84); imagedestroy($t);
    return $ok && @rename($dst . '.part', $dst) ? $dst : '';
}
function serve_file(array $f, int $until = 0): void {
    if ($f['store'] === 's3') {
        $c = s3_cfg(); if (!$c) api_fail('Object Storage is not set up.', 503);
        header('Cache-Control: private, no-store');
        header('Location: ' . s3_presign($c, 'GET', $f['path'], max(300, min(4 * 3600, ($until ?: time() + 900) - time())), ['response-content-type' => $f['type']]), true, 302);
        exit;
    }
    $p = files_dir() . '/' . $f['path'];
    if (!preg_match('/^[a-f0-9]{24}$/', (string) $f['path']) || !is_file($p)) api_fail('This file is missing.', 404);
    $size = filesize($p); $start = 0; $end = $size - 1;
    header('Accept-Ranges: bytes');
    header('Content-Type: ' . $f['type']);
    header((in_array($f['cat'], PRIVATE_CATS, true) || isset($_GET['dl']) ? 'Content-Disposition: attachment' : 'Content-Disposition: inline') . "; filename*=UTF-8''" . rawurlencode($f['name']));
    if ($f['type'] !== 'application/pdf') header("Content-Security-Policy: default-src 'none'; sandbox");
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    if (preg_match('/^bytes=(\d*)-(\d*)$/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') $start = max(0, $size - (int) $m[2]); else { $start = (int) $m[1]; if ($m[2] !== '') $end = min($end, (int) $m[2]); }
        if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
        http_response_code(206); header("Content-Range: bytes $start-$end/$size");
    }
    header('Content-Length: ' . ($end - $start + 1));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
    $h = fopen($p, 'rb'); fseek($h, $start); $left = $end - $start + 1;
    while ($left > 0 && !feof($h)) { $chunk = fread($h, (int) min(1048576, $left)); if ($chunk === false) break; echo $chunk; $left -= strlen($chunk); flush(); }
    fclose($h);
    exit;
}

/* ---------- routes ---------- */
function api_route(string $path, array $me, bool $isPost): void {
    if ($isPost && !hash_equals((string) ($_SESSION['csrf'] ?? ''), (string) ($_SERVER['HTTP_X_CSRF'] ?? '')) || ($isPost && empty($_SESSION['csrf']))) api_fail('Your session has expired. Reload the page.', 403);
    $admin = $me['role'] === 'admin';

    if ($path === 'api/titles' && !$isPost) {
        $out = [];
        foreach (db()->query('SELECT * FROM titles ORDER BY created DESC')->fetchAll() as $r) {
            $r['data'] = json_decode((string) $r['data'], true) ?: [];
            if ($admin || can_edit($r, $me) || $r['status'] === 'live') $out[] = title_out($r, $me);
        }
        api_out(['titles' => $out]);
    }

    if (preg_match('#^api/files/([a-f0-9]{24})$#', $path, $m) && !$isPost) {
        $f = file_row($m[1]); if (!$f || !(int) $f['done']) api_fail('This file is not available.', 404);
        $row = title_row((string) $f['title_id']);
        $edit = $row ? can_edit($row, $me) : ($f['owner'] === $me['email']);
        $ok = in_array($f['cat'], PRIVATE_CATS, true) ? $edit : ($edit || ($row && can_watch($row, $me)));
        if (!$ok) api_fail('You cannot open this file.', 403);
        $until = 0;
        if ($f['cat'] === 'screener' && !$edit) {
            $until = play_ok($f['k'], $me['email'], (string) ($_GET['p'] ?? ''));
            $v = view_row((string) $f['title_id'], $me['email']);
            if (!$until || !empty($v['revoked'])) api_fail('Start the film from its page to watch it.', 403);
        }
        session_write_close(); // long downloads must not hold the member's session
        if (isset($_GET['w']) && isset(HD_MIN[$f['cat']]) && ($tp = thumb_of($f)) !== '') {
            header('Content-Type: image/jpeg'); header('Content-Length: ' . filesize($tp)); header('Cache-Control: private, max-age=86400');
            header('X-Content-Type-Options: nosniff'); header("Content-Security-Policy: default-src 'none'; sandbox");
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') readfile($tp);
            exit;
        }
        serve_file($f, $until);
    }

    if (preg_match('#^api/art/(u[a-z0-9]{6,14})/(img|poster)$#', $path, $m) && !$isPost) {
        $row = title_row($m[1]);
        if (!$row || !($admin || can_edit($row, $me) || $row['status'] === 'live')) api_fail('Not found.', 404);
        if (!preg_match('#^data:(image/(?:jpeg|png|webp));base64,(.+)$#', (string) ($row['data'][$m[2]] ?? ''), $im)) api_fail('Not found.', 404);
        header('Content-Type: ' . $im[1]); header('Cache-Control: private, max-age=86400'); header('X-Content-Type-Options: nosniff'); header("Content-Security-Policy: default-src 'none'; sandbox");
        echo base64_decode($im[2]); exit;
    }
    if ($path === 'api/titles/viewers' && !$isPost) {
        $row = title_row((string) ($_GET['id'] ?? ''));
        if (!$row || !can_edit($row, $me)) api_fail('You cannot see this film\'s viewers.', 403);
        $st = db()->prepare('SELECT v.*, u.name, u.company, u.role FROM views v LEFT JOIN users u ON u.email = v.email WHERE v.title_id = ? ORDER BY v.last DESC'); $st->execute([$row['id']]);
        api_out(['viewers' => array_map(fn($v) => ['email' => $v['email'], 'name' => $v['name'] ?: $v['email'], 'company' => (string) $v['company'], 'role' => (string) $v['role'], 'plays' => (int) $v['plays'], 'maxPos' => (int) $v['max_pos'], 'dur' => (int) $v['dur'], 'last' => (int) $v['last'] * 1000, 'revoked' => !empty($v['revoked'])], $st->fetchAll())]);
    }
    if (!$isPost) api_fail('Not found.', 404);

    /* starting a film: counted, limited, and refused once access is withdrawn */
    if ($path === 'api/titles/play') {
        $in = api_body(); $row = title_row((string) ($in['id'] ?? ''));
        if (!$row || !can_watch($row, $me)) api_fail('This film is not available to you.', 403);
        $sc = array_values(array_filter(files_of($row['id']), fn($f) => $f['cat'] === 'screener'));
        if (!$sc) api_fail('The sales agent has not uploaded the film yet.', 404);
        $d = $row['data']; $edit = can_edit($row, $me); $v = view_row($row['id'], $me['email']);
        if (!$edit) {
            if (!empty($v['revoked'])) api_fail('The sales agent withdrew your access to this film.', 403);
            if (!empty($d['nda']) && empty($v['nda_at']) && empty($in['accept'])) api_fail('Please accept the confidentiality terms first.', 428);
            $same = $v && (int) $v['plays'] > 0 && time() - (int) $v['started'] < 12 * 3600; // coming back within 12 hours continues the same viewing
            if (!$same && (int) ($d['maxPlays'] ?? 0) > 0 && (int) ($v['plays'] ?? 0) >= (int) $d['maxPlays']) api_fail('You have watched this film as many times as the sales agent allows.', 403);
            if (!$v) db()->prepare('INSERT INTO views (email, title_id, plays, max_pos, dur, last, started, revoked, nda_at) VALUES (?, ?, 0, 0, ?, ?, 0, 0, 0)')->execute([$me['email'], $row['id'], (int) ($d['runtime'] ?? 90) * 60, time()]);
            db()->prepare('UPDATE views SET plays = plays + ?, started = CASE WHEN ? = 1 THEN started ELSE ? END, last = ?, nda_at = CASE WHEN nda_at > 0 THEN nda_at ELSE ? END WHERE title_id = ? AND email = ?')
                ->execute([$same ? 0 : 1, $same ? 1 : 0, time(), time(), empty($in['accept']) ? 0 : time(), $row['id'], $me['email']]);
            if (!$same) audit($me['email'], 'started ' . ($d['title'] ?? $row['id']));
        }
        $exp = time() + (int) ($d['runtime'] ?? 90) * 60 + 3600;
        $v = view_row($row['id'], $me['email']);
        api_out(['src' => '/api/files/' . $sc[0]['k'] . '?p=' . play_token($sc[0]['k'], $me['email'], $exp), 'plays' => (int) ($v['plays'] ?? 0), 'maxPlays' => (int) ($d['maxPlays'] ?? 0)]);
    }
    if ($path === 'api/titles/progress') {
        $in = api_body(); $id = (string) ($in['id'] ?? '');
        db()->prepare('UPDATE views SET max_pos = MAX(max_pos, ?), dur = CASE WHEN ? > 0 THEN ? ELSE dur END, last = ? WHERE title_id = ? AND email = ?')
            ->execute([max(0, min(86400, (int) ($in['pos'] ?? 0))), (int) ($in['dur'] ?? 0), max(0, min(86400, (int) ($in['dur'] ?? 0))), time(), $id, $me['email']]);
        api_out(['ok' => true]);
    }
    if ($path === 'api/titles/revoke') {
        $in = api_body(); $row = title_row((string) ($in['id'] ?? ''));
        if (!$row || !can_edit($row, $me)) api_fail('You cannot change this film\'s viewers.', 403);
        $v = view_row($row['id'], strtolower((string) ($in['email'] ?? '')));
        if (!$v) api_fail('Unknown viewer.', 404);
        db()->prepare('UPDATE views SET revoked = ? WHERE title_id = ? AND email = ?')->execute([empty($v['revoked']) ? 1 : 0, $row['id'], $v['email']]);
        audit($me['email'], (empty($v['revoked']) ? 'withdrew access to ' : 'restored access to ') . ($row['data']['title'] ?? $row['id']) . ' for ' . $v['email']);
        api_out(['revoked' => empty($v['revoked'])]);
    }

    if ($path === 'api/titles/save') {
        $in = api_body(); $t = is_array($in['title'] ?? null) ? $in['title'] : [];
        $id = (string) ($t['id'] ?? '');
        if (!preg_match('/^u[a-z0-9]{6,14}$/', $id)) api_fail('Unknown film.');
        $row = title_row($id);
        if ($row ? !can_edit($row, $me) : $me['role'] !== 'rights') api_fail($row ? 'You cannot change this film.' : 'Only sales agents can add films.', 403);
        $d = clean_title($t, $row['data'] ?? null, $me);
        if ($d['title'] === '' || $d['country'] === '') api_fail('Give the film a title and a country.');
        $keep = array_values(array_filter(is_array($in['keep'] ?? null) ? $in['keep'] : [], 'is_string'));
        $all = files_of($id, false); $before = array_values(array_filter($all, fn($f) => (int) $f['done'] === 1));
        $kept = fn(array $f): bool => in_array($f['k'], $keep, true) && ($row !== null || $f['owner'] === $me['email']);
        $files = array_values(array_filter($before, $kept)); // checked first; nothing is deleted unless the save is accepted
        foreach (UPLOADS as $cat => [$max]) if (count(array_filter($files, fn($f) => $f['cat'] === $cat)) > $max) api_fail('Too many files under one heading. Remove some first.');
        $status = $row['status'] ?? 'review'; $back = false;
        if ($status === 'proof') { $status = 'review'; $back = true; $d['resent'] = time() * 1000; }
        $ps = proof_state($d, $files);
        if ($status !== 'declined' && !$ps['ok']) api_fail(proof_message($ps), 422);
        if ($row && in_array($status, ['live', 'paused'], true) && ($what = changed_since_approval($row['data'], $d, $before, $files))) {
            $status = 'review'; $back = true; $d['resent'] = time() * 1000; $d['changed'] = $what;
        }
        foreach ($all as $f) if (!$kept($f)) drop_file($f);
        save_title($id, $row['owner'] ?? $me['email'], $row['company'] ?? $me['company'], $status, $d, !$row);
        audit($me['email'], (!$row ? 'sent a new film for approval: ' : ($back ? (!empty($d['changed']) && $row['status'] !== 'proof' ? 'changed an approved film (' . implode(', ', $d['changed']) . '), sent back for approval: ' : 'sent back with more proof: ') : 'edited the film ')) . $d['title']);
        if (!$row || $back) { global $CFG; send((string) $CFG['notify'], 'Sidus: a film to review: ' . $d['title'], $me['name'] . ' (' . $me['company'] . ') ' . ($back ? 'sent back' : 'sent') . ' "' . $d['title'] . "\" for approval.\n\nReview it: " . site_url() . '/#admin'); }
        api_out(['title' => title_out(title_row($id), $me)]);
    }

    if ($path === 'api/titles/decide') {
        if (!$admin) api_fail('Only the 11:11 team decides.', 403);
        $in = api_body(); $row = title_row((string) ($in['id'] ?? '')); $do = (string) ($in['do'] ?? '');
        if (!$row) api_fail('Unknown film.', 404);
        $d = $row['data'];
        if ($do === 'approve') {
            if ($row['status'] !== 'review') api_fail('This film is not waiting for approval.', 409);
            $ps = proof_state($d, files_of($row['id']));
            if (!$ps['ok']) api_fail('The proof is not complete. Ask the sales agent for what is missing.', 422);
            $status = 'live'; $d['added'] = $d['added'] ?? date('Y-m-d'); unset($d['changed']);
        } elseif ($do === 'decline') { $status = 'declined';
        } elseif ($do === 'askproof') {
            $note = str_cut($in['note'] ?? '', 600); if ($note === '') api_fail('Say what is missing.');
            $status = 'proof'; $d['proofAsk'] = ['note' => $note, 'at' => time() * 1000, 'by' => $me['email']];
        } else api_fail('Unknown decision.');
        save_title($row['id'], $row['owner'], $row['company'], $status, $d, false);
        audit($me['email'], ['approve' => 'approved the film ', 'decline' => 'declined the film ', 'askproof' => 'asked for more proof on '][$do] . $d['title']);
        $o = user((string) $row['owner']);
        if ($o) send($o['email'], 'Sidus: ' . $d['title'], $do === 'approve' ? "\"{$d['title']}\" is now online on Sidus." : ($do === 'decline' ? "The 11:11 team declined \"{$d['title']}\"." : "The 11:11 team needs more proof for \"{$d['title']}\":\n\n" . $d['proofAsk']['note'] . "\n\nAdd it in your Studio: " . site_url() . '/#studio'));
        api_out(['title' => title_out(title_row($row['id']), $me)]);
    }

    if ($path === 'api/titles/state') {
        $in = api_body(); $row = title_row((string) ($in['id'] ?? '')); $do = (string) ($in['do'] ?? '');
        if (!$row || !can_edit($row, $me)) api_fail('You cannot change this film.', 403);
        if ($do === 'delete') {
            foreach (files_of($row['id'], false) as $f) drop_file($f);
            db()->prepare('DELETE FROM titles WHERE id = ?')->execute([$row['id']]);
            audit($me['email'], 'deleted the film ' . ($row['data']['title'] ?? $row['id']));
            api_out(['deleted' => true]);
        }
        $next = ['pause' => ['live', 'paused'], 'resume' => ['paused', 'live'], 'resubmit' => ['declined', 'review']][$do] ?? null;
        if (!$next || $row['status'] !== $next[0]) api_fail('That change is not possible now.', 409);
        if ($next[1] === 'review' && !proof_state($row['data'], files_of($row['id']))['ok']) api_fail(proof_message(proof_state($row['data'], files_of($row['id']))), 422);
        save_title($row['id'], $row['owner'], $row['company'], $next[1], $row['data'], false);
        audit($me['email'], $do . ' ' . ($row['data']['title'] ?? $row['id']));
        api_out(['title' => title_out(title_row($row['id']), $me)]);
    }

    if ($path === 'api/files') {
        $id = (string) ($_POST['title'] ?? ''); $cat = (string) ($_POST['cat'] ?? '');
        if (empty($_FILES['file'])) api_fail((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > php_limit() ? 'This file is larger than the server accepts (' . round(php_limit() / MBYTE) . ' MB).' : 'No file was received.', 413);
        may_upload_to($id, $me);
        $u = $_FILES['file'];
        if ((int) $u['error'] !== UPLOAD_ERR_OK) api_fail(in_array((int) $u['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'This file is larger than the server accepts (' . round(php_limit() / MBYTE) . ' MB).' : 'The upload did not finish. Try again.', 413);
        upload_check($id, $cat, (int) $u['size'], $me);
        $type = sniff((string) file_get_contents($u['tmp_name'], false, null, 0, 16));
        if (!kind_ok(UPLOADS[$cat][2], $type)) api_fail('This kind of file is not accepted here.', 415);
        if (($hd = hd_problem($cat, (string) $u['tmp_name'])) !== '') api_fail($hd, 422);
        session_write_close();
        $k = bin2hex(random_bytes(12));
        if (!move_uploaded_file($u['tmp_name'], files_dir() . '/' . $k)) api_fail('The server could not store the file.', 500);
        db()->prepare('INSERT INTO files (k, title_id, owner, cat, name, size, type, store, path, upload_id, done, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)')
            ->execute([$k, $id, $me['email'], $cat, clean_name((string) $u['name']), (int) $u['size'], $type, 'local', $k, '', time()]);
        sweep_files();
        api_out(['file' => file_rec(file_row($k))]);
    }

    /* screeners straight to Object Storage, in parts */
    if (strpos($path, 'api/upload/') === 0) {
        $c = s3_cfg(); if (!$c) api_fail('Object Storage is not set up.', 503);
        $in = api_body();
        if ($path === 'api/upload/start') {
            $id = (string) ($in['title'] ?? ''); $cat = (string) ($in['cat'] ?? ''); $size = (int) ($in['size'] ?? 0); $name = clean_name((string) ($in['name'] ?? 'screener'));
            if ($cat !== 'screener') api_fail('Only screeners go to Object Storage.');
            may_upload_to($id, $me); upload_check($id, $cat, $size, $me);
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $type = ['mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm'][$ext] ?? '';
            if ($type === '') api_fail('Screeners must be MP4, MOV or WebM files.', 415);
            $k = bin2hex(random_bytes(12)); $key = 'sidus/' . $k . '.' . $ext;
            $uid = s3_start_upload($c, $key, $type);
            if (!$uid) api_fail('Object Storage refused the upload. Check the settings on the admissions page.', 502);
            db()->prepare('INSERT INTO files (k, title_id, owner, cat, name, size, type, store, path, upload_id, done, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)')
                ->execute([$k, $id, $me['email'], $cat, $name, $size, $type, 's3', $key, $uid, time()]);
            $part = max(16 * MBYTE, (int) ceil($size / 9000 / MBYTE) * MBYTE); // the signed part addresses do not limit a part's size; finish checks the whole object
            api_out(['k' => $k, 'partSize' => $part, 'parts' => (int) ceil($size / $part)]);
        }
        $f = file_row((string) ($in['k'] ?? ''));
        if (!$f || $f['store'] !== 's3' || $f['owner'] !== $me['email'] || (int) $f['done']) api_fail('Unknown upload.', 404);
        if ($path === 'api/upload/parts') {
            $from = max(1, (int) ($in['from'] ?? 1)); $to = min(10000, (int) ($in['to'] ?? $from), $from + 49);
            $urls = []; for ($n = $from; $n <= $to; $n++) $urls[$n] = s3_presign($c, 'PUT', $f['path'], 3600, ['partNumber' => (string) $n, 'uploadId' => $f['upload_id']]);
            api_out(['urls' => $urls]);
        }
        if ($path === 'api/upload/finish') {
            $parts = []; foreach (is_array($in['parts'] ?? null) ? $in['parts'] : [] as $p) if (is_array($p) && (int) ($p['n'] ?? 0) > 0) $parts[(int) $p['n']] = (string) ($p['etag'] ?? '');
            if (!$parts || !s3_finish_upload($c, $f['path'], $f['upload_id'], $parts)) { drop_file($f); api_fail('Object Storage could not put the parts together. Try again.', 502); }
            $hd = s3_request($c, 'HEAD', $f['path']); $real = (int) ($hd[1]['content-length'] ?? 0);
            if (!$real || $real > UPLOADS['screener'][1] || $real > (int) $f['size'] + MBYTE) { db()->prepare('UPDATE files SET done = 1 WHERE k = ?')->execute([$f['k']]); drop_file(file_row($f['k'])); api_fail('The uploaded file is not the size that was announced.', 422); }
            db()->prepare('UPDATE files SET size = ? WHERE k = ?')->execute([$real, $f['k']]);
            $head = s3_request($c, 'GET', $f['path'], [], ['range' => 'bytes=0-15']);
            if (!kind_ok('video', sniff($head[2]))) { db()->prepare('UPDATE files SET done = 1 WHERE k = ?')->execute([$f['k']]); drop_file(file_row($f['k'])); api_fail('This file is not a video.', 415); }
            db()->prepare('UPDATE files SET done = 1, upload_id = ? WHERE k = ?')->execute(['', $f['k']]);
            api_out(['file' => file_rec(file_row($f['k']))]);
        }
        if ($path === 'api/upload/abort') { drop_file($f); api_out(['ok' => true]); }
    }
    api_fail('Not found.', 404);
}
