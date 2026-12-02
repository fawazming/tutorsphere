<?php
/* Router for PHP's built-in server: php -S localhost:8000 router.php
   Blocks direct downloads of the database, config and source folders. */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
foreach (['/storage/', '/config/', '/db/', '/inc/'] as $blocked) {
    if (str_starts_with($path, $blocked)) { http_response_code(404); exit('Not found'); }
}
if ($path !== '/' && is_file(__DIR__ . $path)) return false;
require __DIR__ . '/index.php';
