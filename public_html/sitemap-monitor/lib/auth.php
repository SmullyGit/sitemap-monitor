<?php
/**
 * Authentication helpers:
 * - Dashboard: password-only PHP session gate reading DASHBOARD_PASS from /sitemap-monitor-files/config.php
 * - REST API: custom X-API-Key header validated via hash_equals() against API_SECRET_KEY
 */

declare(strict_types=1);

function startSecureSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((int) ($_SERVER['SERVER_PORT'] ?? 80) === 443);

    session_set_cookie_params([
        'lifetime' => 86400 * 7,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

function isDashboardAuthenticated(): bool
{
    startSecureSession();
    return !empty($_SESSION['smully_authed']);
}

function verifyDashboardPassword(string $input): bool
{
    $configured = defined('DASHBOARD_PASS') ? (string) DASHBOARD_PASS : '';
    if ($configured === '') {
        return false;
    }

    // Support either a password_hash() digest or a plain password in /sitemap-monitor-files/config.php
    if (str_starts_with($configured, '$2y$') || str_starts_with($configured, '$argon2')) {
        return password_verify($input, $configured);
    }

    return hash_equals($configured, $input);
}

function loginDashboard(string $password): bool
{
    startSecureSession();
    if (!verifyDashboardPassword($password)) {
        return false;
    }
    session_regenerate_id(true);
    $_SESSION['smully_authed'] = true;
    return true;
}

function logoutDashboard(): void
{
    startSecureSession();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
}

function requireDashboardAuthJson(): void
{
    if (!isDashboardAuthenticated()) {
        jsonResponse(['error' => 'Unauthorized. Please log in.'], 401);
    }
}

/**
 * Extract X-API-Key header across Apache/CGI/FastCGI environments.
 */
function getApiKeyFromRequest(): string
{
    if (!empty($_SERVER['HTTP_X_API_KEY'])) {
        return trim((string) $_SERVER['HTTP_X_API_KEY']);
    }

    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strtolower((string) $name) === 'x-api-key') {
                return trim((string) $value);
            }
        }
    }

    return '';
}

function requireApiKeyAuth(): void
{
    $configured = defined('API_SECRET_KEY') ? (string) API_SECRET_KEY : '';
    $provided = getApiKeyFromRequest();

    if ($configured === '' || $provided === '' || !hash_equals($configured, $provided)) {
        jsonResponse(['error' => 'Unauthorized: invalid or missing X-API-Key header.'], 401);
    }
}
