<?php
/**
 * Smully XML Sitemap Monitor - Dashboard & Session-Protected CRUD Backend
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/bootstrap.php';

startSecureSession();

// Handle HTML form login / logout
$loginError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_action'])) {
    if ($_POST['form_action'] === 'login') {
        $pass = (string) ($_POST['password'] ?? '');
        if (loginDashboard($pass)) {
            header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
            exit;
        }
        $loginError = 'Invalid password.';
    } elseif ($_POST['form_action'] === 'logout') {
        logoutDashboard();
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    }
}

// Handle JSON UI API actions for the Vue SPA
if (isset($_GET['ui_action'])) {
    $uiAction = trim((string) $_GET['ui_action']);
    requireDashboardAuthJson();

    $params = readRequestParams();

    try {
        $pdo = getDb();

        switch ($uiAction) {
            case 'dashboard': {
                $projects = getDashboardSummary($pdo);
                $queueCounts = ['pending' => 0, 'processing' => 0, 'failed' => 0];
                $qStmt = $pdo->query("
                    SELECT status, COUNT(*) AS cnt
                    FROM crawl_queue
                    WHERE status IN ('pending', 'processing', 'failed')
                    GROUP BY status
                ");
                while ($r = $qStmt->fetch()) {
                    $queueCounts[$r['status']] = (int) $r['cnt'];
                }

                jsonResponse([
                    'ok' => true,
                    'timezone' => date_default_timezone_get(),
                    'server_time' => nowIso(),
                    'queue' => $queueCounts,
                    'projects' => $projects,
                ]);
                break;
            }

            case 'create_project': {
                $name = trim((string) ($params['name'] ?? ''));
                $day = (int) ($params['schedule_day'] ?? 1);
                $time = trim((string) ($params['schedule_time'] ?? '02:00'));

                if ($name === '') {
                    jsonResponse(['ok' => false, 'error' => 'Project name is required.'], 400);
                }
                if ($day < 0 || $day > 6) {
                    jsonResponse(['ok' => false, 'error' => 'Schedule day must be 0 (Sun) through 6 (Sat).'], 400);
                }
                if (!preg_match('/^\d{2}:\d{2}$/', $time)) {
                    jsonResponse(['ok' => false, 'error' => 'Schedule time must be HH:MM (24-hour).'], 400);
                }

                $stmt = $pdo->prepare("
                    INSERT INTO projects (name, schedule_day, schedule_time, created_at)
                    VALUES (:name, :day, :time, :created_at)
                ");
                $stmt->execute([
                    ':name' => $name,
                    ':day' => $day,
                    ':time' => $time,
                    ':created_at' => nowIso(),
                ]);

                jsonResponse(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
                break;
            }

            case 'update_project': {
                $id = (int) ($params['id'] ?? 0);
                $name = trim((string) ($params['name'] ?? ''));
                $day = (int) ($params['schedule_day'] ?? 1);
                $time = trim((string) ($params['schedule_time'] ?? '02:00'));

                if ($id <= 0 || $name === '') {
                    jsonResponse(['ok' => false, 'error' => 'Valid project ID and name are required.'], 400);
                }
                if ($day < 0 || $day > 6 || !preg_match('/^\d{2}:\d{2}$/', $time)) {
                    jsonResponse(['ok' => false, 'error' => 'Invalid schedule day or time.'], 400);
                }

                $stmt = $pdo->prepare("
                    UPDATE projects
                    SET name = :name, schedule_day = :day, schedule_time = :time
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':name' => $name,
                    ':day' => $day,
                    ':time' => $time,
                    ':id' => $id,
                ]);

                jsonResponse(['ok' => true]);
                break;
            }

            case 'delete_project': {
                $id = (int) ($params['id'] ?? 0);
                if ($id <= 0) {
                    jsonResponse(['ok' => false, 'error' => 'Invalid project ID.'], 400);
                }
                $stmt = $pdo->prepare("DELETE FROM projects WHERE id = :id");
                $stmt->execute([':id' => $id]);
                jsonResponse(['ok' => true]);
                break;
            }

            case 'queue_project': {
                $id = (int) ($params['id'] ?? 0);
                if ($id <= 0) {
                    jsonResponse(['ok' => false, 'error' => 'Invalid project ID.'], 400);
                }
                $queued = enqueueProject($pdo, $id);
                jsonResponse(['ok' => true, 'queued' => $queued]);
                break;
            }

            case 'create_sitemap': {
                $projectId = (int) ($params['project_id'] ?? 0);
                $url = trim((string) ($params['url'] ?? ''));

                if ($projectId <= 0) {
                    jsonResponse(['ok' => false, 'error' => 'A valid project is required.'], 400);
                }
                if (!isValidHttpUrl($url)) {
                    jsonResponse(['ok' => false, 'error' => 'Please enter a valid http:// or https:// sitemap URL.'], 400);
                }

                $stmt = $pdo->prepare("
                    INSERT INTO sitemaps (project_id, url, created_at)
                    VALUES (:project_id, :url, :created_at)
                ");
                $stmt->execute([
                    ':project_id' => $projectId,
                    ':url' => $url,
                    ':created_at' => nowIso(),
                ]);

                jsonResponse(['ok' => true, 'id' => (int) $pdo->lastInsertId()]);
                break;
            }

            case 'update_sitemap': {
                $id = (int) ($params['id'] ?? 0);
                $url = trim((string) ($params['url'] ?? ''));

                if ($id <= 0 || !isValidHttpUrl($url)) {
                    jsonResponse(['ok' => false, 'error' => 'Valid sitemap ID and URL are required.'], 400);
                }

                $stmt = $pdo->prepare("UPDATE sitemaps SET url = :url WHERE id = :id");
                $stmt->execute([':url' => $url, ':id' => $id]);
                jsonResponse(['ok' => true]);
                break;
            }

            case 'delete_sitemap': {
                $id = (int) ($params['id'] ?? 0);
                if ($id <= 0) {
                    jsonResponse(['ok' => false, 'error' => 'Invalid sitemap ID.'], 400);
                }
                $stmt = $pdo->prepare("DELETE FROM sitemaps WHERE id = :id");
                $stmt->execute([':id' => $id]);
                jsonResponse(['ok' => true]);
                break;
            }

            case 'queue_sitemap': {
                $id = (int) ($params['id'] ?? 0);
                if ($id <= 0) {
                    jsonResponse(['ok' => false, 'error' => 'Invalid sitemap ID.'], 400);
                }
                $added = enqueueSitemap($pdo, $id);
                jsonResponse(['ok' => true, 'queued' => $added ? 1 : 0]);
                break;
            }

            case 'sitemap_diff_urls': {
                $sitemapId = (int) ($params['sitemap_id'] ?? 0);
                if ($sitemapId <= 0) {
                    jsonResponse(['ok' => false, 'error' => 'Invalid sitemap ID.'], 400);
                }
                $changes = getChangedUrls($pdo, null, $sitemapId, null);
                jsonResponse(['ok' => true, 'changes' => $changes]);
                break;
            }

            case 'page_history': {
                $url = trim((string) ($params['url'] ?? ''));
                if ($url === '') {
                    jsonResponse(['ok' => false, 'error' => 'URL is required.'], 400);
                }
                $limit = isset($params['limit']) ? (int) $params['limit'] : 10;
                $entries = getPageDiffHistory($pdo, $url, $limit);
                jsonResponse(['ok' => true, 'entries' => $entries]);
                break;
            }

            default:
                jsonResponse(['ok' => false, 'error' => 'Unknown UI action.'], 400);
        }
    } catch (PDOException $e) {
        if (str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
            jsonResponse(['ok' => false, 'error' => 'A record with that name or URL already exists.'], 409);
        }
        jsonResponse(['ok' => false, 'error' => 'Database error: ' . $e->getMessage()], 500);
    } catch (Throwable $e) {
        jsonResponse(['ok' => false, 'error' => 'Error: ' . $e->getMessage()], 500);
    }
}

$authed = isDashboardAuthenticated();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Smully XML Sitemap Monitor</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<?php if (!$authed): ?>
    <div class="login-wrap">
        <div class="login-card">
            <h1>Smully Sitemap Monitor</h1>
            <p class="muted">Enter the team password from <code>/sitemap-monitor-files/config.php</code> to continue.</p>
            <?php if ($loginError !== ''): ?>
                <div class="alert alert-error"><?= htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <form method="post">
                <input type="hidden" name="form_action" value="login">
                <label for="password">Password</label>
                <input id="password" name="password" type="password" required autofocus placeholder="••••••••">
                <button type="submit" class="btn btn-primary full-width">Sign In</button>
            </form>
        </div>
    </div>
<?php else: ?>
    <div id="app" v-cloak>
        <header class="topbar">
            <div class="topbar-left">
                <h1>Smully XML Sitemap Monitor</h1>
                <span class="pill" v-if="timezone">{{ timezone }}</span>
                <span class="pill pill-info" title="Crawl queue status">
                    Queue: {{ queue.pending }} pending · {{ queue.processing }} running
                    <template v-if="queue.failed > 0"> · {{ queue.failed }} failed</template>
                </span>
            </div>
            <div class="topbar-right">
                <button class="btn" @click="openHelpModal()">How to Use</button>
                <button class="btn" @click="openHistoryModal()">URL History</button>
                <button class="btn" @click="loadDashboard()" :disabled="loading">Refresh</button>
                <button class="btn btn-primary" @click="openProjectModal()">+ New Project</button>
                <form method="post" style="display:inline">
                    <input type="hidden" name="form_action" value="logout">
                    <button type="submit" class="btn btn-ghost">Logout</button>
                </form>
            </div>
        </header>

        <main class="container">
            <div v-if="flash" :class="['alert', flashType === 'error' ? 'alert-error' : 'alert-ok']">
                {{ flash }}
            </div>

            <div v-if="!loading && projects.length === 0" class="empty-state">
                <p>No projects yet. Create a project and add XML sitemaps to begin monitoring.</p>
                <button class="btn btn-primary" @click="openProjectModal()">+ Create First Project</button>
            </div>

            <section v-for="project in projects" :key="project.id" class="project-card">
                <div class="project-header">
                    <div>
                        <h2>{{ project.name }}</h2>
                        <span class="muted small">
                            Schedule: <strong>{{ dayName(project.schedule_day) }} @ {{ project.schedule_time }}</strong>
                            <template v-if="project.last_queued_at"> · Last queued: {{ formatDate(project.last_queued_at) }}</template>
                        </span>
                    </div>
                    <div class="actions">
                        <button class="btn btn-sm" @click="queueProject(project)">Queue All</button>
                        <button class="btn btn-sm btn-primary" @click="openSitemapModal(project)">+ Add Sitemap</button>
                        <button class="btn btn-sm" @click="openProjectModal(project)">Edit</button>
                        <button class="btn btn-sm btn-danger" @click="deleteProject(project)">Delete</button>
                    </div>
                </div>

                <div v-if="project.sitemaps.length === 0" class="muted pad-sm">
                    No sitemaps in this project yet.
                </div>

                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Sitemap URL</th>
                                <th class="num">Discovered</th>
                                <th class="num">Updated</th>
                                <th class="num">Unchanged</th>
                                <th class="num">Removed</th>
                                <th class="center">Crawl Failed</th>
                                <th class="right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="sm in project.sitemaps" :key="sm.id">
                                <td>
                                    <div class="url-cell">
                                        <a :href="sm.url" target="_blank" rel="noopener">{{ sm.url }}</a>
                                        <span v-if="sm.queue_status" class="badge badge-queue">{{ sm.queue_status }}</span>
                                        <span v-if="sm.truncated" class="badge badge-warn" title="Sitemap exceeded 5,000 URL cap">5k cap</span>
                                    </div>
                                    <div class="muted tiny">
                                        <template v-if="sm.last_run_at">Last run: {{ formatDate(sm.last_run_at) }} ({{ sm.total_urls_parsed }} URLs)</template>
                                        <template v-else>Never crawled</template>
                                    </div>
                                </td>
                                <td class="num"><span :class="sm.discovered > 0 ? 'count-discovered' : 'muted'">{{ sm.discovered }}</span></td>
                                <td class="num"><span :class="sm.updated > 0 ? 'count-updated' : 'muted'">{{ sm.updated }}</span></td>
                                <td class="num muted">{{ sm.unchanged }}</td>
                                <td class="num"><span :class="sm.removed > 0 ? 'count-removed' : 'muted'">{{ sm.removed }}</span></td>
                                <td class="center">
                                    <span v-if="sm.crawl_failed" class="badge badge-error" :title="sm.error_message || 'Crawl failed'">FAILED</span>
                                    <span v-else-if="sm.last_run_id" class="badge badge-ok">OK</span>
                                    <span v-else class="muted">—</span>
                                </td>
                                <td class="right nowrap">
                                    <button class="btn btn-xs" @click="openDiffModal(sm)" :disabled="!sm.last_run_id">Inspect</button>
                                    <button class="btn btn-xs" @click="queueSitemap(sm)">Queue</button>
                                    <button class="btn btn-xs" @click="openSitemapModal(project, sm)">Edit</button>
                                    <button class="btn btn-xs btn-danger" @click="deleteSitemap(sm)">Del</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>

        <!-- Project Modal -->
        <div v-if="projectModal.open" class="modal-backdrop" @click.self="projectModal.open = false">
            <div class="modal">
                <h3>{{ projectModal.id ? 'Edit Project' : 'New Project' }}</h3>
                <form @submit.prevent="saveProject">
                    <label>Project Name</label>
                    <input v-model.trim="projectModal.name" required placeholder="e.g. Client Acme">

                    <div class="grid-2">
                        <div>
                            <label>Day of Week</label>
                            <select v-model.number="projectModal.schedule_day">
                                <option v-for="(label, idx) in days" :key="idx" :value="idx">{{ label }}</option>
                            </select>
                        </div>
                        <div>
                            <label>Time (SAST 24h)</label>
                            <input type="time" v-model="projectModal.schedule_time" required>
                        </div>
                    </div>

                    <div class="modal-actions">
                        <button type="button" class="btn" @click="projectModal.open = false">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Sitemap Modal -->
        <div v-if="sitemapModal.open" class="modal-backdrop" @click.self="sitemapModal.open = false">
            <div class="modal">
                <h3>{{ sitemapModal.id ? 'Edit Sitemap' : 'Add Sitemap' }}</h3>
                <p class="muted small">Project: <strong>{{ sitemapModal.projectName }}</strong></p>
                <form @submit.prevent="saveSitemap">
                    <label>XML Sitemap URL (must be a &lt;urlset&gt;, not a sitemap index)</label>
                    <input v-model.trim="sitemapModal.url" type="url" required placeholder="https://example.com/post-sitemap.xml">

                    <div class="modal-actions">
                        <button type="button" class="btn" @click="sitemapModal.open = false">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Inspect Diff URLs Modal -->
        <div v-if="diffModal.open" class="modal-backdrop" @click.self="diffModal.open = false">
            <div class="modal modal-lg">
                <h3>Latest Diff: {{ diffModal.url }}</h3>
                <p v-if="diffModal.errorMessage" class="alert alert-error">Last run error: {{ diffModal.errorMessage }}</p>
                <div class="tabs">
                    <button :class="['tab', diffModal.tab === 'discovered' ? 'active' : '']" @click="diffModal.tab = 'discovered'">
                        Discovered ({{ diffModal.changes.discovered.length }})
                    </button>
                    <button :class="['tab', diffModal.tab === 'updated' ? 'active' : '']" @click="diffModal.tab = 'updated'">
                        Updated ({{ diffModal.changes.updated.length }})
                    </button>
                    <button :class="['tab', diffModal.tab === 'removed' ? 'active' : '']" @click="diffModal.tab = 'removed'">
                        Removed ({{ diffModal.changes.removed.length }})
                    </button>
                </div>

                <div v-if="diffModal.loading" class="muted pad-sm">Loading...</div>
                <div v-else-if="diffModal.changes[diffModal.tab].length === 0" class="muted pad-sm">
                    No URLs in this state on the latest successful run.
                </div>
                <div v-else class="diff-list">
                    <div v-for="(item, i) in diffModal.changes[diffModal.tab]" :key="i" class="diff-row">
                        <a :href="item.url" target="_blank" rel="noopener">{{ item.url }}</a>
                        <span class="muted tiny">
                            <template v-if="diffModal.tab === 'updated'">{{ item.old_lastmod || 'none' }} → {{ item.new_lastmod || 'none' }}</template>
                            <template v-else-if="diffModal.tab === 'discovered'">lastmod: {{ item.new_lastmod || 'none' }}</template>
                            <template v-else>was: {{ item.old_lastmod || 'none' }}</template>
                        </span>
                    </div>
                </div>

                <div class="modal-actions">
                    <button class="btn" @click="diffModal.open = false">Close</button>
                </div>
            </div>
        </div>

        <!-- Exact-Match URL History Modal -->
        <div v-if="historyModal.open" class="modal-backdrop" @click.self="historyModal.open = false">
            <div class="modal modal-lg">
                <h3>Page Diff History (Exact URL Match)</h3>
                <form @submit.prevent="searchHistory" class="inline-form">
                    <input v-model.trim="historyModal.url" type="url" required placeholder="https://example.com/exact-page-url/">
                    <button type="submit" class="btn btn-primary" :disabled="historyModal.loading">Lookup</button>
                </form>

                <div v-if="historyModal.searched && historyModal.entries.length === 0" class="muted pad-sm">
                    No diff entries found for that exact URL.
                </div>
                <div v-else-if="historyModal.entries.length > 0" class="diff-list">
                    <div v-for="entry in historyModal.entries" :key="entry.diff_id" class="diff-row">
                        <div>
                            <span :class="['badge', 'badge-' + entry.change_type]">{{ entry.change_type }}</span>
                            <strong>{{ formatDate(entry.created_at) }}</strong>
                            <span class="muted tiny">({{ entry.project_name }})</span>
                        </div>
                        <span class="muted tiny">
                            {{ entry.old_lastmod || 'none' }} → {{ entry.new_lastmod || 'none' }}
                        </span>
                    </div>
                </div>

                <div class="modal-actions">
                    <button class="btn" @click="historyModal.open = false">Close</button>
                </div>
            </div>
        </div>

        <!-- How to Use Modal -->
        <div v-if="helpModal.open" class="modal-backdrop" @click.self="helpModal.open = false">
            <div class="modal modal-lg">
                <h3>How to Use</h3>
                <div class="help-content">
                    <div class="help-section">
                        <h4>Set Up a Project</h4>
                        <p>
                            A project can be for your own brand or your client's brand. Add your (or your client's)
                            sitemaps along with your competitors' sitemaps — focus on the ones listing content that
                            shows up in search engines, like blog posts, product category pages, and service pages.
                        </p>
                    </div>
                    <div class="help-section">
                        <h4>Pick the Right Sitemaps</h4>
                        <p>
                            The best sitemaps to add are focused ones like <code>page-sitemap.xml</code> or
                            <code>post-sitemap.xml</code>. Skip giant, noisy files like
                            <code>random-huge-product-feed-with-no-lastmods.xml</code> — they eat up your crawl
                            budget and bloat your dashboard for no real added value.
                        </p>
                    </div>
                    <div class="help-section">
                        <h4>What URL History Is For</h4>
                        <p>
                            Click <strong>URL History</strong> in the top bar and paste an exact page URL to see a
                            timeline of when that specific page was discovered, updated, or removed across past checks.
                        </p>
                    </div>
                </div>
                <div class="modal-actions">
                    <button class="btn btn-primary" @click="helpModal.open = false">Got it</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://unpkg.com/vue@3/dist/vue.global.prod.js"></script>
    <script src="app.js"></script>
<?php endif; ?>
</body>
</html>
