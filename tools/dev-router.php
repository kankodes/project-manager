<?php
/* Local preview only: php -S 127.0.0.1:8790 -t . tools/dev-router.php
   The built-in server ignores .htaccess, so this repeats its page rules for the swaps
   and its denials for upload/lib.php, upload/config.php, upload/*.json and media/.state/. */
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
$root = dirname(__DIR__);
if (preg_match('#^/upload/(lib\.php|insta-lib\.php|config\.php|.*\.json)$|^/media/\.state/#', $path)) {
    http_response_code(403);
    exit('Forbidden');
}
$pages = ['/' => 'index', '/index.html' => 'index', '/about.html' => 'about', '/services.html' => 'services',
          '/gallery.html' => 'gallery', '/contact.html' => 'contact'];
if (isset($pages[$path])) {
    $page = $pages[$path];
    $copy = "$root/media/p/" . ($page === 'index' ? 'home' : $page) . '.html';
    if (is_file($copy)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($copy);
        return true;
    }
    if (is_file("$root/media/.state/spots.json")) {
        $_GET['p'] = $page;
        require "$root/render.php";
        return true;
    }
}
return false;
