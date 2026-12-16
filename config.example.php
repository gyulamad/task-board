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
    // Connector MVP (#59, v4 §12). connector_user_id is the board account the
    // connector layer acts as (the tickets an inbound message opens, the
    // follow-up comments, the admin commands); 0 or missing switches the
    // connector layer off. connector_poll_token is the shared secret an
    // external cron sends to the token-protected poll endpoint (#69); empty
    // (or missing) keeps that endpoint switched off. Fill both in when the
    // email/telegram connector epic (#18) goes live on this board.
    'connector_user_id' => 0,
    'connector_poll_token' => '',
    // The cron token (#188). The shared secret the state-changing cron
    // endpoint ?page=cronjob requires from its external trigger - the same
    // contract the poll token above has shipped since #69. Set a long random
    // string here and append &token=<the secret> to the cron URL; a call
    // without (or with a wrong) token answers 403 and does nothing, and an
    // empty value keeps the cron endpoint switched off entirely. #203: the
    // Settings page's Cron token card (since #211) can set the secret
    // without a deploy - a value saved there overrides this one, and clearing the
    // card reverts to this value.
    'cron_token' => '',
    // board_url is the public base URL of this board - the #66 admin
    // notification appends it to the "New ticket #N" ping so the admin can
    // open the ticket in one click; empty (the default) omits the link line.
    'board_url' => '',
];

// Optional (#108): only for hosts whose DATABASE timezone CHANGED after old rows
// were written. The one-time datetime -> timestamp conversion reads old strings in
// the server's own clock, which is correct while the server timezone stays put;
// set a fixed offset like '+02:00' here to re-interpret the legacy strings instead.
// Default: unset (the server's own clock, UTC on typical shared hosting).
// 'legacy_db_timezone' => '+02:00',
