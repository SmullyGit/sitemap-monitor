<?php
/**
 * SQLite database connection and PRAGMA user_version schema migrations.
 */

declare(strict_types=1);

/**
 * Open (or reuse) a SQLite PDO connection with WAL mode, foreign keys, and auto-migrations.
 */
function getDb(?string $dbPath = null): PDO
{
    static $connections = [];
    $path = $dbPath ?? DB_PATH;

    if (isset($connections[$path])) {
        return $connections[$path];
    }

    if ($path !== ':memory:') {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
    }

    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');
    if ($path !== ':memory:') {
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA synchronous = NORMAL;');
    }

    runMigrations($pdo);

    $connections[$path] = $pdo;
    return $pdo;
}

/**
 * Run forward-only schema migrations tracked via SQLite PRAGMA user_version.
 */
function runMigrations(PDO $pdo): void
{
    $version = (int) $pdo->query('PRAGMA user_version')->fetchColumn();

    if ($version < 1) {
        $pdo->beginTransaction();
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS projects (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL UNIQUE,
                    schedule_day INTEGER NOT NULL DEFAULT 1 CHECK (schedule_day BETWEEN 0 AND 6),
                    schedule_time TEXT NOT NULL DEFAULT '02:00',
                    last_queued_at TEXT NULL,
                    created_at TEXT NOT NULL
                );

                CREATE TABLE IF NOT EXISTS sitemaps (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    project_id INTEGER NOT NULL,
                    url TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                    UNIQUE (project_id, url)
                );

                CREATE TABLE IF NOT EXISTS crawl_queue (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    sitemap_id INTEGER NOT NULL,
                    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'processing', 'done', 'failed')),
                    attempts INTEGER NOT NULL DEFAULT 0,
                    error_message TEXT NULL,
                    created_at TEXT NOT NULL,
                    started_at TEXT NULL,
                    completed_at TEXT NULL,
                    FOREIGN KEY (sitemap_id) REFERENCES sitemaps(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS crawl_runs (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    sitemap_id INTEGER NOT NULL,
                    status TEXT NOT NULL CHECK (status IN ('ok', 'failed')),
                    truncated INTEGER NOT NULL DEFAULT 0,
                    total_urls_parsed INTEGER NOT NULL DEFAULT 0,
                    discovered_count INTEGER NOT NULL DEFAULT 0,
                    updated_count INTEGER NOT NULL DEFAULT 0,
                    unchanged_count INTEGER NOT NULL DEFAULT 0,
                    removed_count INTEGER NOT NULL DEFAULT 0,
                    error_message TEXT NULL,
                    created_at TEXT NOT NULL,
                    FOREIGN KEY (sitemap_id) REFERENCES sitemaps(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS pages (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    sitemap_id INTEGER NOT NULL,
                    url TEXT NOT NULL,
                    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'removed')),
                    current_lastmod TEXT NULL,
                    first_seen_run_id INTEGER NULL,
                    last_seen_run_id INTEGER NULL,
                    created_at TEXT NOT NULL,
                    FOREIGN KEY (sitemap_id) REFERENCES sitemaps(id) ON DELETE CASCADE,
                    FOREIGN KEY (first_seen_run_id) REFERENCES crawl_runs(id) ON DELETE SET NULL,
                    FOREIGN KEY (last_seen_run_id) REFERENCES crawl_runs(id) ON DELETE SET NULL,
                    UNIQUE (sitemap_id, url)
                );

                CREATE TABLE IF NOT EXISTS diffs (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    run_id INTEGER NOT NULL,
                    page_id INTEGER NOT NULL,
                    change_type TEXT NOT NULL CHECK (change_type IN ('discovered', 'updated', 'removed')),
                    old_lastmod TEXT NULL,
                    new_lastmod TEXT NULL,
                    created_at TEXT NOT NULL,
                    FOREIGN KEY (run_id) REFERENCES crawl_runs(id) ON DELETE CASCADE,
                    FOREIGN KEY (page_id) REFERENCES pages(id) ON DELETE CASCADE
                );

                CREATE INDEX IF NOT EXISTS idx_sitemaps_project ON sitemaps(project_id);
                CREATE INDEX IF NOT EXISTS idx_crawl_queue_status ON crawl_queue(status, id ASC);
                CREATE INDEX IF NOT EXISTS idx_crawl_queue_sitemap ON crawl_queue(sitemap_id, status);
                CREATE INDEX IF NOT EXISTS idx_crawl_runs_sitemap ON crawl_runs(sitemap_id, id DESC);
                CREATE INDEX IF NOT EXISTS idx_pages_url ON pages(url);
                CREATE INDEX IF NOT EXISTS idx_pages_sitemap_status ON pages(sitemap_id, status);
                CREATE INDEX IF NOT EXISTS idx_diffs_page_id ON diffs(page_id, id DESC);
                CREATE INDEX IF NOT EXISTS idx_diffs_run_type ON diffs(run_id, change_type);
            ");

            $pdo->exec('PRAGMA user_version = 1;');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
