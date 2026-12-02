<?php
declare(strict_types=1);
require __DIR__ . '/config/config.php';
require __DIR__ . '/db/db.php';
require __DIR__ . '/db/schema.php';
require __DIR__ . '/inc/app.php';
ensure_schema();
$tz = setting('timezone', 'UTC');
if (in_array($tz, timezone_identifiers_list(), true)) date_default_timezone_set($tz);
csrf_check();
$r = get('r', 'dashboard');
$seg = explode('/', $r)[0];
if ($seg === 'login' || $seg === 'logout') { require __DIR__ . '/auth.php'; exit; }
require_login();
$mutatingGet = ['toggle', 'del', 'qdel', 'adel', 'release', 'default', 'delete', 'duplicate', 'snapshot', 'qdiscard', 'import_reset', 'backup_delete', 'start'];
$effectiveAction = get('a');
if ($seg === 'cbt' && $effectiveAction === '') $effectiveAction = 'start';
if ($_SERVER['REQUEST_METHOD'] === 'GET' && in_array($effectiveAction, $mutatingGet, true) && !hash_equals(csrf(), get('_t'))) {
    http_response_code(419); exit('This action link has expired. Reload the page and try again.');
}
$map = ['dashboard' => 'dashboard', 'admin' => 'admin', 'exams' => 'exams', 'cbt' => 'cbt', 'scores' => 'scores', 'payments' => 'payments', 'portal' => 'portal', 'reports' => 'reports', 'migrate' => 'migrate', 'profile' => 'profile'];
$file = __DIR__ . '/' . ($map[$seg] ?? 'dashboard') . '.php';
if (!is_file($file)) $file = __DIR__ . '/dashboard.php';
require $file;
