<?php
/**
 * Smully XML Sitemap Monitor - REST API for Claude & Agents
 *
 * Authentication: Pass secret key in the `X-API-Key` HTTP header.
 * Parameters may be passed via query string (GET) or JSON body (POST).
 *
 * Endpoints:
 *   ?action=projects
 *   ?action=sitemaps&project=<project_name>
 *   ?action=diff_summary&project=<project_name>
 *   ?action=diff_urls&project=<project_name>[&state=discovered|updated|removed]
 *   ?action=page_history&url=<exact_page_url>[&limit=10]
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/bootstrap.php';

requireApiKeyAuth();

$params = readRequestParams();
$action = trim((string) ($params['action'] ?? ''));

try {
    $pdo = getDb();

    switch ($action) {
        case 'projects': {
            $rows = $pdo->query("
                SELECT id, name, schedule_day, schedule_time, last_queued_at, created_at
                FROM projects
                ORDER BY name COLLATE NOCASE ASC
            ")->fetchAll();

            jsonResponse([
                'ok' => true,
                'projects' => array_map(static fn(array $r): array => [
                    'id' => (int) $r['id'],
                    'name' => $r['name'],
                    'schedule_day' => (int) $r['schedule_day'],
                    'schedule_time' => $r['schedule_time'],
                    'last_queued_at' => $r['last_queued_at'],
                    'created_at' => $r['created_at'],
                ], $rows),
            ]);
            break;
        }

        case 'sitemaps': {
            $projectName = trim((string) ($params['project'] ?? ''));
            if ($projectName === '') {
                jsonResponse(['ok' => false, 'error' => 'Missing required parameter: project'], 400);
            }

            $projStmt = $pdo->prepare("SELECT id, name FROM projects WHERE name = :name");
            $projStmt->execute([':name' => $projectName]);
            $project = $projStmt->fetch();
            if (!$project) {
                jsonResponse(['ok' => false, 'error' => "Project not found: {$projectName}"], 404);
            }

            $stmt = $pdo->prepare("
                SELECT id, url, created_at
                FROM sitemaps
                WHERE project_id = :project_id
                ORDER BY id ASC
            ");
            $stmt->execute([':project_id' => (int) $project['id']]);
            $sitemaps = $stmt->fetchAll();

            jsonResponse([
                'ok' => true,
                'project' => $project['name'],
                'sitemaps' => array_map(static fn(array $s): array => [
                    'id' => (int) $s['id'],
                    'url' => $s['url'],
                    'created_at' => $s['created_at'],
                ], $sitemaps),
            ]);
            break;
        }

        case 'diff_summary': {
            $projectName = trim((string) ($params['project'] ?? ''));
            if ($projectName === '') {
                jsonResponse(['ok' => false, 'error' => 'Missing required parameter: project'], 400);
            }

            $summary = getDashboardSummary($pdo, $projectName);
            if (count($summary) === 0) {
                jsonResponse(['ok' => false, 'error' => "Project not found: {$projectName}"], 404);
            }

            jsonResponse([
                'ok' => true,
                'project' => $summary[0],
            ]);
            break;
        }

        case 'diff_urls': {
            $projectName = trim((string) ($params['project'] ?? ''));
            if ($projectName === '') {
                jsonResponse(['ok' => false, 'error' => 'Missing required parameter: project'], 400);
            }

            $projStmt = $pdo->prepare("SELECT id, name FROM projects WHERE name = :name");
            $projStmt->execute([':name' => $projectName]);
            if (!$projStmt->fetch()) {
                jsonResponse(['ok' => false, 'error' => "Project not found: {$projectName}"], 404);
            }

            $state = isset($params['state']) && $params['state'] !== '' ? trim((string) $params['state']) : null;
            if ($state !== null && !in_array($state, ['discovered', 'updated', 'removed'], true)) {
                jsonResponse(['ok' => false, 'error' => 'Invalid state. Allowed: discovered, updated, removed'], 400);
            }

            $urls = getChangedUrls($pdo, $projectName, null, $state);

            jsonResponse([
                'ok' => true,
                'project' => $projectName,
                'state_filter' => $state,
                'changes' => $state !== null ? [$state => $urls[$state]] : $urls,
            ]);
            break;
        }

        case 'page_history': {
            $url = trim((string) ($params['url'] ?? ''));
            if ($url === '') {
                jsonResponse(['ok' => false, 'error' => 'Missing required parameter: url'], 400);
            }
            $limit = isset($params['limit']) ? (int) $params['limit'] : 10;
            $entries = getPageDiffHistory($pdo, $url, $limit);

            jsonResponse([
                'ok' => true,
                'url' => $url,
                'count' => count($entries),
                'entries' => $entries,
            ]);
            break;
        }

        default: {
            jsonResponse([
                'ok' => false,
                'error' => 'Unknown or missing action.',
                'available_actions' => [
                    'projects',
                    'sitemaps (requires: project)',
                    'diff_summary (requires: project)',
                    'diff_urls (requires: project; optional: state=discovered|updated|removed)',
                    'page_history (requires: url; optional: limit=10)',
                ],
            ], 400);
        }
    }
} catch (Throwable $e) {
    jsonResponse(['ok' => false, 'error' => 'Server error: ' . $e->getMessage()], 500);
}
