<?php
// Single-user authentication.
// The password hash lives in data/config.php — a PHP file that returns an
// array. data/ is blocked from web access by data/.htaccess, and even if the
// file were requested directly it would execute (printing nothing) rather
// than download. Move data/ outside the web root for an even stronger setup;
// see README.

declare(strict_types=1);

function config_path(): string
{
    return __DIR__ . '/../data/config.php';
}

function app_configured(): bool
{
    return is_file(config_path());
}

/** Whole protected config as an array (password hash + optional Google keys). */
function app_config(): array
{
    if (!app_configured()) {
        return [];
    }
    $cfg = require config_path();
    return is_array($cfg) ? $cfg : [];
}

function save_config(array $cfg): void
{
    $dir = dirname(config_path());
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $code = "<?php\n// DraftBoard configuration. Keep this file private.\nreturn "
        . var_export($cfg, true) . ";\n";
    file_put_contents(config_path(), $code, LOCK_EX);
}

function save_password_hash(string $hash): void
{
    $cfg = app_config();
    $cfg['password_hash'] = $hash;
    save_config($cfg);
}

function load_password_hash(): ?string
{
    $cfg = app_config();
    return isset($cfg['password_hash']) ? (string) $cfg['password_hash'] : null;
}

function session_boot(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function is_logged_in(): bool
{
    session_boot();
    return !empty($_SESSION['uid']);
}

function log_in(): void
{
    session_boot();
    session_regenerate_id(true);
    $_SESSION['uid'] = 1;
}

function log_out(): void
{
    session_boot();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], (bool) $p['secure'], (bool) $p['httponly']);
    }
    session_destroy();
}

function csrf_token(): string
{
    session_boot();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_check(): void
{
    session_boot();
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF'] ?? '');
    if (!is_string($sent) || !hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        http_response_code(403);
        exit('Invalid CSRF token.');
    }
}
