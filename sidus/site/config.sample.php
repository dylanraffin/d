<?php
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
