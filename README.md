# Smully XML Sitemap Monitor

A lightweight, self-hosted tool that watches XML sitemaps on a schedule and tells you what changed from week to week.

![Smully XML Sitemap Monitor Dashboard](public_html/sitemap-monitor/sitemap-monitor.png)

Most websites publish one or more XML sitemaps listing their pages and last-modified dates. By checking your own sitemaps and your competitors' sitemaps on a regular weekly or monthly cadence, you can see **new pages published**, **existing pages updated**, and **pages removed**—giving you practical competitive SEO intelligence to spot content pushes, site restructures, and pruning early so you can respond to changes in the SERPs.

Built to run on cheap **shared Apache hosting** (PHP + SQLite + Vue 3 via CDN) with plain FTP uploads, no SSH, and zero Composer dependencies.

## What It Does

- **Group sitemaps by project** (clients, competitors, or your own properties) and set a weekly day and time for each project.
- **Automatic diff tracking** — records only real changes (`discovered`, `updated`, `removed`) so your database stays small and readable.
- **Simple web dashboard** — password-protected table showing counts per sitemap, one-click manual queueing, a diff URL inspector, and exact-match page history lookup.
- **Built-in REST API** — query summaries, changed URLs, and page history from scripts, Claude, or other AI agents using an `X-API-Key` header.
- **WAF-friendly fetching** — fetches directly with PHP cURL, with optional fallback to Apify's `ghost-fetch` for WAF-protected sitemaps.

## Requirements

- Shared Apache host (or any PHP 8.0+ environment) with `pdo_sqlite`, `xmlreader`, and `curl` enabled
- A standard Cron job (e.g., every 10 minutes or every 2 hours)
- FTP access (no SSH or build step required)

## Server Folder Layout (FTP)

You only need to upload **two folders** to your hosting account—one private folder above `public_html` (`sitemap-monitor-files/`) and one web folder inside `public_html` (`sitemap-monitor/`). You do **not** need to upload `README.md`, `LICENSE`, or `tests/` to your server.

```text
/
├── sitemap-monitor-files/          # Upload above public_html (keeps secrets, DB & cron private)
│   ├── config.php                  # Copy from config.example.php & set your keys
│   ├── worker.php                  # Triggered by your host's Cron Jobs panel
│   └── data/
│       └── sitemap_monitor.sqlite  # Created automatically on first run
└── public_html/
    └── sitemap-monitor/            # (Rename if desired; update APP_DIR in config.php)
        ├── .htaccess
        ├── index.php               # Dashboard UI (Vue 3 CDN + session login gate)
        ├── api.php                 # REST API for scripts / AI agents (X-API-Key header)
        ├── app.js
        ├── style.css
        ├── sitemap-monitor.png
        └── lib/
            ├── auth.php
            ├── bootstrap.php
            ├── db.php
            ├── differ.php
            ├── fetcher.php
            └── parser.php
```

## Setup Steps (FTP)

1. Upload `sitemap-monitor-files/` above `public_html`, and upload `public_html/sitemap-monitor/` into your `public_html/` folder.
2. Inside `sitemap-monitor-files/`, copy `config.example.php` to `config.php` and configure:
   - `DASHBOARD_PASS` — password for the web dashboard (plain text or a PHP `password_hash()` string)
   - `API_SECRET_KEY` — random secret key sent in the `X-API-Key` header for API calls
   - `FETCH_MODE` — `direct` (PHP cURL only), `direct_then_ghost` (cURL first, Apify fallback), or `ghost_fetch`
   - `APIFY_TOKEN` — optional; only needed if using `ghost_fetch` / `direct_then_ghost`
   - `APP_TIMEZONE` — defaults to `Africa/Johannesburg`; set to your local timezone
3. Make sure `sitemap-monitor-files/data/` is writable by PHP.
4. Visit `https://your-domain/sitemap-monitor/` and sign in — the SQLite database and schema are created automatically on first load.
5. In your **shared host's Cron Jobs panel**, schedule `sitemap-monitor-files/worker.php` to run periodically (e.g. every 10 minutes or every 2 hours):
   ```bash
   php /path/to/your/home/sitemap-monitor-files/worker.php
   ```
   *(If your host limits cron frequency to every 1–2 hours, increase `CRON_BATCH_SIZE` in `sitemap-monitor-files/config.php` to `15` or `20` so larger projects finish in 1–2 ticks.)*

## REST API (`api.php`)

Authenticate every request with the `X-API-Key` header. Parameters can be passed via query string (`GET`) or JSON body (`POST`).

### 1. List all projects
```bash
curl -H "X-API-Key: YOUR_KEY" \
  "https://your-domain/sitemap-monitor/api.php?action=projects"
```

### 2. List sitemaps for a project
```bash
curl -X POST -H "X-API-Key: YOUR_KEY" -H "Content-Type: application/json" \
  -d '{"action":"sitemaps","project":"Client Acme"}' \
  "https://your-domain/sitemap-monitor/api.php"
```

### 3. Diff summary (latest run per sitemap)
```bash
curl -X POST -H "X-API-Key: YOUR_KEY" -H "Content-Type: application/json" \
  -d '{"action":"diff_summary","project":"Client Acme"}' \
  "https://your-domain/sitemap-monitor/api.php"
```

### 4. Changed URLs (discovered / updated / removed — excludes unchanged)
```bash
curl -X POST -H "X-API-Key: YOUR_KEY" -H "Content-Type: application/json" \
  -d '{"action":"diff_urls","project":"Client Acme"}' \
  "https://your-domain/sitemap-monitor/api.php"
```
Optional filter: `"state": "discovered" | "updated" | "removed"`.

### 5. Exact-match page diff history (last N changes, default 10)
```bash
curl -X POST -H "X-API-Key: YOUR_KEY" -H "Content-Type: application/json" \
  -d '{"action":"page_history","url":"https://example.com/pricing/","limit":10}' \
  "https://your-domain/sitemap-monitor/api.php"
```

## Local Tests

Run the offline, in-memory SQLite test suite with PHP CLI:

```bash
php tests/run_tests.php
```

## License

Licensed under the [Apache License 2.0](LICENSE).
