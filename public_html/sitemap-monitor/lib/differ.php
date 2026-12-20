<?php
/**
 * Deterministic sitemap diff engine + shared query helpers for Dashboard and REST API.
 */

declare(strict_types=1);

/**
 * Record a failed crawl run for a sitemap without modifying existing pages or diffs.
 */
function recordFailedRun(PDO $pdo, int $sitemapId, string $errorMessage): int
{
    $stmt = $pdo->prepare("
        INSERT INTO crawl_runs (sitemap_id, status, truncated, total_urls_parsed, error_message, created_at)
        VALUES (:sitemap_id, 'failed', 0, 0, :error_message, :created_at)
    ");
    $stmt->execute([
        ':sitemap_id' => $sitemapId,
        ':error_message' => substr($errorMessage, 0, 1000),
        ':created_at' => nowIso(),
    ]);
    return (int) $pdo->lastInsertId();
}

/**
 * Diff parsed sitemap URLs against stored pages inside a single SQLite transaction.
 *
 * @param array{ok:bool, urls:array<string,?string>, truncated:bool, total_parsed:int, error:?string} $parseResult
 */
function processSitemapRun(PDO $pdo, int $sitemapId, array $parseResult): array
{
    if (empty($parseResult['ok'])) {
        $error = (string) ($parseResult['error'] ?? 'Unknown parse error');
        $runId = recordFailedRun($pdo, $sitemapId, $error);
        return [
            'run_id' => $runId,
            'status' => 'failed',
            'error' => $error,
        ];
    }

    $urls = $parseResult['urls'];
    $truncated = !empty($parseResult['truncated']) ? 1 : 0;
    $totalParsed = (int) ($parseResult['total_parsed'] ?? count($urls));
    $now = nowIso();

    $pdo->beginTransaction();
    try {
        // 1. Create the crawl_runs record
        $runStmt = $pdo->prepare("
            INSERT INTO crawl_runs (sitemap_id, status, truncated, total_urls_parsed, created_at)
            VALUES (:sitemap_id, 'ok', :truncated, :total_urls_parsed, :created_at)
        ");
        $runStmt->execute([
            ':sitemap_id' => $sitemapId,
            ':truncated' => $truncated,
            ':total_urls_parsed' => $totalParsed,
            ':created_at' => $now,
        ]);
        $runId = (int) $pdo->lastInsertId();

        // 2. Load existing pages for this sitemap
        $existingStmt = $pdo->prepare("
            SELECT id, url, status, current_lastmod
            FROM pages
            WHERE sitemap_id = :sitemap_id
        ");
        $existingStmt->execute([':sitemap_id' => $sitemapId]);

        $existing = [];
        while ($row = $existingStmt->fetch()) {
            $existing[$row['url']] = $row;
        }

        // Prepared statements for the loop
        $insertPage = $pdo->prepare("
            INSERT INTO pages (sitemap_id, url, status, current_lastmod, first_seen_run_id, last_seen_run_id, created_at)
            VALUES (:sitemap_id, :url, 'active', :lastmod, :run_id, :run_id, :created_at)
        ");
        $updatePageActive = $pdo->prepare("
            UPDATE pages
            SET status = 'active', current_lastmod = :lastmod, last_seen_run_id = :run_id
            WHERE id = :id
        ");
        $touchPageUnchanged = $pdo->prepare("
            UPDATE pages
            SET last_seen_run_id = :run_id
            WHERE id = :id
        ");
        $markPageRemoved = $pdo->prepare("
            UPDATE pages
            SET status = 'removed'
            WHERE id = :id
        ");
        $insertDiff = $pdo->prepare("
            INSERT INTO diffs (run_id, page_id, change_type, old_lastmod, new_lastmod, created_at)
            VALUES (:run_id, :page_id, :change_type, :old_lastmod, :new_lastmod, :created_at)
        ");

        $discovered = 0;
        $updated = 0;
        $unchanged = 0;
        $removed = 0;

        // 3. Process all URLs present in this crawl
        foreach ($urls as $url => $newLastmod) {
            if (!isset($existing[$url])) {
                // Brand new URL -> discovered
                $insertPage->execute([
                    ':sitemap_id' => $sitemapId,
                    ':url' => $url,
                    ':lastmod' => $newLastmod,
                    ':run_id' => $runId,
                    ':created_at' => $now,
                ]);
                $pageId = (int) $pdo->lastInsertId();

                $insertDiff->execute([
                    ':run_id' => $runId,
                    ':page_id' => $pageId,
                    ':change_type' => 'discovered',
                    ':old_lastmod' => null,
                    ':new_lastmod' => $newLastmod,
                    ':created_at' => $now,
                ]);
                $discovered++;
                continue;
            }

            $page = $existing[$url];
            $pageId = (int) $page['id'];
            $oldLastmod = $page['current_lastmod'];

            if ($page['status'] === 'removed') {
                // Reappeared URL -> discovered again
                $updatePageActive->execute([
                    ':lastmod' => $newLastmod,
                    ':run_id' => $runId,
                    ':id' => $pageId,
                ]);
                $insertDiff->execute([
                    ':run_id' => $runId,
                    ':page_id' => $pageId,
                    ':change_type' => 'discovered',
                    ':old_lastmod' => $oldLastmod,
                    ':new_lastmod' => $newLastmod,
                    ':created_at' => $now,
                ]);
                $discovered++;
            } elseif ($oldLastmod !== $newLastmod) {
                // Active URL with changed lastmod -> updated
                $updatePageActive->execute([
                    ':lastmod' => $newLastmod,
                    ':run_id' => $runId,
                    ':id' => $pageId,
                ]);
                $insertDiff->execute([
                    ':run_id' => $runId,
                    ':page_id' => $pageId,
                    ':change_type' => 'updated',
                    ':old_lastmod' => $oldLastmod,
                    ':new_lastmod' => $newLastmod,
                    ':created_at' => $now,
                ]);
                $updated++;
            } else {
                // Active URL, unchanged -> no diff row written (prevents bloat)
                $touchPageUnchanged->execute([
                    ':run_id' => $runId,
                    ':id' => $pageId,
                ]);
                $unchanged++;
            }

            // Mark as seen so we can detect removals below
            unset($existing[$url]);
        }

        // 4. Any remaining active pages not seen in this crawl -> removed
        foreach ($existing as $page) {
            if ($page['status'] !== 'active') {
                continue;
            }
            $pageId = (int) $page['id'];
            $markPageRemoved->execute([':id' => $pageId]);
            $insertDiff->execute([
                ':run_id' => $runId,
                ':page_id' => $pageId,
                ':change_type' => 'removed',
                ':old_lastmod' => $page['current_lastmod'],
                ':new_lastmod' => null,
                ':created_at' => $now,
            ]);
            $removed++;
        }

        // 5. Save summary counts on the run
        $finishStmt = $pdo->prepare("
            UPDATE crawl_runs
            SET discovered_count = :discovered,
                updated_count = :updated,
                unchanged_count = :unchanged,
                removed_count = :removed
            WHERE id = :id
        ");
        $finishStmt->execute([
            ':discovered' => $discovered,
            ':updated' => $updated,
            ':unchanged' => $unchanged,
            ':removed' => $removed,
            ':id' => $runId,
        ]);

        $pdo->commit();

        return [
            'run_id' => $runId,
            'status' => 'ok',
            'truncated' => (bool) $truncated,
            'total_urls_parsed' => $totalParsed,
            'discovered' => $discovered,
            'updated' => $updated,
            'unchanged' => $unchanged,
            'removed' => $removed,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Queue a single sitemap if it is not already pending or processing.
 */
function enqueueSitemap(PDO $pdo, int $sitemapId): bool
{
    $check = $pdo->prepare("
        SELECT id FROM crawl_queue
        WHERE sitemap_id = :sitemap_id AND status IN ('pending', 'processing')
        LIMIT 1
    ");
    $check->execute([':sitemap_id' => $sitemapId]);
    if ($check->fetch()) {
        return false;
    }

    $stmt = $pdo->prepare("
        INSERT INTO crawl_queue (sitemap_id, status, attempts, created_at)
        VALUES (:sitemap_id, 'pending', 0, :created_at)
    ");
    $stmt->execute([
        ':sitemap_id' => $sitemapId,
        ':created_at' => nowIso(),
    ]);
    return true;
}

/**
 * Queue all sitemaps belonging to a project. Returns number of newly queued sitemaps.
 */
function enqueueProject(PDO $pdo, int $projectId): int
{
    $stmt = $pdo->prepare("SELECT id FROM sitemaps WHERE project_id = :project_id ORDER BY id ASC");
    $stmt->execute([':project_id' => $projectId]);
    $count = 0;
    while ($row = $stmt->fetch()) {
        if (enqueueSitemap($pdo, (int) $row['id'])) {
            $count++;
        }
    }
    return $count;
}

/**
 * Fetch grouped dashboard summary (projects -> sitemaps -> latest crawl run stats).
 */
function getDashboardSummary(PDO $pdo, ?string $projectName = null): array
{
    $params = [];
    $where = '';
    if ($projectName !== null) {
        $where = 'WHERE p.name = :project_name';
        $params[':project_name'] = $projectName;
    }

    $sql = "
        SELECT
            p.id AS project_id,
            p.name AS project_name,
            p.schedule_day,
            p.schedule_time,
            p.last_queued_at,
            p.created_at AS project_created_at,
            s.id AS sitemap_id,
            s.url AS sitemap_url,
            s.created_at AS sitemap_created_at,
            r.id AS run_id,
            r.status AS run_status,
            r.truncated,
            r.total_urls_parsed,
            r.discovered_count,
            r.updated_count,
            r.unchanged_count,
            r.removed_count,
            r.error_message,
            r.created_at AS last_run_at,
            (
                SELECT q.status FROM crawl_queue q
                WHERE q.sitemap_id = s.id AND q.status IN ('pending', 'processing')
                ORDER BY q.id DESC LIMIT 1
            ) AS queue_status
        FROM projects p
        LEFT JOIN sitemaps s ON s.project_id = p.id
        LEFT JOIN crawl_runs r ON r.id = (
            SELECT r2.id FROM crawl_runs r2
            WHERE r2.sitemap_id = s.id
            ORDER BY r2.id DESC
            LIMIT 1
        )
        {$where}
        ORDER BY p.name COLLATE NOCASE ASC, s.id ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $projects = [];
    while ($row = $stmt->fetch()) {
        $pid = (int) $row['project_id'];
        if (!isset($projects[$pid])) {
            $projects[$pid] = [
                'id' => $pid,
                'name' => $row['project_name'],
                'schedule_day' => (int) $row['schedule_day'],
                'schedule_time' => $row['schedule_time'],
                'last_queued_at' => $row['last_queued_at'],
                'created_at' => $row['project_created_at'],
                'sitemaps' => [],
            ];
        }

        if ($row['sitemap_id'] !== null) {
            $hasRun = $row['run_id'] !== null;
            $projects[$pid]['sitemaps'][] = [
                'id' => (int) $row['sitemap_id'],
                'url' => $row['sitemap_url'],
                'created_at' => $row['sitemap_created_at'],
                'queue_status' => $row['queue_status'],
                'last_run_id' => $hasRun ? (int) $row['run_id'] : null,
                'last_run_at' => $row['last_run_at'],
                'crawl_failed' => $hasRun && $row['run_status'] === 'failed',
                'error_message' => $row['error_message'],
                'truncated' => $hasRun && ((int) $row['truncated'] === 1),
                'total_urls_parsed' => $hasRun ? (int) $row['total_urls_parsed'] : 0,
                'discovered' => $hasRun ? (int) $row['discovered_count'] : 0,
                'updated' => $hasRun ? (int) $row['updated_count'] : 0,
                'unchanged' => $hasRun ? (int) $row['unchanged_count'] : 0,
                'removed' => $hasRun ? (int) $row['removed_count'] : 0,
            ];
        }
    }

    return array_values($projects);
}

/**
 * Get changed URLs (discovered / updated / removed) from the latest successful run
 * of each sitemap in a project (or for a single sitemap_id).
 */
function getChangedUrls(PDO $pdo, ?string $projectName = null, ?int $sitemapId = null, ?string $state = null): array
{
    $where = [];
    $params = [];

    if ($projectName !== null) {
        $where[] = 'p.name = :project_name';
        $params[':project_name'] = $projectName;
    }
    if ($sitemapId !== null) {
        $where[] = 's.id = :sitemap_id';
        $params[':sitemap_id'] = $sitemapId;
    }
    if ($state !== null && in_array($state, ['discovered', 'updated', 'removed'], true)) {
        $where[] = 'd.change_type = :state';
        $params[':state'] = $state;
    }

    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $sql = "
        SELECT
            s.id AS sitemap_id,
            s.url AS sitemap_url,
            r.id AS run_id,
            r.created_at AS run_at,
            d.change_type,
            pg.url AS page_url,
            d.old_lastmod,
            d.new_lastmod
        FROM projects p
        INNER JOIN sitemaps s ON s.project_id = p.id
        INNER JOIN crawl_runs r ON r.id = (
            SELECT r2.id FROM crawl_runs r2
            WHERE r2.sitemap_id = s.id AND r2.status = 'ok'
            ORDER BY r2.id DESC
            LIMIT 1
        )
        INNER JOIN diffs d ON d.run_id = r.id
        INNER JOIN pages pg ON pg.id = d.page_id
        {$whereSql}
        ORDER BY d.change_type ASC, pg.url ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $grouped = [
        'discovered' => [],
        'updated' => [],
        'removed' => [],
    ];

    while ($row = $stmt->fetch()) {
        $type = $row['change_type'];
        $grouped[$type][] = [
            'url' => $row['page_url'],
            'sitemap_id' => (int) $row['sitemap_id'],
            'sitemap_url' => $row['sitemap_url'],
            'old_lastmod' => $row['old_lastmod'],
            'new_lastmod' => $row['new_lastmod'],
            'run_at' => $row['run_at'],
        ];
    }

    return $grouped;
}

/**
 * Lookup the last N diff entries for an exact-match page URL, newest first.
 */
function getPageDiffHistory(PDO $pdo, string $url, int $limit = 10): array
{
    $limit = max(1, min(50, $limit));

    $stmt = $pdo->prepare("
        SELECT
            d.id AS diff_id,
            d.change_type,
            d.old_lastmod,
            d.new_lastmod,
            d.created_at,
            pg.url AS page_url,
            pg.status AS current_status,
            pg.current_lastmod,
            s.url AS sitemap_url,
            p.name AS project_name
        FROM pages pg
        INNER JOIN diffs d ON d.page_id = pg.id
        INNER JOIN sitemaps s ON s.id = pg.sitemap_id
        INNER JOIN projects p ON p.id = s.project_id
        WHERE pg.url = :url
        ORDER BY d.id DESC
        LIMIT :limit
    ");
    $stmt->bindValue(':url', $url, PDO::PARAM_STR);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll();
}
