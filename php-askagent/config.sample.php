<?php
/**
 * Copy this file to  ask-config.php  and put it ONE LEVEL ABOVE public_html (hPanel File Manager can see that folder),
 * i.e. /domains/aipreneura.com/ask-config.php  (the app looks 2 levels above the askagent folder, then inside it).
 * If you cannot, save it as askagent/config.php (it is blocked from the web by .htaccess).
 * Never put secrets for WhatsApp or OpenAI here: those are entered per brokerage in the admin and stored encrypted.
 */
return [
    'db_host' => 'localhost',
    'db_name' => 'u123456789_ask',        // from hPanel > Databases > MySQL
    'db_user' => 'u123456789_ask',
    'db_pass' => 'CHANGE-ME',
    'app_key' => 'PASTE-A-RANDOM-STRING-OF-40+-CHARACTERS',   // encrypts brokerage secrets. Do NOT change it later or saved secrets become unreadable.
    'setup_key' => 'PASTE-A-RANDOM-STRING-OF-16+-CHARACTERS', // needed once on install.php
    'cron_key' => 'PASTE-A-RANDOM-STRING-OF-20+-CHARACTERS',  // used by the n8n scheduler
    'timezone' => 'Africa/Cairo',
    'stale_after_hours' => 48,
];
