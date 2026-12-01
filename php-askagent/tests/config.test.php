<?php
// Config used only by tests/run.php. Point the app at it with ASK_CONFIG=tests/config.test.php.
return [
    'db_host' => '127.0.0.1', 'db_port' => 3399, 'db_name' => 'ask', 'db_user' => 'root', 'db_pass' => '',
    'app_key' => 'test-app-key-0123456789abcdef0123456789abcdef',
    'setup_key' => 'test-setup-key-123456',
    'cron_key' => 'test-cron-key-1234567890abcdef',
    'timezone' => 'Africa/Cairo', 'ui_lang' => 'ar', 'stale_after_hours' => 48, 'debug' => true,
    'media_dir' => '/tmp/ask-media-test',
    'openai_base_url' => 'http://127.0.0.1:8082/openai',
    'graph_base_url' => 'http://127.0.0.1:8082/graph',
    'max_inbound_per_lead_day' => 500,
    'alert_whatsapp' => '201000000090', 'debounce_seconds' => 0, 'live_drain_seconds' => 0,
];
