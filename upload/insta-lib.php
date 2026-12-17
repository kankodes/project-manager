<?php
/* Instagram on the home page: the latest posts, fetched from Garnet's own account, and the
   highlights, which the team manages at /upload/ (Instagram has no way to read highlights).

   Posts: an access token from Meta ("Instagram API with Instagram Login", a Business or Creator
   account) is pasted once on the upload page and kept in media/.state/instagram.json. /instagram.php
   serves media/instagram.json and refreshes it at most hourly: the newest posts are read from
   graph.instagram.com and their pictures copied to media/ig/ as WebP (Instagram's own picture
   links expire within days). The token lasts 60 days; it is renewed weekly while visits keep coming.

   Highlights: media/.state/highlights.json (with order), published to media/highlights.json;
   covers and clips live in media/h/. */
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

const IG_API = 'https://graph.instagram.com';
const IG_POSTS = 12;
const IG_FEED_TTL = 3600;          // refresh the posts at most once an hour
const IG_RETRY_AFTER = 900;        // after a failed refresh, wait 15 minutes
const IG_RENEW_AFTER = 7 * 86400;  // renew the 60-day token once a week
const HL_MAX = 20;                 // highlights
const HL_MAX_ITEMS = 40;           // clips per highlight
const HL_TITLE = 24;

/* GARNET_IG_API points the code at a stand-in for graph.instagram.com when testing locally. */
function ig_api(): string { return getenv('GARNET_IG_API') ?: IG_API; }

function ig_dir(): string { return media_dir() . '/ig'; }
function hl_dir(): string { return media_dir() . '/h'; }

function ensure_social_dirs(): void
{
    ensure_dirs();
    foreach ([ig_dir(), hl_dir()] as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) throw new RuntimeException("Cannot create $dir");
        if (!is_file("$dir/index.html")) file_put_contents("$dir/index.html", '');
    }
}

/* ---------- talking to Instagram ---------- */

function http_get(string $url, int $timeout = 20, int $maxBytes = 2000000): array
{
    $ch = curl_init($url);
    $body = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_PROTOCOLS => getenv('GARNET_IG_API') ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'GarnetEventsSite/1.0',
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body, $maxBytes) {
            $body .= $chunk;
            return strlen($body) > $maxBytes ? 0 : strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    if ($ok === false && $body === '') throw new RuntimeException('Could not reach Instagram: ' . $err);
    return [$code, $body];
}

function ig_call(string $path, array $query): array
{
    [$code, $body] = http_get(ig_api() . $path . '?' . http_build_query($query));
    $data = json_decode($body, true);
    if (!is_array($data)) throw new RuntimeException("Instagram answered $code with something unreadable");
    if (isset($data['error'])) {
        $msg = (string) ($data['error']['message'] ?? 'unknown error');
        throw new UserError('Instagram said: ' . $msg, 502);
    }
    return $data;
}

function ig_account(): array { return read_state('instagram.json'); }

/* Refreshing downloads pictures and can take a while, so it has its own lock instead of the
   storage lock the uploads use. $wait = false skips when another refresh is already running. */
function with_ig_lock(callable $fn, bool $wait = true)
{
    ensure_social_dirs();
    $lock = fopen(state_dir() . '/ig-refresh.lock', 'c');
    if (!$lock) throw new RuntimeException('Cannot lock the Instagram refresh');
    if (!flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return null;
    }
    try {
        return $fn();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function save_ig_account(array $acc): void
{
    write_json(state_dir() . '/instagram.json', $acc);
}

/* Checks a pasted token, stores it and loads the posts straight away. */
function ig_connect(string $token): array
{
    $token = trim($token);
    if (!preg_match('/^[A-Za-z0-9_\-|.]{40,600}$/', $token)) {
        throw new UserError('That doesn\'t look like an Instagram access token. Copy the whole token from the Meta dashboard and paste it again.');
    }
    $me = ig_call('/me', ['fields' => 'user_id,username', 'access_token' => $token]);
    if (empty($me['username'])) throw new UserError('Instagram did not say which account this token belongs to.');
    return with_ig_lock(function () use ($token, $me) {
        save_ig_account(['token' => $token, 'username' => $me['username'], 'connected' => date('c'), 'renewed' => time(), 'last_try' => 0, 'error' => '']);
        ig_refresh(true);
        return ig_status();
    });
}

function ig_disconnect(): void
{
    with_ig_lock(function () {
        @unlink(state_dir() . '/instagram.json');
        @unlink(media_dir() . '/instagram.json');
        foreach (glob(ig_dir() . '/*.webp') ?: [] as $f) @unlink($f);
    });
}

/* What the upload page shows about the connection. */
function ig_status(): array
{
    $acc = ig_account();
    $feed = json_decode((string) @file_get_contents(media_dir() . '/instagram.json'), true) ?: [];
    return [
        'connected' => !empty($acc['token']),
        'username' => $acc['username'] ?? null,
        'updated' => $feed['updated'] ?? null,
        'posts' => count($feed['posts'] ?? []),
        'error' => $acc['error'] ?? '',
        'renew_by' => !empty($acc['renewed']) ? date('c', (int) $acc['renewed'] + 60 * 86400) : null,
    ];
}

/* Re-reads the posts if the feed is stale (or $force). Call inside with_ig_lock(). */
function ig_refresh(bool $force = false): void
{
    $acc = ig_account();
    if (empty($acc['token'])) return;
    $feedPath = media_dir() . '/instagram.json';
    $age = is_file($feedPath) ? time() - (int) filemtime($feedPath) : PHP_INT_MAX;
    // After a failed refresh, wait a while before asking Instagram again.
    $cooling = !empty($acc['error']) && time() - (int) ($acc['last_try'] ?? 0) < IG_RETRY_AFTER;
    if (!$force && ($age < IG_FEED_TTL || $cooling)) return;

    $acc['last_try'] = time();
    save_ig_account($acc);
    try {
        if (time() - (int) ($acc['renewed'] ?? 0) > IG_RENEW_AFTER) {
            $new = ig_call('/refresh_access_token', ['grant_type' => 'ig_refresh_token', 'access_token' => $acc['token']]);
            if (!empty($new['access_token'])) {
                $acc['token'] = $new['access_token'];
                $acc['renewed'] = time();
            }
        }
        $me = ig_call('/me', ['fields' => 'username,profile_picture_url,followers_count,media_count', 'access_token' => $acc['token']]);
        $list = ig_call('/me/media', ['fields' => 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp', 'limit' => IG_POSTS, 'access_token' => $acc['token']]);
        ensure_social_dirs();
        $posts = [];
        $keep = [];
        foreach ($list['data'] ?? [] as $m) {
            $id = preg_replace('/\D/', '', (string) ($m['id'] ?? ''));
            $pic = ($m['media_type'] ?? '') === 'VIDEO' ? ($m['thumbnail_url'] ?? '') : ($m['media_url'] ?? '');
            $link = (string) ($m['permalink'] ?? '');
            if ($id === '' || $pic === '' || !preg_match('#^https://(www\.)?instagram\.com/#', $link)) continue;
            $img = ig_copy_picture("p$id", $pic, [640, 1080]);
            if (!$img) continue;
            $keep[] = "p$id";
            $posts[] = [
                'id' => $id,
                'type' => ['VIDEO' => 'reel', 'CAROUSEL_ALBUM' => 'album'][$m['media_type'] ?? ''] ?? 'photo',
                'caption' => mb_substr(trim((string) ($m['caption'] ?? '')), 0, 220),
                'link' => $link,
                'date' => (string) ($m['timestamp'] ?? ''),
            ] + $img;
        }
        $profile = null;
        if (!empty($me['profile_picture_url'])) {
            $p = ig_copy_picture('avatar', (string) $me['profile_picture_url'], [160], true);
            if ($p) $profile = $p['src'];
        }
        // Pictures of posts that dropped out of the newest 12 are removed.
        foreach (glob(ig_dir() . '/p*.webp') ?: [] as $f) {
            if (!in_array(explode('-', basename($f))[0], $keep, true)) @unlink($f);
        }
        write_json($feedPath, [
            'updated' => date('c'),
            'username' => (string) ($me['username'] ?? $acc['username']),
            'profile' => $profile,
            'followers' => isset($me['followers_count']) ? (int) $me['followers_count'] : null,
            'count' => isset($me['media_count']) ? (int) $me['media_count'] : null,
            'posts' => $posts,
        ]);
        $acc['username'] = (string) ($me['username'] ?? $acc['username']);
        $acc['error'] = '';
    } catch (Throwable $e) {
        $acc['error'] = $e instanceof UserError ? $e->getMessage() : 'Could not refresh the posts: ' . $e->getMessage();
        error_log('[garnet instagram] ' . $e->getMessage());
        save_ig_account($acc);
        if ($force) throw $e;
        return;
    }
    save_ig_account($acc);
}

/* Copies one Instagram picture to media/ig/ as WebP at the given widths (once per post). */
function ig_copy_picture(string $name, string $url, array $widths, bool $replace = false): ?array
{
    $existing = glob(ig_dir() . "/$name-*.webp") ?: [];
    if ($existing && !$replace) {
        $have = array_map(fn ($f) => (int) substr(basename($f, '.webp'), strlen($name) + 1), $existing);
        sort($have);
        $info = @getimagesize(ig_dir() . "/$name-" . max($have) . '.webp');
        return ig_picture($name, $have, $info ? $info[0] : 1080, $info ? $info[1] : 1080);
    }
    $test = getenv('GARNET_IG_API');
    if (!preg_match('#^https://[a-z0-9.-]+\.(cdninstagram\.com|fbcdn\.net)/#i', $url) && !($test && str_starts_with($url, $test))) return null;
    try {
        [$code, $body] = http_get($url, 30, 15000000);
        if ($code !== 200 || $body === '') return null;
        $tmp = tempnam(sys_get_temp_dir(), 'ig');
        file_put_contents($tmp, $body);
        $img = load_image($tmp);
        @unlink($tmp);
        foreach ($existing as $f) @unlink($f);
        [$done, $w, $h] = encode_widths($img, $name, '', $widths, ig_dir());
        return ig_picture($name, $done, $w, $h);
    } catch (Throwable $e) {
        error_log('[garnet instagram] picture ' . $name . ': ' . $e->getMessage());
        return null;
    }
}

function ig_picture(string $name, array $widths, int $w, int $h): array
{
    $v = substr((string) @filemtime(ig_dir() . "/$name-" . max($widths) . '.webp'), -6);
    return [
        'src' => "/media/ig/$name-" . min($widths) . ".webp?v=$v",
        'srcset' => implode(', ', array_map(fn ($x) => "/media/ig/$name-$x.webp?v=$v {$x}w", $widths)),
        'w' => $w,
        'h' => $h,
    ];
}

/* ---------- highlights ---------- */

function all_highlights(): array { return read_state('highlights.json'); }

function change_highlights(callable $fn)
{
    return locked(function () use ($fn) {
        $list = all_highlights();
        $result = $fn($list);
        $list = array_values($list);
        write_json(state_dir() . '/highlights.json', $list);
        write_json(media_dir() . '/highlights.json', ['updated' => date('c'), 'highlights' => array_values(array_filter(array_map('public_highlight', $list)))]);
        return $result;
    });
}

function hl_url(string $file): string { return '/media/h/' . $file; }

function hl_item_public(array $it): array
{
    if ($it['type'] === 'image') {
        return ['type' => 'image', 'src' => hl_url("{$it['stem']}-" . max($it['widths']) . '.webp'), 'thumb' => hl_url("{$it['stem']}-" . min($it['widths']) . '.webp')];
    }
    $poster = $it['pwidths'] ? hl_url("{$it['stem']}-poster-" . max($it['pwidths']) . '.webp') : null;
    return ['type' => 'video', 'src' => hl_url("{$it['stem']}.mp4"), 'poster' => $poster,
            'thumb' => $it['pwidths'] ? hl_url("{$it['stem']}-poster-" . min($it['pwidths']) . '.webp') : null];
}

/* A highlight with no clips is not shown on the site. */
function public_highlight(array $hl): ?array
{
    if (!$hl['items']) return null;
    $items = array_map('hl_item_public', $hl['items']);
    $cover = $hl['cover'] ? hl_url("{$hl['cover']['stem']}-" . min($hl['cover']['widths']) . '.webp') : ($items[0]['thumb'] ?? $items[0]['poster'] ?? null);
    return ['id' => $hl['id'], 'title' => $hl['title'], 'cover' => $cover, 'items' => $items];
}

function admin_highlight(array $hl): array
{
    $items = array_map(fn ($it) => ['id' => $it['id']] + hl_item_public($it), $hl['items']);
    $cover = $hl['cover'] ? hl_url("{$hl['cover']['stem']}-" . min($hl['cover']['widths']) . '.webp') : ($items[0]['thumb'] ?? null);
    return ['id' => $hl['id'], 'title' => $hl['title'], 'cover' => $cover, 'own_cover' => (bool) $hl['cover'], 'items' => $items];
}

function clean_title(string $s): string
{
    $s = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '') ?? '');
    if ($s === '') throw new UserError('Give the highlight a short name, like "Haldi" or "Décor".');
    return mb_substr($s, 0, HL_TITLE);
}

function delete_hl_files(?string $stem): void
{
    if (!$stem || !preg_match('/^h[a-f0-9]{12}$/', $stem)) return;
    foreach (glob(hl_dir() . "/$stem-*") ?: [] as $f) @unlink($f);
    @unlink(hl_dir() . "/$stem.mp4");
}

/* Stores an uploaded clip (photo or converted MP4 + poster) for a highlight. */
function store_hl_item(string $kind): array
{
    ensure_social_dirs();
    $stem = 'h' . new_id();
    try {
        if ($kind === 'image') {
            $file = uploaded('file');
            if (filesize($file) > MAX_IMAGE_BYTES) throw new UserError('Photos can be up to 30 MB.', 413);
            [$widths] = encode_widths(load_image($file), $stem, '', [480, 1080], hl_dir());
            return ['id' => new_id(), 'type' => 'image', 'stem' => $stem, 'widths' => $widths];
        }
        if ($kind !== 'video') throw new UserError('Unknown upload type.');
        stored_mp4('file', hl_dir() . "/$stem.mp4", MAX_VIDEO_BYTES);
        $poster = uploaded('poster', false);
        $pwidths = $poster ? encode_widths(load_image($poster), $stem, '-poster', [480, 1080], hl_dir())[0] : [];
        return ['id' => new_id(), 'type' => 'video', 'stem' => $stem, 'pwidths' => $pwidths];
    } catch (Throwable $e) {
        delete_hl_files($stem);
        throw $e;
    }
}

function find_highlight(array &$list, string $id): int
{
    foreach ($list as $i => $hl) if ($hl['id'] === $id) return $i;
    throw new UserError('That highlight no longer exists. Refresh the page.', 404);
}
