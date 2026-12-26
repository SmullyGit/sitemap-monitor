<?php
/**
 * Common bootstrap for web UI, REST API, and CLI cron worker.
 */

declare(strict_types=1);

$configCandidates = [];
$exampleCandidates = [];

// Xneelo shared hosting maps public_html -> /usr/www/users/<user>/ while FTP root is /usr/home/<user>/
if (preg_match('#^/usr/www/(?:wwws/)?users/([^/]+)#', __DIR__, $m)) {
    $xneeloHome = '/usr/home/' . $m[1];
    $configCandidates[] = $xneeloHome . '/sitemap-monitor-files/config.php';
    $exampleCandidates[] = $xneeloHome . '/sitemap-monitor-files/config.example.php';
}

for ($depth = 2; $depth <= 5; $depth++) {
    $base = dirname(__DIR__, $depth);
    $configCandidates[] = $base . '/sitemap-monitor-files/config.php';
    $exampleCandidates[] = $base . '/sitemap-monitor-files/config.example.php';
}

$configLoaded = false;
foreach (array_merge($configCandidates, $exampleCandidates) as $candidate) {
    if (@is_file($candidate)) {
        require_once $candidate;
        $configLoaded = true;
        break;
    }
}

if (!$configLoaded) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'error' => 'Configuration file not found in /sitemap-monitor-files/config.php',
        'hint' => 'Ensure /sitemap-monitor-files/config.php exists above public_html (or check PHP open_basedir).',
        'open_basedir' => ini_get('open_basedir') ?: 'none',
    ]);
    exit(1);
}

date_default_timezone_set(defined('APP_TIMEZONE') ? APP_TIMEZONE : 'Africa/Johannesburg');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/fetcher.php';
require_once __DIR__ . '/parser.php';
require_once __DIR__ . '/differ.php';

/**
 * Current timestamp in ISO-8601 format (configured timezone).
 */
function nowIso(): string
{
    return (new DateTimeImmutable('now'))->format('Y-m-d\TH:i:sP');
}

/**
 * Send a JSON response and exit.
 */
function jsonResponse(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Read JSON body or fallback to $_POST/$_GET parameters.
 */
function readRequestParams(): array
{
    $raw = file_get_contents('php://input');
    $json = [];
    if ($raw !== false && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $json = $decoded;
        }
    }
    return array_merge($_GET, $_POST, $json);
}

/**
 * Validate an HTTP/HTTPS URL.
 */
function isValidHttpUrl(string $url): bool
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 2048) {
        return false;
    }
    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    return $scheme === 'http' || $scheme === 'https';
}
