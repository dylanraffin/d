<?php
declare(strict_types=1);
/* Sidus by 11:11: a small client for S3-compatible object storage, such as IONOS Object Storage.
   It signs requests with AWS Signature Version 4, so screeners can be uploaded by the browser straight to the bucket
   (in parts, through short-lived signed addresses) and streamed back the same way. No SDK is needed.
   Loaded by index.php only; requesting this file directly does nothing. */
if (!defined('SIDUS')) { http_response_code(404); exit; }

/* The storage settings from config.php, or null when Object Storage is not set up. */
function s3_cfg(): ?array {
    global $CFG;
    $c = (array) ($CFG['s3'] ?? []);
    foreach (['endpoint', 'bucket', 'key', 'secret'] as $k) if (empty($c[$k])) return null;
    $c['region'] = (string) ($c['region'] ?? 'us-east-1') ?: 'us-east-1';
    $c['path_style'] = !array_key_exists('path_style', $c) || (bool) $c['path_style'];
    $c['endpoint'] = rtrim((string) $c['endpoint'], '/');
    if (!preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $c['endpoint']) && !preg_match('#^http://(127\.0\.0\.1|localhost)(:\d+)?$#', $c['endpoint'])) return null;
    return $c;
}
/* The origin the browser talks to, for the Content-Security-Policy and the bucket's CORS rule. */
function s3_origin(array $c): string {
    if ($c['path_style']) return $c['endpoint'];
    $u = parse_url($c['endpoint']);
    return $u['scheme'] . '://' . $c['bucket'] . '.' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
}
function s3_enc(string $s): string { return str_replace('%7E', '~', rawurlencode($s)); }
/* host and canonical path for an object key ('' for the bucket itself) */
function s3_where(array $c, string $key): array {
    $u = parse_url($c['endpoint']);
    $host = $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
    $path = $key === '' ? '' : '/' . implode('/', array_map('s3_enc', explode('/', $key)));
    if ($c['path_style']) return [$host, '/' . s3_enc($c['bucket']) . ($path === '' ? '/' : $path), $u['scheme']];
    return [$c['bucket'] . '.' . $host, $path === '' ? '/' : $path, $u['scheme']];
}
function s3_query(array $q): string {
    ksort($q, SORT_STRING);
    $out = [];
    foreach ($q as $k => $v) $out[] = s3_enc((string) $k) . '=' . s3_enc((string) $v);
    return implode('&', $out);
}
function s3_signing_key(array $c, string $date): string {
    $k = hash_hmac('sha256', $date, 'AWS4' . $c['secret'], true);
    $k = hash_hmac('sha256', $c['region'], $k, true);
    $k = hash_hmac('sha256', 's3', $k, true);
    return hash_hmac('sha256', 'aws4_request', $k, true);
}
/* A signed address that works without credentials for $expires seconds (GET to watch, PUT to upload a part). */
function s3_presign(array $c, string $method, string $key, int $expires, array $extra = [], ?int $now = null): string {
    $now = $now ?? time();
    [$host, $path, $scheme] = s3_where($c, $key);
    $amz = gmdate('Ymd\THis\Z', $now); $date = substr($amz, 0, 8);
    $scope = "$date/{$c['region']}/s3/aws4_request";
    $q = $extra + ['X-Amz-Algorithm' => 'AWS4-HMAC-SHA256', 'X-Amz-Credential' => $c['key'] . '/' . $scope, 'X-Amz-Date' => $amz, 'X-Amz-Expires' => (string) $expires, 'X-Amz-SignedHeaders' => 'host'];
    $canon = "$method\n$path\n" . s3_query($q) . "\nhost:$host\n\nhost\nUNSIGNED-PAYLOAD";
    $sts = "AWS4-HMAC-SHA256\n$amz\n$scope\n" . hash('sha256', $canon);
    $q['X-Amz-Signature'] = hash_hmac('sha256', $sts, s3_signing_key($c, $date));
    return "$scheme://$host$path?" . s3_query($q);
}
/* A request signed in its headers, made from the server. Returns [status, headers (lower-case names), body]. */
function s3_request(array $c, string $method, string $key, array $query = [], array $headers = [], string $body = '', ?int $now = null): array {
    $now = $now ?? time();
    [$host, $path, $scheme] = s3_where($c, $key);
    $amz = gmdate('Ymd\THis\Z', $now); $date = substr($amz, 0, 8);
    $scope = "$date/{$c['region']}/s3/aws4_request";
    $h = ['host' => $host, 'x-amz-date' => $amz, 'x-amz-content-sha256' => hash('sha256', $body)];
    foreach ($headers as $k => $v) $h[strtolower($k)] = trim((string) $v);
    ksort($h, SORT_STRING);
    $canonH = ''; foreach ($h as $k => $v) $canonH .= "$k:$v\n";
    $signed = implode(';', array_keys($h));
    $canon = "$method\n$path\n" . s3_query($query) . "\n$canonH\n$signed\n" . $h['x-amz-content-sha256'];
    $sts = "AWS4-HMAC-SHA256\n$amz\n$scope\n" . hash('sha256', $canon);
    $sig = hash_hmac('sha256', $sts, s3_signing_key($c, $date));
    $h['authorization'] = "AWS4-HMAC-SHA256 Credential={$c['key']}/$scope, SignedHeaders=$signed, Signature=$sig";
    $url = "$scheme://$host$path" . ($query ? '?' . s3_query($query) : '');
    $lines = []; foreach ($h as $k => $v) if ($k !== 'host') $lines[] = "$k: $v";
    if (function_exists('curl_init')) {
        $ch = curl_init($url); $rh = [];
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => array_merge($lines, ['Expect:']), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$rh) { $p = strpos($line, ':'); if ($p) $rh[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1)); return strlen($line); }]);
        if ($method === 'HEAD') curl_setopt($ch, CURLOPT_NOBODY, true);
        if ($body !== '' || in_array($method, ['PUT', 'POST'], true)) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $out = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
        return [$out === false ? 0 : $code, $rh, $out === false ? '' : (string) $out];
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body, 'ignore_errors' => true, 'timeout' => 60]]);
    $out = @file_get_contents($url, false, $ctx); $code = 0; $rh = [];
    foreach ($http_response_header ?? [] as $line) { if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) $code = (int) $m[1]; elseif (($p = strpos($line, ':')) !== false) $rh[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1)); }
    return [$code, $rh, $out === false ? '' : (string) $out];
}
function s3_ok(array $r): bool { return $r[0] >= 200 && $r[0] < 300 && strpos($r[2], '<Error>') === false; }
function s3_error(array $r): string { return preg_match('#<Code>([^<]+)</Code>#', $r[2], $m) ? $m[1] : ($r[0] ? 'HTTP ' . $r[0] : 'no answer'); }

function s3_start_upload(array $c, string $key, string $type): ?string {
    $r = s3_request($c, 'POST', $key, ['uploads' => ''], ['content-type' => $type]);
    return s3_ok($r) && preg_match('#<UploadId>([^<]+)</UploadId>#', $r[2], $m) ? html_entity_decode($m[1], ENT_XML1) : null;
}
function s3_finish_upload(array $c, string $key, string $uploadId, array $parts): bool {
    ksort($parts);
    $xml = '<CompleteMultipartUpload>';
    foreach ($parts as $n => $etag) $xml .= '<Part><PartNumber>' . (int) $n . '</PartNumber><ETag>' . htmlspecialchars('"' . trim((string) $etag, '"') . '"', ENT_XML1) . '</ETag></Part>';
    $xml .= '</CompleteMultipartUpload>';
    return s3_ok(s3_request($c, 'POST', $key, ['uploadId' => $uploadId], ['content-type' => 'application/xml'], $xml));
}
function s3_abort_upload(array $c, string $key, string $uploadId): void { s3_request($c, 'DELETE', $key, ['uploadId' => $uploadId]); }
function s3_delete(array $c, string $key): void { s3_request($c, 'DELETE', $key); }
/* The bucket must let the site's pages upload parts and read back each part's ETag. */
function s3_set_cors(array $c, string $origin): array {
    $xml = '<CORSConfiguration><CORSRule><AllowedOrigin>' . htmlspecialchars($origin, ENT_XML1) . '</AllowedOrigin><AllowedMethod>PUT</AllowedMethod><AllowedMethod>GET</AllowedMethod><AllowedMethod>HEAD</AllowedMethod>'
        . '<AllowedHeader>*</AllowedHeader><ExposeHeader>ETag</ExposeHeader><MaxAgeSeconds>3000</MaxAgeSeconds></CORSRule></CORSConfiguration>';
    return s3_request($c, 'PUT', '', ['cors' => ''], ['content-type' => 'application/xml', 'content-md5' => base64_encode(md5($xml, true))], $xml);
}
function s3_check(array $c): array { return s3_request($c, 'HEAD', ''); }
