<?php
declare(strict_types=1);
/* Checks the Object Storage signing against the worked examples in Amazon's Signature Version 4 documentation.
   Usage: php tools/sidus-s3-test.php */
define('SIDUS', 1);
require __DIR__ . '/../sidus/server/s3.php';
$CFG = ['s3' => []];
$c = ['endpoint' => 'https://s3.amazonaws.com', 'bucket' => 'examplebucket', 'key' => 'AKIAIOSFODNN7EXAMPLE', 'secret' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'region' => 'us-east-1', 'path_style' => false];
$t = gmmktime(0, 0, 0, 5, 24, 2013);
$fail = 0;
/* "Example: A presigned URL for GET", AWS S3 API reference, Authenticating Requests: Using Query Parameters */
$url = s3_presign($c, 'GET', 'test.txt', 86400, [], $t);
$want = 'aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404';
$ok = strpos($url, 'X-Amz-Signature=' . $want) !== false && strpos($url, 'https://examplebucket.s3.amazonaws.com/test.txt?') === 0;
echo ($ok ? '✓' : '✗') . " presigned GET matches Amazon's example\n"; if (!$ok) { $fail++; echo "  got $url\n"; }
/* the same key through a path-style endpoint keeps the bucket in the path */
$p = s3_presign(['path_style' => true] + $c, 'PUT', 'sidus/a b.mp4', 3600, ['partNumber' => '2', 'uploadId' => 'x~y'], $t);
$ok = strpos($p, 'https://s3.amazonaws.com/examplebucket/sidus/a%20b.mp4?') === 0 && strpos($p, 'partNumber=2') !== false && strpos($p, 'uploadId=x~y') !== false;
echo ($ok ? '✓' : '✗') . " path-style part upload address\n"; if (!$ok) { $fail++; echo "  got $p\n"; }
/* an unsafe endpoint is refused */
$GLOBALS['CFG'] = ['s3' => ['endpoint' => 'ftp://evil', 'bucket' => 'b', 'key' => 'k', 'secret' => 's']];
$ok = s3_cfg() === null; echo ($ok ? '✓' : '✗') . " endpoints other than https are refused\n"; if (!$ok) $fail++;
exit($fail ? 1 : 0);
