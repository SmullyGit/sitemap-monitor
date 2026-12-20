<?php
/**
 * Streaming XML sitemap parser using XMLReader with a hard URL cap (default 5,000).
 * Validates <urlset> root element and supports gzipped (.xml.gz) payloads.
 */

declare(strict_types=1);

/**
 * Parse raw XML (or gzipped XML) sitemap content into a map of [url => ?lastmod].
 *
 * @return array{ok:bool, urls:array<string,?string>, truncated:bool, total_parsed:int, error:?string}
 */
function parseSitemapXml(string $rawBody, ?int $maxUrls = null): array
{
    $limit = $maxUrls ?? (defined('MAX_URLS_PER_SITEMAP') ? (int) MAX_URLS_PER_SITEMAP : 5000);

    if ($rawBody === '') {
        return [
            'ok' => false,
            'urls' => [],
            'truncated' => false,
            'total_parsed' => 0,
            'error' => 'Empty response body',
        ];
    }

    // Transparently decompress gzipped sitemaps (.xml.gz)
    if (strlen($rawBody) >= 2 && ord($rawBody[0]) === 0x1f && ord($rawBody[1]) === 0x8b) {
        $decoded = @gzdecode($rawBody);
        if ($decoded === false) {
            return [
                'ok' => false,
                'urls' => [],
                'truncated' => false,
                'total_parsed' => 0,
                'error' => 'Failed to decompress gzipped sitemap',
            ];
        }
        $rawBody = $decoded;
    }

    // Strip UTF-8 BOM if present
    if (str_starts_with($rawBody, "\xEF\xBB\xBF")) {
        $rawBody = substr($rawBody, 3);
    }

    $prevUseErrors = libxml_use_internal_errors(true);
    libxml_clear_errors();

    $reader = new XMLReader();
    $opened = @$reader->XML($rawBody, null, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);

    if (!$opened) {
        $err = libxml_get_last_error();
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);
        return [
            'ok' => false,
            'urls' => [],
            'truncated' => false,
            'total_parsed' => 0,
            'error' => 'Invalid XML: ' . ($err ? trim($err->message) : 'unable to open stream'),
        ];
    }

    // Advance to the root element and verify it is <urlset>
    $rootLocalName = null;
    while (@$reader->read()) {
        if ($reader->nodeType === XMLReader::ELEMENT) {
            $rootLocalName = strtolower($reader->localName);
            break;
        }
    }

    if ($rootLocalName === 'sitemapindex') {
        $reader->close();
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);
        return [
            'ok' => false,
            'urls' => [],
            'truncated' => false,
            'total_parsed' => 0,
            'error' => 'URL is a <sitemapindex>, not a URL <urlset> sitemap',
        ];
    }

    if ($rootLocalName !== 'urlset') {
        $reader->close();
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);
        return [
            'ok' => false,
            'urls' => [],
            'truncated' => false,
            'total_parsed' => 0,
            'error' => 'Invalid sitemap XML or WAF block (expected <urlset>, got ' . ($rootLocalName ?? 'none') . ')',
        ];
    }

    $urls = [];
    $truncated = false;
    $inUrl = false;
    $currentLoc = null;
    $currentLastmod = null;

    while (@$reader->read()) {
        if ($reader->nodeType === XMLReader::ELEMENT) {
            $tag = strtolower($reader->localName);
            if ($tag === 'url') {
                if (count($urls) >= $limit) {
                    $truncated = true;
                    break;
                }
                $inUrl = true;
                $currentLoc = null;
                $currentLastmod = null;
            } elseif ($inUrl && $tag === 'loc') {
                $currentLoc = trim($reader->readString());
            } elseif ($inUrl && $tag === 'lastmod') {
                $val = trim($reader->readString());
                $currentLastmod = ($val !== '') ? $val : null;
            }
        } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
            if (strtolower($reader->localName) === 'url' && $inUrl) {
                if ($currentLoc !== null && $currentLoc !== '') {
                    if (!array_key_exists($currentLoc, $urls)) {
                        $urls[$currentLoc] = $currentLastmod;
                    }
                }
                $inUrl = false;
            }
        }
    }

    $xmlError = libxml_get_last_error();
    $reader->close();
    libxml_clear_errors();
    libxml_use_internal_errors($prevUseErrors);

    // If XML broke midway and we parsed zero URLs, treat as failed
    if ($xmlError !== false && count($urls) === 0) {
        return [
            'ok' => false,
            'urls' => [],
            'truncated' => false,
            'total_parsed' => 0,
            'error' => 'XML parse error: ' . trim($xmlError->message),
        ];
    }

    return [
        'ok' => true,
        'urls' => $urls,
        'truncated' => $truncated,
        'total_parsed' => count($urls),
        'error' => null,
    ];
}
