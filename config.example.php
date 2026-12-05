<?php
// Copy this file to config.php and enter your database credentials.
return [
    'db_host' => 'localhost',
    'db_name' => 'YOUR_DATABASE',
    'db_user' => 'YOUR_DATABASE_USER',
    'db_pass' => 'YOUR_DATABASE_PASSWORD',
    'app_name' => 'Task Board',
    'max_upload_bytes' => 5 * 1024 * 1024, // 5 MB
    // Hosting usage. The values shown are the defaults. Settings saved on the
    // Settings page (administrators) take precedence over these.
    'poll_seconds' => 60,        // seconds between live updates; 0 switches them off
    'poll_idle_minutes' => 5,    // stop polling in an untouched tab; 0 never stops
    'log_poll_requests' => false, // true also writes background polls to the activity log
];

// Optional (#108): only for hosts whose DATABASE timezone CHANGED after old rows
// were written. The one-time datetime -> timestamp conversion reads old strings in
// the server's own clock, which is correct while the server timezone stays put;
// set a fixed offset like '+02:00' here to re-interpret the legacy strings instead.
// Default: unset (the server's own clock, UTC on typical shared hosting).
// 'legacy_db_timezone' => '+02:00',
