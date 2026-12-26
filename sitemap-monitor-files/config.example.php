<?php
/**
 * Smully XML Sitemap Monitor - Environment Configuration
 *
 * Copy this file to /sitemap-monitor-files/config.php on your server (outside public_html)
 * and fill in your real credentials and settings.
 */

// Base directories (relative to this /sitemap-monitor-files/ folder)
define('FILES_DIR', __DIR__);
define('ROOT_DIR', dirname(__DIR__));
define('APP_DIR', ROOT_DIR . '/public_html/sitemap-monitor');
define('DB_PATH', FILES_DIR . '/data/sitemap_monitor.sqlite');
define('LOCK_FILE', FILES_DIR . '/data/worker.lock');

// Timezone for project schedules and timestamps
define('APP_TIMEZONE', 'Africa/Johannesburg');

// Dashboard authentication (password-only session login gate)
// Tip: You can put a plain password here OR a PHP password_hash() string.
define('DASHBOARD_PASS', 'change-this-dashboard-password');

// REST API authentication (sent by Claude / agents in the X-API-Key header)
define('API_SECRET_KEY', 'change-this-long-random-api-secret-key');

// Fetch mode:
//   'direct_then_ghost' -> Try direct PHP cURL first; fall back to Apify ghost-fetch on 403/429/WAF/error (recommended)
//   'ghost_fetch'       -> Always fetch via Apify ghost-fetch standby endpoint
//   'direct'            -> Direct PHP cURL only (no Apify)
define('FETCH_MODE', 'direct_then_ghost');

// Apify ghost-fetch Standby Actor configuration
// Update APIFY_TOKEN after rotating the exposed token.
define('APIFY_TOKEN', 'apify_api_REPLACE_ME');
define('APIFY_GHOST_FETCH_URL', 'https://straightforward-understanding--ghost-fetch.apify.actor/v1/fetch');
define('FETCH_TIMEOUT_SECONDS', 45);

// Crawl limits & politeness
define('MAX_URLS_PER_SITEMAP', 5000);
define('CRON_BATCH_SIZE', 5);         // Max sitemaps processed per 10-minute cron tick
define('CRAWL_DELAY_SECONDS', 5);     // Seconds to wait between consecutive sitemap fetches
