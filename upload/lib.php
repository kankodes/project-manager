<?php
/* Garnet Events uploads: shared helpers for index.php, api.php and /render.php.
   Storage lives in /media (never touched by scripts/deploy-hostinger.sh):
     media/gallery.json     the public feed gallery.html reads (visible items only)
     media/g/               gallery photos, videos and posters
     media/s/               photos and videos swapped into the site's own slots ("spots")
     media/p/               copies of the pages with those swaps drawn in; .htaccess serves these
     media/.state/          every item incl. hidden ones, the swaps, login throttle (denied to the web) */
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
const SPOT_IMAGE_WIDTHS = [640, 1080, 1600, 2400];
const MAX_HERO_BYTES = 60 * 1024 * 1024;
/* Pages that can carry swaps: source file (without .html) => name of the rendered copy in media/p/.
   The home page's copy is home.html so media/p/index.html can stay an empty listing guard. */
const SITE_PAGES = ['index' => 'home', 'about' => 'about', 'services' => 'services', 'gallery' => 'gallery', 'contact' => 'contact'];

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
function site_root(): string { return dirname(__DIR__); }
function spot_dir(): string { return media_dir() . '/s'; }
function pages_dir(): string { return media_dir() . '/p'; }
function spot_url(string $file): string { return '/media/s/' . $file; }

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
    $dirs = [media_dir(), files_dir(), state_dir(), spot_dir(), pages_dir()];
    foreach ($dirs as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException("Cannot create $dir");
        }
    }
    // Empty index pages stop directory listings without needing Options in .htaccess.
    foreach ($dirs as $dir) {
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
    $pages = pages_dir() . '/.htaccess';
    if (!is_file($pages)) {
        file_put_contents($pages, <<<'HT'
# Written by upload/lib.php. The site's pages with the client's photo and video swaps drawn in;
# the root .htaccess serves these in place of the plain pages. media/.htaccess blocks .html, so allow it here.
<FilesMatch "\.html$">
  Require all granted
</FilesMatch>

HT);
    }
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
function encode_widths(GdImage $img, string $id, string $suffix, array $targets, ?string $dir = null): array
{
    $dir ??= files_dir();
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
        $final = "$dir/$id$suffix-$w.webp";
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


/* ---------- spots: the site's own photo and video slots ---------- */

/* The slots tools/build.py marked in the pages, keyed by id (written to upload/spots.json on every build). */
function spot_manifest(): array
{
    static $all = null;
    if ($all === null) {
        $list = json_decode((string) @file_get_contents(__DIR__ . '/spots.json'), true);
        $all = [];
        foreach (is_array($list) ? $list : [] as $m) $all[$m['id']] = $m;
    }
    return $all;
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function valid_stem(string $stem): bool
{
    return (bool) preg_match('/^[a-z0-9-]+-[a-f0-9]{8}$/', $stem);
}

function delete_spot_files(string $stem): void
{
    if (!valid_stem($stem)) return;
    foreach (glob(spot_dir() . "/$stem-*") ?: [] as $f) @unlink($f);
    @unlink(spot_dir() . "/$stem.mp4");
}

/* Changes the swaps under the lock, then redraws every page copy (or removes them when nothing is swapped). */
function change_spots(callable $fn)
{
    return locked(function () use ($fn) {
        $spots = read_state('spots.json');
        $result = $fn($spots);
        $path = state_dir() . '/spots.json';
        if ($spots) {
            write_json($path, $spots);
            foreach (SITE_PAGES as $page => $name) write_page_copy($page, render_page($page, $spots));
        } else {
            // Copies first, then the state file: .htaccess only sends pages to render.php while it exists.
            foreach (SITE_PAGES as $name) @unlink(pages_dir() . "/$name.html");
            @unlink($path);
        }
        return $result;
    });
}

function write_page_copy(string $page, string $html): void
{
    $final = pages_dir() . '/' . SITE_PAGES[$page] . '.html';
    $tmp = $final . '.' . bin2hex(random_bytes(4)) . '.tmp';
    file_put_contents($tmp, $html);
    rename($tmp, $final);
}

/* A page with every swap drawn in. The plain page in the site root is never changed. */
function render_page(string $page, array $spots): string
{
    $html = (string) file_get_contents(site_root() . "/$page.html");
    $swap = [];
    $drop = [];
    $out = preg_replace_callback('/<!--spot:([a-z0-9-]+) (\{.*?\})-->(.*?)<!--\/spot-->/s', function ($m) use ($spots, &$swap, &$drop) {
        $s = $spots[$m[1]] ?? null;
        $p = json_decode($m[2], true);
        if (!$s || !is_array($p)) return $m[0];
        return "<!--spot:{$m[1]} {$m[2]}-->" . spot_markup($s, $p, $m[3], $swap, $drop) . '<!--/spot-->';
    }, $html);
    if ($out === null) return $html;
    // A swapped page-top video also changes the poster the <head> preloads; a photo needs no preload.
    foreach ($drop as $href) {
        $out = preg_replace('/<link rel="preload" as="image" href="' . preg_quote($href, '/') . '"[^>]*>\n?/', '', $out) ?? $out;
    }
    return $swap ? strtr($out, $swap) : $out;
}

function spot_alt(array $s, array $p): string
{
    if (!empty($p['decorative'])) return '';
    return $s['caption'] !== '' ? $s['caption'] : (string) ($p['alt'] ?? 'An event by Garnet Events');
}

function spot_img(array $s, string $sizes, string $alt, bool $parallax, bool $eager = false): string
{
    $set = implode(', ', array_map(fn ($w) => spot_url("{$s['stem']}-$w.webp") . " {$w}w", $s['widths']));
    $fallback = $s['widths'][min(1, count($s['widths']) - 1)];
    return '<img src="' . h(spot_url("{$s['stem']}-$fallback.webp")) . '" srcset="' . h($set) . '" sizes="' . h($sizes) . '"'
        . ' width="' . (int) $s['w'] . '" height="' . (int) $s['h'] . '" alt="' . h($alt) . '"'
        . ($eager ? ' fetchpriority="high"' : ' loading="lazy"') . ' decoding="async"' . ($parallax ? ' data-parallax' : '') . '>';
}

function spot_clip(array $s, string $alt, bool $parallax): string
{
    $poster = $s['pwidths'] ? ' poster="' . h(spot_url("{$s['stem']}-poster-" . max($s['pwidths']) . '.webp')) . '"' : '';
    $label = $alt === '' ? ' aria-hidden="true"' : ' aria-label="' . h($alt) . '"';
    return '<video muted loop playsinline preload="none"' . $poster . ' data-inview-src="' . h(spot_url("{$s['stem']}.mp4")) . '"'
        . $label . ($parallax ? ' data-parallax' : '') . '></video>';
}

function spot_markup(array $s, array $p, string $original, array &$swap, array &$drop): string
{
    $kind = (string) ($p['kind'] ?? 'media');
    $alt = spot_alt($s, $p);
    $parallax = !empty($p['parallax']);
    $sizes = (string) ($p['sizes'] ?? '100vw');

    if ($kind === 'hero') {
        $frame = "\n  <div class=\"hero__frame\" aria-hidden=\"true\"></div>";
        if ($s['type'] === 'image') {
            foreach (['sm', 'lg'] as $k) if (!empty($p[$k])) $drop[] = (string) $p[$k];
            return '<div class="hero__media">' . spot_img($s, '100vw', '', false, true) . '</div>' . $frame;
        }
        $psm = $s['psm'] ? spot_url("{$s['stem']}-psm-{$s['psm']}.webp") : '';
        $plg = $s['plg'] ? spot_url("{$s['stem']}-plg-{$s['plg']}.webp") : $psm;
        if (!empty($p['sm']) && $psm) $swap[(string) $p['sm']] = $psm;
        if (!empty($p['lg']) && $plg) $swap[(string) $p['lg']] = $plg;
        $toggle = preg_match('/<button class="media-toggle".*?<\/button>/s', $original, $b) ? "\n  " . $b[0] : '';
        return "<div class=\"hero__media\">\n    <video muted loop playsinline preload=\"none\" aria-hidden=\"true\"\n"
            . '      poster="' . h($psm) . '"' . "\n"
            . '      data-poster-lg="' . h($plg) . '"' . "\n"
            . '      data-src-sm="' . h(spot_url("{$s['stem']}-sm.mp4")) . '"' . "\n"
            . '      data-src-lg="' . h(spot_url("{$s['stem']}-lg.mp4")) . "\"></video>\n  </div>" . $frame . $toggle;
    }

    if ($kind === 'panel') {
        $wide = $s['w'] > 1.3 * $s['h'] ? ' panel__img--wide' : '';
        $media = $s['type'] === 'image' ? spot_img($s, '(min-width: 900px) 42vw, 100vw', $alt, false) : spot_clip($s, $alt, false);
        return '<div class="panel__img' . $wide . '">' . $media . '</div>';
    }

    $media = $s['type'] === 'image' ? spot_img($s, $sizes, $alt, $parallax) : spot_clip($s, $alt, $parallax);
    if ($kind === 'work' && $s['caption'] !== '') $media .= '<figcaption>' . h($s['caption']) . '</figcaption>';
    return $media;
}

/* What the upload page shows for one slot. */
function admin_spot(array $m, ?array $s): array
{
    $out = ['id' => $m['id'], 'kind' => $m['kind'], 'group' => $m['group'], 'label' => $m['label'], 'shape' => $m['shape'],
            'link' => '/' . $m['link'], 'vmax' => (int) $m['vmax'], 'pages' => $m['pages'],
            'type' => $m['type'], 'thumb' => $m['thumb'], 'changed' => false, 'caption' => ''];
    if (!$s) return $out;
    $out['changed'] = true;
    $out['caption'] = $s['caption'];
    $out['updated'] = $s['updated'];
    if ($s['type'] === 'image') {
        $out['type'] = 'image';
        $out['thumb'] = spot_url("{$s['stem']}-" . min($s['widths']) . '.webp');
    } elseif ($s['type'] === 'hero') {
        $out['type'] = 'video';
        $out['thumb'] = $s['psm'] ? spot_url("{$s['stem']}-psm-{$s['psm']}.webp") : null;
    } else {
        $out['type'] = 'video';
        $out['thumb'] = $s['pwidths'] ? spot_url("{$s['stem']}-poster-" . min($s['pwidths']) . '.webp') : null;
    }
    return $out;
}

function spot_list(): array
{
    $spots = read_state('spots.json');
    return array_values(array_map(fn ($m) => admin_spot($m, $spots[$m['id']] ?? null), spot_manifest()));
}

function stored_mp4(string $field, string $dest, int $max): void
{
    $file = uploaded($field);
    if (filesize($file) > $max) throw new UserError('That video is still too big after compressing (' . round($max / 1048576) . ' MB at most).', 413);
    if (!is_mp4($file)) throw new UserError('That video is not an MP4 file.');
    if (!move_uploaded_file($file, $dest)) throw new RuntimeException('Cannot store video');
}

/* Stores the files for a swap and returns its state record (without caption/updated). */
function store_spot(array $m, string $kind, string $stem): array
{
    ensure_dirs();
    if ($kind === 'image') {
        $file = uploaded('file');
        if (filesize($file) > MAX_IMAGE_BYTES) throw new UserError('Photos can be up to 30 MB.', 413);
        [$widths, $w, $h] = encode_widths(load_image($file), $stem, '', SPOT_IMAGE_WIDTHS, spot_dir());
        return ['type' => 'image', 'stem' => $stem, 'widths' => $widths, 'w' => $w, 'h' => $h];
    }
    if ($kind !== 'video') throw new UserError('Unknown upload type.');
    if ($m['kind'] === 'hero') {
        stored_mp4('lg', spot_dir() . "/$stem-lg.mp4", MAX_HERO_BYTES);
        stored_mp4('sm', spot_dir() . "/$stem-sm.mp4", MAX_HERO_BYTES);
        $plg = uploaded('poster_lg', false);
        $psm = uploaded('poster_sm', false);
        $lg = $plg ? encode_widths(load_image($plg), $stem, '-plg', [1920], spot_dir()) : [[0], 16, 9];
        $sm = $psm ? encode_widths(load_image($psm), $stem, '-psm', [720], spot_dir()) : [[0]];
        return ['type' => 'hero', 'stem' => $stem, 'plg' => max($lg[0]), 'psm' => max($sm[0]), 'w' => $lg[1], 'h' => $lg[2]];
    }
    stored_mp4('file', spot_dir() . "/$stem.mp4", MAX_VIDEO_BYTES);
    $poster = uploaded('poster', false);
    if ($poster) {
        [$pwidths, $w, $h] = encode_widths(load_image($poster), $stem, '-poster', POSTER_WIDTHS, spot_dir());
    } else {
        $pwidths = [];
        $w = max(1, min(8000, (int) ($_POST['w'] ?? 16)));
        $h = max(1, min(8000, (int) ($_POST['h'] ?? 9)));
    }
    return ['type' => 'video', 'stem' => $stem, 'pwidths' => $pwidths, 'w' => $w, 'h' => $h];
}
