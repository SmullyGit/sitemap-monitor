<?php
/**
 * Swappable HTTP fetcher supporting:
 * - 'direct_then_ghost': Try direct PHP cURL first; fall back to Apify ghost-fetch on WAF/error
 * - 'ghost_fetch': Always fetch via Apify ghost-fetch standby endpoint
 * - 'direct': Direct PHP cURL only
 */

declare(strict_types=1);

/**
 * Check if a raw response body looks like an XML sitemap or gzip stream.
 */
function looksLikeSitemapBody(string $body): bool
{
    if ($body === '') {
        return false;
    }
    // Gzip magic bytes (0x1f 0x8b)
    if (strlen($body) >= 2 && ord($body[0]) === 0x1f && ord($body[1]) === 0x8b) {
        return true;
    }
    $head = ltrim(substr($body, 0, 2048));
    return stripos($head, '<urlset') !== false
        || stripos($head, '<?xml') !== false
        || stripos($head, '<sitemapindex') !== false;
}

/**
 * Fetch a URL directly using PHP cURL.
 */
function fetchViaDirectCurl(string $url, int $timeout): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Failed to initialize cURL', 'via' => 'direct'];
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => min(15, $timeout),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_ENCODING => '', // Auto-handle gzip/deflate Content-Encoding
        CURLOPT_HTTPHEADER => [
            'Accept: application/xml, text/xml, */*;q=0.8',
            'User-Agent: Mozilla/5.0 (compatible; SmullySitemapMonitor/1.0)',
        ],
    ]);

    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0 || $body === false) {
        return [
            'ok' => false,
            'status' => $status,
            'body' => '',
            'error' => "Direct cURL error ({$errno}): {$err}",
            'via' => 'direct',
        ];
    }

    if ($status < 200 || $status >= 300) {
        return [
            'ok' => false,
            'status' => $status,
            'body' => (string) $body,
            'error' => "Direct HTTP {$status}",
            'via' => 'direct',
        ];
    }

    return [
        'ok' => true,
        'status' => $status,
        'body' => (string) $body,
        'error' => null,
        'via' => 'direct',
    ];
}

/**
 * Fetch a URL via Apify ghost-fetch Standby Actor (POST /v1/fetch).
 */
function fetchViaGhostFetch(string $url, int $timeout): array
{
    $token = defined('APIFY_TOKEN') ? (string) APIFY_TOKEN : '';
    $endpoint = defined('APIFY_GHOST_FETCH_URL') ? (string) APIFY_GHOST_FETCH_URL : '';

    if ($token === '' || $endpoint === '' || str_contains($token, 'REPLACE_ME')) {
        return [
            'ok' => false,
            'status' => 0,
            'body' => '',
            'error' => 'Apify ghost-fetch is not configured in /sitemap-monitor-files/config.php',
            'via' => 'ghost_fetch',
        ];
    }

    $ch = curl_init($endpoint);
    if ($ch === false) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Failed to initialize cURL', 'via' => 'ghost_fetch'];
    }

    $payload = json_encode(['url' => $url], JSON_UNESCAPED_SLASHES);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => min(15, $timeout),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_ENCODING => '',
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token,
        ],
    ]);

    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = strtolower((string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
    curl_close($ch);

    if ($errno !== 0 || $raw === false) {
        return [
            'ok' => false,
            'status' => $status,
            'body' => '',
            'error' => "Apify ghost-fetch cURL error ({$errno}): {$err}",
            'via' => 'ghost_fetch',
        ];
    }

    if ($status < 200 || $status >= 300) {
        $snippet = trim(substr((string) $raw, 0, 200));
        return [
            'ok' => false,
            'status' => $status,
            'body' => '',
            'error' => "Apify ghost-fetch HTTP {$status}" . ($snippet !== '' ? ": {$snippet}" : ''),
            'via' => 'ghost_fetch',
        ];
    }

    $body = (string) $raw;

    // Handle JSON envelope responses if ghost-fetch returns structured JSON
    if (str_contains($contentType, 'application/json') || (strlen($body) > 0 && $body[0] === '{')) {
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $upstreamStatus = isset($decoded['status']) ? (int) $decoded['status'] : (isset($decoded['statusCode']) ? (int) $decoded['statusCode'] : 200);
            if ($upstreamStatus >= 400) {
                return [
                    'ok' => false,
                    'status' => $upstreamStatus,
                    'body' => '',
                    'error' => "Target returned HTTP {$upstreamStatus} via ghost-fetch",
                    'via' => 'ghost_fetch',
                ];
            }
            foreach (['body', 'content', 'html', 'text', 'data'] as $key) {
                if (isset($decoded[$key]) && is_string($decoded[$key])) {
                    $body = $decoded[$key];
                    break;
                }
            }
        }
    }

    return [
        'ok' => true,
        'status' => $status,
        'body' => $body,
        'error' => null,
        'via' => 'ghost_fetch',
    ];
}

/**
 * Fetch a sitemap URL according to FETCH_MODE in /sitemap-monitor-files/config.php.
 */
function fetchSitemap(string $url): array
{
    $mode = defined('FETCH_MODE') ? (string) FETCH_MODE : 'direct_then_ghost';
    $timeout = defined('FETCH_TIMEOUT_SECONDS') ? (int) FETCH_TIMEOUT_SECONDS : 45;

    if ($mode === 'direct') {
        return fetchViaDirectCurl($url, $timeout);
    }

    if ($mode === 'ghost_fetch') {
        return fetchViaGhostFetch($url, $timeout);
    }

    // Default: 'direct_then_ghost'
    $direct = fetchViaDirectCurl($url, $timeout);
    if ($direct['ok'] && looksLikeSitemapBody($direct['body'])) {
        return $direct;
    }

    $ghost = fetchViaGhostFetch($url, $timeout);
    if ($ghost['ok']) {
        return $ghost;
    }

    return [
        'ok' => false,
        'status' => $ghost['status'] ?: $direct['status'],
        'body' => '',
        'error' => "Direct failed ({$direct['error']}); ghost-fetch failed ({$ghost['error']})",
        'via' => 'direct_then_ghost',
    ];
}
