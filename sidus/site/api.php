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
    'stills'   => [6, 25 * MBYTE, 'image'],
    'press'    => [1, 50 * MBYTE, 'pdf'],
    'release'  => [1, 30 * MBYTE, 'pdf'],
    'exist'    => [5, 30 * MBYTE, 'doc'],
    'rights'   => [5, 30 * MBYTE, 'doc'],
];
const PRIVATE_CATS = ['exist', 'rights'];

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
    $raw = (string) file_get_contents('php://input', false, null, 0, 6 * MBYTE);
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
function a_image($v): string { return is_string($v) && strlen($v) <= 1600000 && preg_match('#^data:image/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+$#', $v) ? $v : ''; }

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
function can_edit(?array $row, array $me): bool { return $me['role'] === 'admin' || ($row && $me['role'] === 'rights' && strcasecmp((string) $row['company'], (string) $me['company']) === 0); }
function can_watch(array $row, array $me): bool {
    if (can_edit($row, $me)) return true;
    $d = $row['data'];
    if ($row['status'] !== 'live' || (($d['expires'] ?? '') !== '' && $d['expires'] < date('Y-m-d'))) return false;
    $a = $d['access'] ?? [];
    if (($a['mode'] ?? '') === 'all') return true;
    if (($a['mode'] ?? '') === 'roles' && in_array($me['role'], $a['roles'] ?? [], true)) return true;
    $e = strtolower((string) $me['email']);
    foreach ($a['invites'] ?? [] as $x) { $x = strtolower(trim((string) $x)); if ($x !== '' && ($x === $e || ($x[0] === '@' && substr($e, -strlen($x)) === $x))) return true; }
    if ($me['role'] === 'actor') foreach ($d['castList'] ?? [] as $c) if (strcasecmp((string) ($c['name'] ?? ''), (string) $me['name']) === 0) return true; // actors can watch the films they are in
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
        'img' => a_image($t['img'] ?? ''), 'poster' => a_image($t['poster'] ?? ''),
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
    foreach (['added', 'proofAsk', 'resent'] as $k) if (isset($o[$k])) $d[$k] = $o[$k]; // set by the server, never by the browser
    return $d;
}

/* A film as one member is allowed to see it. */
function title_out(array $row, array $me): array {
    $full = can_edit($row, $me);
    $files = files_of($row['id']);
    $up = [];
    foreach (array_keys(UPLOADS) as $c) if ($full || !in_array($c, PRIVATE_CATS, true)) $up[$c] = []; // members are not even told that proof exists
    foreach ($files as $f) if ($full || !in_array($f['cat'], PRIVATE_CATS, true)) $up[$f['cat']][] = ['k' => $f['k'], 'name' => $f['name'], 'size' => (int) $f['size'], 'type' => $f['type'], 'at' => (int) $f['created'] * 1000];
    $t = $row['data'] + ['added' => date('Y-m-d', (int) $row['created'])];
    $t = ['id' => $row['id'], 'dist' => $row['company'], 'status' => $row['status'], 'srv' => true, 'up' => $up, 'video' => count($up['screener']) > 0, 'canWatch' => can_watch($row, $me)] + $t;
    if ($full) {
        $o = user((string) $row['owner']); $t['ownerName'] = $o ? $o['name'] : $row['owner'];
        if (!empty($t['proof']['by'])) { $b = user((string) $t['proof']['by']); $t['proof']['byName'] = $b ? $b['name'] : $t['proof']['by']; }
        $t['proofState'] = proof_state($row['data'], $files);
    } else {
        unset($t['proof'], $t['proofAsk'], $t['resent']);
        $t['access']['invites'] = [];
    }
    return $t;
}
function save_title(string $id, string $owner, string $company, string $status, array $data, bool $new): void {
    if ($new) db()->prepare('INSERT INTO titles (id, owner, company, status, data, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$id, $owner, $company, $status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time(), time()]);
    else db()->prepare('UPDATE titles SET status = ?, data = ?, updated = ? WHERE id = ?')->execute([$status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time(), $id]);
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
    elseif (preg_match('/^[a-f0-9]{24}$/', (string) $f['path'])) @unlink(files_dir() . '/' . $f['path']);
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
    $st = db()->prepare('SELECT COUNT(*) FROM files WHERE title_id = ?'); $st->execute([$id]);
    if ((int) $st->fetchColumn() >= 40) api_fail('Too many files for one film. Remove some first.');
}
function file_rec(array $f): array { return ['k' => $f['k'], 'name' => $f['name'], 'size' => (int) $f['size'], 'type' => $f['type'], 'at' => (int) $f['created'] * 1000]; }
function php_limit(): int {
    $b = function (string $v): int { $n = (int) $v; $u = strtolower(substr(trim($v), -1)); return $u === 'g' ? $n * 1024 * MBYTE : ($u === 'm' ? $n * MBYTE : ($u === 'k' ? $n * 1024 : $n)); };
    $a = $b((string) ini_get('upload_max_filesize')); $p = $b((string) ini_get('post_max_size'));
    return max(0, min($a ?: PHP_INT_MAX, $p ?: PHP_INT_MAX));
}
function serve_file(array $f): void {
    if ($f['store'] === 's3') {
        $c = s3_cfg(); if (!$c) api_fail('Object Storage is not set up.', 503);
        header('Cache-Control: private, no-store');
        header('Location: ' . s3_presign($c, 'GET', $f['path'], 6 * 3600, ['response-content-type' => $f['type']]), true, 302);
        exit;
    }
    $p = files_dir() . '/' . $f['path'];
    if (!preg_match('/^[a-f0-9]{24}$/', (string) $f['path']) || !is_file($p)) api_fail('This file is missing.', 404);
    $size = filesize($p); $start = 0; $end = $size - 1;
    header('Accept-Ranges: bytes');
    header('Content-Type: ' . $f['type']);
    header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($f['name']));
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
        session_write_close(); // long downloads must not hold the member's session
        serve_file($f);
    }

    if (!$isPost) api_fail('Not found.', 404);

    if ($path === 'api/titles/save') {
        $in = api_body(); $t = is_array($in['title'] ?? null) ? $in['title'] : [];
        $id = (string) ($t['id'] ?? '');
        if (!preg_match('/^u[a-z0-9]{6,14}$/', $id)) api_fail('Unknown film.');
        $row = title_row($id);
        if ($row ? !can_edit($row, $me) : $me['role'] !== 'rights') api_fail($row ? 'You cannot change this film.' : 'Only sales agents can add films.', 403);
        $d = clean_title($t, $row['data'] ?? null, $me);
        if ($d['title'] === '' || $d['country'] === '') api_fail('Give the film a title and a country.');
        $keep = array_values(array_filter(is_array($in['keep'] ?? null) ? $in['keep'] : [], 'is_string'));
        foreach (files_of($id, false) as $f) if (!in_array($f['k'], $keep, true) || (!$row && $f['owner'] !== $me['email'])) drop_file($f);
        $files = files_of($id);
        foreach (UPLOADS as $cat => [$max]) if (count(array_filter($files, fn($f) => $f['cat'] === $cat)) > $max) api_fail('Too many files under one heading. Remove some first.');
        $status = $row['status'] ?? 'review'; $back = false;
        if ($status === 'proof') { $status = 'review'; $back = true; $d['resent'] = time() * 1000; }
        $ps = proof_state($d, $files);
        if ($status === 'review' && !$ps['ok']) api_fail(proof_message($ps), 422);
        save_title($id, $row['owner'] ?? $me['email'], $row['company'] ?? $me['company'], $status, $d, !$row);
        audit($me['email'], (!$row ? 'sent a new film for approval: ' : ($back ? 'sent back with more proof: ' : 'edited the film ')) . $d['title']);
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
            $status = 'live'; $d['added'] = date('Y-m-d');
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
            $part = max(16 * MBYTE, (int) ceil($size / 9000 / MBYTE) * MBYTE);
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
            $head = s3_request($c, 'GET', $f['path'], [], ['range' => 'bytes=0-15']);
            if (!kind_ok('video', sniff($head[2]))) { db()->prepare('UPDATE files SET done = 1 WHERE k = ?')->execute([$f['k']]); drop_file(file_row($f['k'])); api_fail('This file is not a video.', 415); }
            db()->prepare('UPDATE files SET done = 1, upload_id = ? WHERE k = ?')->execute(['', $f['k']]);
            api_out(['file' => file_rec(file_row($f['k']))]);
        }
        if ($path === 'api/upload/abort') { drop_file($f); api_out(['ok' => true]); }
    }
    api_fail('Not found.', 404);
}
