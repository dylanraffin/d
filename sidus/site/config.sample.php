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
];
