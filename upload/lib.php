<?php
/* Garnet Events gallery uploads: shared helpers for index.php and api.php.
   Storage lives in /media (never touched by scripts/deploy-hostinger.sh):
     media/gallery.json     the public feed gallery.html reads (visible items only)
     media/g/               resized WebP photos, MP4 videos and their posters
     media/.state/          every item incl. hidden ones, login throttle (denied to the web) */
declare(strict_types=1);

const CATEGORIES = ['weddings' => 'Weddings', 'corporate' => 'Corporate', 'social' => 'Social', 'destination' => 'Destination'];
const IMAGE_WIDTHS = [640, 1080, 1600];
const POSTER_WIDTHS = [640, 1080];
const WEBP_QUALITY = 80;
const MAX_IMAGE_BYTES = 30 * 1024 * 1024;
const MAX_VIDEO_BYTES = 120 * 1024 * 1024;
const MAX_PIXELS = 50000000;
const MAX_CAPTION = 140;
const COOKIE = 'garnet_upload';
const SESSION_DAYS = 30;
const LOGIN_MAX_FAILS = 8;
const LOGIN_WINDOW = 900;

final class UserError extends Exception
{
    public function __construct(string $message, public int $status = 400)
    {
        parent::__construct($message);
    }
}

function media_dir(): string { return dirname(__DIR__) . '/media'; }
function files_dir(): string { return media_dir() . '/g'; }
function state_dir(): string { return media_dir() . '/.state'; }
function media_url(string $file): string { return '/media/g/' . $file; }

function config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $path = getenv('GARNET_UPLOAD_CONFIG') ?: __DIR__ . '/config.php';
        $cfg = is_file($path) ? (array) require $path : [];
    }
    return $cfg;
}

function is_configured(): bool
{
    $c = config();
    return !empty($c['password_hash']) && !empty($c['secret']);
}

/* ---------- login: a signed, expiring cookie (no PHP sessions to be wiped by the host) ---------- */

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function sign(string $data): string
{
    return hash_hmac('sha256', $data, (string) config()['secret']);
}

function cookie_options(int $expires): array
{
    return ['expires' => $expires, 'path' => '/upload/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Strict'];
}

function is_logged_in(): bool
{
    if (!is_configured()) return false;
    $v = (string) ($_COOKIE[COOKIE] ?? '');
    if (!preg_match('/^(\d{10})\.([a-f0-9]{64})$/', $v, $m)) return false;
    return (int) $m[1] > time() && hash_equals(sign($m[1]), $m[2]);
}

function log_in(): void
{
    $exp = time() + SESSION_DAYS * 86400;
    setcookie(COOKIE, $exp . '.' . sign((string) $exp), cookie_options($exp));
}

function log_out(): void
{
    setcookie(COOKIE, '', cookie_options(time() - 3600));
}

/* Requests must come from this site's own pages: blocks cross-site form posts. */
function require_same_origin(): void
{
    $source = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
    $host = parse_url($source, PHP_URL_HOST);
    $port = parse_url($source, PHP_URL_PORT);
    $ok = is_string($host) && strcasecmp($host . ($port ? ":$port" : ''), (string) ($_SERVER['HTTP_HOST'] ?? '')) === 0;
    if (!$ok || ($_SERVER['HTTP_X_GARNET'] ?? '') !== '1') {
        throw new UserError('This request did not come from the upload page.', 403);
    }
}

function client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

/* Seconds until this IP may try again, 0 when it may try now. */
function login_wait(): int
{
    $rec = read_state('logins.json')[client_ip()] ?? null;
    if (!$rec || $rec['fails'] < LOGIN_MAX_FAILS) return 0;
    return max(0, $rec['first'] + LOGIN_WINDOW - time());
}

function note_login(bool $ok): void
{
    locked(function () use ($ok) {
        $all = read_state('logins.json');
        $now = time();
        foreach ($all as $ip => $rec) {
            if ($rec['first'] + LOGIN_WINDOW < $now) unset($all[$ip]);
        }
        $ip = client_ip();
        if ($ok) {
            unset($all[$ip]);
        } else {
            $all[$ip] = ['fails' => ($all[$ip]['fails'] ?? 0) + 1, 'first' => $all[$ip]['first'] ?? $now];
        }
        write_json(state_dir() . '/logins.json', $all);
    });
}

/* ---------- storage ---------- */

function ensure_dirs(): void
{
    foreach ([media_dir(), files_dir(), state_dir()] as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create $dir");
        }
    }
    // Empty index pages stop directory listings without needing Options in .htaccess.
    foreach ([media_dir(), files_dir(), state_dir()] as $dir) {
        if (!is_file("$dir/index.html")) file_put_contents("$dir/index.html", '');
    }
    $media = media_dir() . '/.htaccess';
    if (!is_file($media)) {
        file_put_contents($media, <<<'HT'
# Written by upload/lib.php. Uploaded media only: nothing here may run as a script.
<FilesMatch "(?i)\.(php\d?|phtml|phar|pl|py|cgi|sh|shtml|htm|html?)$">
  Require all denied
</FilesMatch>
<Files "index.html">
  Require all granted
</Files>
<IfModule mod_headers.c>
  <Files "gallery.json">
    Header set Cache-Control "no-store"
  </Files>
  <FilesMatch "\.(webp|mp4)$">
    Header set Cache-Control "public, max-age=31536000, immutable"
  </FilesMatch>
</IfModule>

HT);
    }
    $state = state_dir() . '/.htaccess';
    if (!is_file($state)) file_put_contents($state, "Require all denied\n");
}

/* Runs $fn while holding the storage lock, so two uploads never overwrite each other's edits. */
function locked(callable $fn)
{
    ensure_dirs();
    $lock = fopen(state_dir() . '/lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock storage');
    try {
        return $fn();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function read_state(string $name): array
{
    $path = state_dir() . '/' . $name;
    if (!is_file($path)) return [];
    $data = json_decode((string) file_get_contents($path), true);
    return is_array($data) ? $data : [];
}

function write_json(string $path, $data): void
{
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    rename($tmp, $path);
}

function all_items(): array
{
    return read_state('items.json');
}

/* Changes the item list under the lock, then republishes the public feed. */
function change_items(callable $fn)
{
    return locked(function () use ($fn) {
        $items = all_items();
        $result = $fn($items);
        write_json(state_dir() . '/items.json', array_values($items));
        publish($items);
        return $result;
    });
}

function publish(array $items): void
{
    $feed = [];
    foreach ($items as $it) {
        if (!empty($it['hidden'])) continue;
        $feed[] = public_item($it);
    }
    write_json(media_dir() . '/gallery.json', ['updated' => date('c'), 'items' => $feed]);
}

function srcset(string $id, string $suffix, array $widths): array
{
    return array_map(fn ($w) => [media_url("$id$suffix-$w.webp"), $w], $widths);
}

/* What gallery.html needs to draw one tile. */
function public_item(array $it): array
{
    $out = ['id' => $it['id'], 'type' => $it['type'], 'cat' => $it['cat'], 'caption' => $it['caption'],
            'alt' => alt_text($it), 'w' => $it['w'], 'h' => $it['h']];
    if ($it['type'] === 'image') {
        $out['srcset'] = srcset($it['id'], '', $it['widths']);
        $out['full'] = media_url($it['id'] . '-' . max($it['widths']) . '.webp');
    } else {
        $out['video'] = media_url($it['id'] . '.mp4');
        $out['srcset'] = $it['widths'] ? srcset($it['id'], '-poster', $it['widths']) : [];
    }
    return $out;
}

function alt_text(array $it): string
{
    if ($it['caption'] !== '') return $it['caption'];
    $what = $it['type'] === 'video' ? 'Video from a' : 'A';
    return $what . ' ' . strtolower(CATEGORIES[$it['cat']] ?? 'Garnet') . ' event by Garnet Events';
}

/* What the upload page needs: the public data plus the private flags. */
function admin_item(array $it): array
{
    $thumb = $it['widths'] ? media_url($it['id'] . ($it['type'] === 'video' ? '-poster' : '') . '-' . min($it['widths']) . '.webp') : null;
    return public_item($it) + ['hidden' => !empty($it['hidden']), 'added' => $it['added'], 'thumb' => $thumb];
}

function new_id(): string
{
    return bin2hex(random_bytes(6));
}

function valid_id(string $id): bool
{
    return (bool) preg_match('/^[a-f0-9]{12}$/', $id);
}

function delete_files(string $id): void
{
    if (!valid_id($id)) return;
    foreach (glob(files_dir() . "/$id*") ?: [] as $f) @unlink($f);
}

function clean_caption(string $s): string
{
    $s = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '');
    $s = preg_replace('/\s+/u', ' ', $s) ?? '';
    return mb_substr($s, 0, MAX_CAPTION);
}

function clean_cat(string $c): string
{
    if (!isset(CATEGORIES[$c])) throw new UserError('Pick a category for this upload.');
    return $c;
}

/* ---------- uploads ---------- */

function bytes_from_ini(string $v): int
{
    $v = trim($v);
    $n = (int) $v;
    switch (strtolower(substr($v, -1))) {
        case 'g': $n *= 1024;
        case 'm': $n *= 1024;
        case 'k': $n *= 1024;
    }
    return $n;
}

/* The biggest file this server accepts in one request. */
function server_limit(): int
{
    $a = bytes_from_ini((string) ini_get('upload_max_filesize'));
    $b = bytes_from_ini((string) ini_get('post_max_size'));
    return min($a ?: PHP_INT_MAX, $b ?: PHP_INT_MAX);
}

function uploaded(string $field, bool $required = true): ?string
{
    $f = $_FILES[$field] ?? null;
    if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) {
        if ($required) throw new UserError('No file arrived. Please try again.');
        return null;
    }
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
        throw new UserError('That file is bigger than the server allows (' . round(server_limit() / 1048576) . ' MB).', 413);
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        throw new UserError('The upload was interrupted. Please try again.');
    }
    return $f['tmp_name'];
}

function load_image(string $path): GdImage
{
    $info = @getimagesize($path);
    if (!$info) throw new UserError('That file is not a photo we can read. Use JPG, PNG or WebP.');
    [$w, $h, $type] = $info;
    if ($w * $h > MAX_PIXELS) throw new UserError('That photo is too large (over 50 megapixels).');
    @ini_set('memory_limit', '512M');
    $img = match ($type) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
        IMAGETYPE_PNG => @imagecreatefrompng($path),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
        default => false,
    };
    if (!$img) throw new UserError('That photo format is not supported. Use JPG, PNG or WebP.');
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $img = apply_orientation($img, (int) (@exif_read_data($path)['Orientation'] ?? 1));
    }
    if ($type !== IMAGETYPE_JPEG) {
        // Flatten any transparency onto white; gallery tiles are photos.
        $flat = imagecreatetruecolor(imagesx($img), imagesy($img));
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $img, 0, 0, 0, 0, imagesx($img), imagesy($img));
        $img = $flat;
    }
    return $img;
}

function apply_orientation(GdImage $img, int $o): GdImage
{
    if (in_array($o, [5, 6, 7], true)) $img = imagerotate($img, -90, 0);
    if (in_array($o, [3, 4], true)) $img = imagerotate($img, 180, 0);
    if ($o === 8) $img = imagerotate($img, 90, 0);
    if (in_array($o, [2, 4, 5, 7], true)) imageflip($img, IMG_FLIP_HORIZONTAL);
    return $img;
}

/* Writes the image at each width (never upscaled) as WebP; returns [widths, w, h] of the largest. */
function encode_widths(GdImage $img, string $id, string $suffix, array $targets): array
{
    $sw = imagesx($img);
    $sh = imagesy($img);
    $widths = array_values(array_filter($targets, fn ($t) => $t < $sw));
    $widths[] = min($sw, max($targets));
    $widths = array_values(array_unique($widths));
    sort($widths);
    foreach ($widths as $w) {
        $h = max(1, (int) round($sh * $w / $sw));
        $dst = imagecreatetruecolor($w, $h);
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $w, $h, $sw, $sh);
        $final = files_dir() . "/$id$suffix-$w.webp";
        $tmp = "$final.tmp";
        if (!imagewebp($dst, $tmp, WEBP_QUALITY)) throw new RuntimeException('WebP encode failed');
        rename($tmp, $final);
    }
    $top = max($widths);
    return [$widths, $top, max(1, (int) round($sh * $top / $sw))];
}

function is_mp4(string $path): bool
{
    $fh = fopen($path, 'rb');
    $head = $fh ? (string) fread($fh, 12) : '';
    if ($fh) fclose($fh);
    return substr($head, 4, 4) === 'ftyp';
}
