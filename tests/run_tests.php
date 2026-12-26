#!/usr/bin/env php
<?php
/**
 * Automated verification suite for parser, differ, scheduler, and queries.
 * Uses an in-memory SQLite database so it never touches production data.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/public_html/sitemap-monitor/lib/bootstrap.php';
require_once dirname(__DIR__) . '/sitemap-monitor-files/worker.php';

$passed = 0;
$failed = 0;

function assertEq($expected, $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
        echo "         Expected: " . var_export($expected, true) . "\n";
        echo "         Actual:   " . var_export($actual, true) . "\n";
    }
}

echo "=== 1. Parser Tests ===\n";

$xmlRun1 = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
  <url><loc>https://example.com/a</loc><lastmod>2026-01-01</lastmod></url>
  <url><loc>https://example.com/b</loc><lastmod>2026-01-02</lastmod></url>
  <url><loc>https://example.com/c</loc></url>
</urlset>
XML;

$p1 = parseSitemapXml($xmlRun1);
assertEq(true, $p1['ok'], 'Valid <urlset> parses OK');
assertEq(3, $p1['total_parsed'], 'Parsed 3 URLs');
assertEq(false, $p1['truncated'], 'Not truncated');
assertEq('2026-01-01', $p1['urls']['https://example.com/a'], 'Extracts lastmod');
assertEq(null, $p1['urls']['https://example.com/c'], 'Missing lastmod is null');

// Gzipped sitemap
$gz = gzencode($xmlRun1);
$pGz = parseSitemapXml($gz);
assertEq(true, $pGz['ok'], 'Gzipped sitemap parses OK');
assertEq(3, $pGz['total_parsed'], 'Gzipped sitemap has 3 URLs');

// Truncation cap test (cap at 2)
$pCap = parseSitemapXml($xmlRun1, 2);
assertEq(true, $pCap['ok'], 'Capped sitemap parses OK');
assertEq(2, $pCap['total_parsed'], 'Respects max URL cap');
assertEq(true, $pCap['truncated'], 'Sets truncated flag when cap exceeded');

// Reject WAF HTML 200 OK
$pWaf = parseSitemapXml('<html><body>Please verify you are human</body></html>');
assertEq(false, $pWaf['ok'], 'Rejects WAF HTML page');

// Reject sitemapindex
$pIdx = parseSitemapXml('<?xml version="1.0"?><sitemapindex><sitemap><loc>https://example.com/s1.xml</loc></sitemap></sitemapindex>');
assertEq(false, $pIdx['ok'], 'Rejects <sitemapindex>');

echo "\n=== 2. Diff Engine & Query Tests ===\n";

$pdo = getDb(':memory:');
assertEq(1, (int) $pdo->query('PRAGMA user_version')->fetchColumn(), 'Schema user_version = 1');

$pdo->prepare("INSERT INTO projects (name, schedule_day, schedule_time, created_at) VALUES ('Acme', 1, '09:00', :now)")
    ->execute([':now' => '2026-12-14T08:00:00+02:00']);
$projectId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO sitemaps (project_id, url, created_at) VALUES (:pid, 'https://example.com/sitemap.xml', :now)")
    ->execute([':pid' => $projectId, ':now' => '2026-12-14T08:00:00+02:00']);
$sitemapId = (int) $pdo->lastInsertId();

// Run 1: all 3 discovered
$r1 = processSitemapRun($pdo, $sitemapId, $p1);
assertEq('ok', $r1['status'], 'Run 1 status ok');
assertEq(3, $r1['discovered'], 'Run 1 discovered = 3');
assertEq(0, $r1['updated'], 'Run 1 updated = 0');
assertEq(0, $r1['unchanged'], 'Run 1 unchanged = 0');
assertEq(0, $r1['removed'], 'Run 1 removed = 0');

// Run 2: /a unchanged, /b updated, /c removed, /d discovered
$xmlRun2 = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
  <url><loc>https://example.com/a</loc><lastmod>2026-01-01</lastmod></url>
  <url><loc>https://example.com/b</loc><lastmod>2026-02-15</lastmod></url>
  <url><loc>https://example.com/d</loc><lastmod>2026-02-15</lastmod></url>
</urlset>
XML;
$r2 = processSitemapRun($pdo, $sitemapId, parseSitemapXml($xmlRun2));
assertEq(1, $r2['discovered'], 'Run 2 discovered = 1 (/d)');
assertEq(1, $r2['updated'], 'Run 2 updated = 1 (/b)');
assertEq(1, $r2['unchanged'], 'Run 2 unchanged = 1 (/a)');
assertEq(1, $r2['removed'], 'Run 2 removed = 1 (/c)');

// Verify no diff row was written for unchanged /a on Run 2
$aHistory = getPageDiffHistory($pdo, 'https://example.com/a', 10);
assertEq(1, count($aHistory), 'Unchanged /a only has 1 diff entry (initial discovered)');

// Verify /b has 2 diff entries (updated newest, discovered oldest)
$bHistory = getPageDiffHistory($pdo, 'https://example.com/b', 10);
assertEq(2, count($bHistory), '/b has 2 diff entries');
assertEq('updated', $bHistory[0]['change_type'], '/b newest diff is updated');
assertEq('2026-01-02', $bHistory[0]['old_lastmod'], '/b old_lastmod recorded');
assertEq('2026-02-15', $bHistory[0]['new_lastmod'], '/b new_lastmod recorded');

// Verify WAF failed run leaves pages untouched
$r3 = processSitemapRun($pdo, $sitemapId, $pWaf);
assertEq('failed', $r3['status'], 'WAF run marked failed');
$summary = getDashboardSummary($pdo, 'Acme');
assertEq(true, $summary[0]['sitemaps'][0]['crawl_failed'], 'Dashboard reports crawl_failed = true');

// Verify changed URLs query still reads latest successful run (Run 2)
$changed = getChangedUrls($pdo, 'Acme');
assertEq(1, count($changed['discovered']), 'Changed URLs discovered = 1');
assertEq(1, count($changed['updated']), 'Changed URLs updated = 1');
assertEq(1, count($changed['removed']), 'Changed URLs removed = 1');

echo "\n=== 3. Scheduler Tests ===\n";

// Project created Mon 2026-12-14 08:00, scheduled Mon 09:00
// At Mon 08:50 -> should NOT queue
$qBefore = runScheduler($pdo, new DateTimeImmutable('2026-12-14T08:50:00+02:00'));
assertEq(0, $qBefore, 'Does not queue before scheduled time');

// At Mon 09:10 -> SHOULD queue
$qAt = runScheduler($pdo, new DateTimeImmutable('2026-12-14T09:10:00+02:00'));
assertEq(1, $qAt, 'Queues at first 10-min tick after scheduled time');

// At Mon 09:20 -> should NOT double-queue
$qAfter = runScheduler($pdo, new DateTimeImmutable('2026-12-14T09:20:00+02:00'));
assertEq(0, $qAfter, 'Does not double-queue on next tick');

// Next week Mon 2026-12-21 09:05 -> SHOULD queue again (mark old queue item done first)
$pdo->exec("UPDATE crawl_queue SET status = 'done'");
$qNextWeek = runScheduler($pdo, new DateTimeImmutable('2026-12-21T09:05:00+02:00'));
assertEq(1, $qNextWeek, 'Queues again on next week scheduled slot');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
