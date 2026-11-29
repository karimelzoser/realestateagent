<?php
/**
 * ASK CRM v3 - configuration.
 *
 * Copy this file to  ask-config.php  and keep it OUTSIDE the web root:
 *   /home/uXXXX/domains/yourdomain.com/ask-config.php     (hPanel File Manager shows this folder)
 * The app looks there first, then for askagent/config.php (that one is blocked from the web by .htaccess).
 *
 * WhatsApp / Instagram / Messenger tokens and the OpenAI key are NOT here: they are entered per
 * brokerage in the admin (Settings) and stored encrypted with app_key.
 */
return [
    // --- database (hPanel > Databases > MySQL) ---
    'db_host' => 'localhost',
    'db_name' => 'u123456789_ask',
    'db_user' => 'u123456789_ask',
    'db_pass' => 'CHANGE-ME',

    // --- keys: generate each one once with a password manager or `openssl rand -hex 24` ---
    'app_key'   => 'PASTE-40+-RANDOM-CHARACTERS',   // encrypts saved secrets. Changing it makes saved secrets unreadable.
    'setup_key' => 'PASTE-16+-RANDOM-CHARACTERS',   // asked once on admin/install.php
    'cron_key'  => 'PASTE-20+-RANDOM-CHARACTERS',   // sent as X-Cron-Key by the scheduler

    // --- behaviour ---
    'timezone' => 'Africa/Cairo',
    'stale_after_hours' => 48,          // a catalog price older than this is flagged as stale
    'max_inbound_per_lead_day' => 120,  // abuse guard
    'max_chunks_per_brokerage' => 5000, // knowledge-base ceiling (shared hosting)
    'ui_lang' => 'ar',                  // default admin language: ar or en (each user can switch)
    'debug' => false,                   // true prints errors; keep false on a live site

    // --- optional overrides (leave out unless you need them) ---
    // 'media_dir' => __DIR__ . '/ask-media',            // inbound/outbound media, must be OUTSIDE public_html
    // 'meta_app_secret' => '...',                       // fallback app secret if you prefer one for all accounts
    // 'openai_base_url' => 'https://api.openai.com/v1',
    // 'graph_base_url' => 'https://graph.facebook.com/v21.0',
    // 'transcribe_model' => 'whisper-1',
    // 'tts_model' => 'tts-1',
    // 'vision_model' => 'gpt-4o-mini',
];
