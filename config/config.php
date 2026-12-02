<?php
declare(strict_types=1);
define('BASE', dirname(__DIR__));
define('APP_NAME', 'TutorSphere');
define('STORAGE', BASE . '/storage');
if (!is_dir(STORAGE)) @mkdir(STORAGE, 0775, true);
if (session_status() !== PHP_SESSION_ACTIVE) {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $secure]);
    session_start();
}
function app_version(): string {
    static $v = null;
    if ($v !== null) return $v;
    $f = BASE . '/VERSION';
    $v = is_file($f) ? trim((string)file_get_contents($f)) : '';
    return $v = ($v !== '' ? $v : '1.0.0');
}
function db_config(): array {
    static $c = null;
    if ($c !== null) return $c;
    $f = BASE . '/config/db.local.php';
    return $c = is_file($f) ? (require $f) : ['driver' => 'sqlite'];
}
