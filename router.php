<?php
// Router lokal untuk `php -S localhost:8080 router.php` (run.bat): mengarahkan `/`, `/home.html` -> home.php, dan `/foodies/<id>` -> foodies/cafe.html.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/(api/config(\.example)?\.php|db/|tests/|router\.php|run\.bat)#i', $path)) {
    http_response_code(403);
    exit('Forbidden');
}
if ($path === '/' || $path === '/home.html') {
    require __DIR__ . '/home.php';
    return true;
}
if (preg_match('#^/foodies/\d+/?$#', $path)) {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/foodies/cafe.html');
    return true;
}
return false;
