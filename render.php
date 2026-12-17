<?php
/* Serves a page with the client's photo and video swaps drawn in (see upload/lib.php).
   .htaccess sends a page here only while swaps exist and its ready-made copy in media/p/ is
   missing, e.g. right after a deploy cleared the copies. It draws the copy, saves it for the
   next visitor and shows it. Any failure falls back to the plain page. */
declare(strict_types=1);
require __DIR__ . '/upload/lib.php';

$page = (string) ($_GET['p'] ?? '');
if (!isset(SITE_PAGES[$page])) {
    http_response_code(404);
    readfile(__DIR__ . '/404.html');
    exit;
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');
if (str_starts_with((string) ($_SERVER['REQUEST_URI'] ?? ''), '/render.php')) header('X-Robots-Tag: noindex');

try {
    $html = locked(function () use ($page) {
        $spots = read_state('spots.json');
        $html = render_page($page, $spots);
        if ($spots) write_page_copy($page, $html);
        return $html;
    });
} catch (Throwable $e) {
    error_log('[garnet render] ' . $e->getMessage());
    $html = (string) file_get_contents(__DIR__ . "/$page.html");
}
echo $html;
