#!/usr/bin/env php
<?php
/**
 * Smully XML Sitemap Monitor - CLI Cron Worker
 *
 * Schedule this in your host's Cron Jobs panel (e.g. every 10 minutes):
 *   php /usr/home/<user>/sitemap-monitor-files/worker.php
 *
 * Safe to run repeatedly: guarded by flock(), processes at most CRON_BATCH_SIZE
 * sitemaps sequentially with CRAWL_DELAY_SECONDS between requests.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

// Load config first so APP_DIR can be customized in /sitemap-monitor-files/config.php
$configPath = __DIR__ . '/config.php';
if (!is_file($configPath)) {
    $configPath = __DIR__ . '/config.example.php';
}
require_once $configPath;

$appDir = defined('APP_DIR') ? APP_DIR : (dirname(__DIR__) . '/public_html/sitemap-monitor');
require_once $appDir . '/lib/bootstrap.php';

/**
 * Compute the most recent scheduled DateTimeImmutable at or before $now.
 */
function getMostRecentScheduledSlot(int $scheduleDay, string $scheduleTime, DateTimeImmutable $now): DateTimeImmutable
{
    $parts = explode(':', $scheduleTime);
    $hour = isset($parts[0]) ? max(0, min(23, (int) $parts[0])) : 2;
    $minute = isset($parts[1]) ? max(0, min(59, (int) $parts[1])) : 0;

    $todayDow = (int) $now->format('w'); // 0 (Sun) .. 6 (Sat)
    $daysBack = ($todayDow - $scheduleDay + 7) % 7;

    $slot = $now->modify("-{$daysBack} days")->setTime($hour, $minute, 0);
    if ($slot > $now) {
        $slot = $slot->modify('-7 days');
    }
    return $slot;
}

/**
 * Enqueue projects whose scheduled weekly window has arrived since their last_queued_at (or created_at).
 */
function runScheduler(PDO $pdo, ?DateTimeImmutable $now = null): int
{
    $now = $now ?? new DateTimeImmutable('now');
    $projects = $pdo->query("
        SELECT id, name, schedule_day, schedule_time, last_queued_at, created_at
        FROM projects
        ORDER BY id ASC
    ")->fetchAll();

    $queuedTotal = 0;
    $updateQueued = $pdo->prepare("UPDATE projects SET last_queued_at = :now WHERE id = :id");

    foreach ($projects as $project) {
        $slot = getMostRecentScheduledSlot(
            (int) $project['schedule_day'],
            (string) $project['schedule_time'],
            $now
        );

        $baselineStr = $project['last_queued_at'] ?? $project['created_at'];
        try {
            $baseline = new DateTimeImmutable((string) $baselineStr);
        } catch (Throwable $e) {
            $baseline = new DateTimeImmutable('1970-01-01T00:00:00+00:00');
        }

        if ($slot > $baseline) {
            $added = enqueueProject($pdo, (int) $project['id']);
            $updateQueued->execute([
                ':now' => $now->format('Y-m-d\TH:i:sP'),
                ':id' => (int) $project['id'],
            ]);
            $queuedTotal += $added;
            echo "[scheduler] Queued project '{$project['name']}' ({$added} sitemap(s))\n";
        }
    }

    return $queuedTotal;
}

/**
 * Recover queue rows stuck in 'processing' for > 30 minutes (e.g., if host killed PHP).
 */
function recoverStaleQueueItems(PDO $pdo): void
{
    $cutoff = (new DateTimeImmutable('-30 minutes'))->format('Y-m-d\TH:i:sP');
    $stmt = $pdo->prepare("
        UPDATE crawl_queue
        SET status = 'failed',
            error_message = 'Timed out / interrupted while processing',
            completed_at = :now
        WHERE status = 'processing' AND started_at IS NOT NULL AND started_at < :cutoff
    ");
    $stmt->execute([
        ':now' => nowIso(),
        ':cutoff' => $cutoff,
    ]);
}

/**
 * Process up to $batchSize pending sitemaps sequentially with $delaySeconds between fetches.
 */
function processQueueBatch(PDO $pdo, int $batchSize, int $delaySeconds): int
{
    recoverStaleQueueItems($pdo);

    $stmt = $pdo->prepare("
        SELECT q.id AS queue_id, q.sitemap_id, s.url
        FROM crawl_queue q
        INNER JOIN sitemaps s ON s.id = q.sitemap_id
        WHERE q.status = 'pending'
        ORDER BY q.id ASC
        LIMIT :limit
    ");
    $stmt->bindValue(':limit', $batchSize, PDO::PARAM_INT);
    $stmt->execute();
    $jobs = $stmt->fetchAll();

    $markProcessing = $pdo->prepare("
        UPDATE crawl_queue
        SET status = 'processing', attempts = attempts + 1, started_at = :now
        WHERE id = :id
    ");
    $markDone = $pdo->prepare("
        UPDATE crawl_queue
        SET status = 'done', error_message = NULL, completed_at = :now
        WHERE id = :id
    ");
    $markFailed = $pdo->prepare("
        UPDATE crawl_queue
        SET status = 'failed', error_message = :error, completed_at = :now
        WHERE id = :id
    ");

    $processed = 0;
    $totalJobs = count($jobs);

    foreach ($jobs as $index => $job) {
        $queueId = (int) $job['queue_id'];
        $sitemapId = (int) $job['sitemap_id'];
        $url = (string) $job['url'];

        $markProcessing->execute([':now' => nowIso(), ':id' => $queueId]);
        echo "[worker] Fetching sitemap #{$sitemapId}: {$url}\n";

        try {
            $fetch = fetchSitemap($url);
            if (!$fetch['ok']) {
                $err = (string) ($fetch['error'] ?? 'Fetch failed');
                recordFailedRun($pdo, $sitemapId, $err);
                $markFailed->execute([':error' => $err, ':now' => nowIso(), ':id' => $queueId]);
                echo "[worker] FAILED fetch #{$sitemapId}: {$err}\n";
            } else {
                $parsed = parseSitemapXml($fetch['body']);
                $result = processSitemapRun($pdo, $sitemapId, $parsed);
                if ($result['status'] === 'failed') {
                    $err = (string) ($result['error'] ?? 'Parse failed');
                    $markFailed->execute([':error' => $err, ':now' => nowIso(), ':id' => $queueId]);
                    echo "[worker] FAILED parse #{$sitemapId}: {$err}\n";
                } else {
                    $markDone->execute([':now' => nowIso(), ':id' => $queueId]);
                    $trunc = $result['truncated'] ? ' [TRUNCATED @ 5000]' : '';
                    echo "[worker] OK #{$sitemapId} (via {$fetch['via']}): +{$result['discovered']} ~{$result['updated']} ={$result['unchanged']} -{$result['removed']}{$trunc}\n";
                }
            }
        } catch (Throwable $e) {
            $err = 'Unhandled exception: ' . $e->getMessage();
            recordFailedRun($pdo, $sitemapId, $err);
            $markFailed->execute([':error' => $err, ':now' => nowIso(), ':id' => $queueId]);
            echo "[worker] ERROR #{$sitemapId}: {$err}\n";
        }

        $processed++;

        if ($delaySeconds > 0 && $index < $totalJobs - 1) {
            sleep($delaySeconds);
        }
    }

    return $processed;
}

// Only execute main loop when invoked directly (allows tests to include helper functions cleanly)
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $lockPath = defined('LOCK_FILE') ? LOCK_FILE : (__DIR__ . '/data/worker.lock');
    $lockDir = dirname($lockPath);
    if (!is_dir($lockDir)) {
        mkdir($lockDir, 0750, true);
    }

    $lockHandle = fopen($lockPath, 'c+');
    if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
        echo "[worker] Another worker instance is already running. Exiting.\n";
        exit(0);
    }

    try {
        $pdo = getDb();
        runScheduler($pdo);

        $batchSize = defined('CRON_BATCH_SIZE') ? (int) CRON_BATCH_SIZE : 5;
        $delaySeconds = defined('CRAWL_DELAY_SECONDS') ? (int) CRAWL_DELAY_SECONDS : 5;
        processQueueBatch($pdo, $batchSize, $delaySeconds);
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}
