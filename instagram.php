<?php
/* The home page's Instagram section reads this: the latest posts (media/instagram.json) and the
   highlights (media/highlights.json) in one answer. When the posts are over an hour old, the answer
   goes out first and the refresh from Instagram runs after it (see upload/insta-lib.php). */
declare(strict_types=1);
require __DIR__ . '/upload/insta-lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, max-age=0');
header('X-Robots-Tag: noindex');

$read = fn (string $f): array => json_decode((string) @file_get_contents(media_dir() . "/$f"), true) ?: [];
$feed = $read('instagram.json');
$hl = $read('highlights.json');
echo json_encode([
    'username' => $feed['username'] ?? null,
    'profile' => $feed['profile'] ?? null,
    'followers' => $feed['followers'] ?? null,
    'posts' => $feed['posts'] ?? [],
    'highlights' => $hl['highlights'] ?? [],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

$stale = !is_file(media_dir() . '/instagram.json') || time() - (int) filemtime(media_dir() . '/instagram.json') > IG_FEED_TTL;
if (!$stale || !is_file(state_dir() . '/instagram.json')) exit;

// Answer the visitor now, then refresh.
if (function_exists('litespeed_finish_request')) litespeed_finish_request();
elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
ignore_user_abort(true);
@set_time_limit(120);
try {
    with_ig_lock(fn () => ig_refresh(), false);   // one refresh at a time; others skip
} catch (Throwable $e) {
    error_log('[garnet instagram] ' . $e->getMessage());
}
