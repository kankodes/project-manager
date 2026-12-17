<?php
/* Website uploads: where Garnet's team adds photos and videos to gallery.html (Gallery tab) and
   swaps the photos and videos built into the other pages (Website tab, see spots in lib.php). */
declare(strict_types=1);
require __DIR__ . '/lib.php';

header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' blob: data:; media-src 'self' blob:; script-src 'self'; style-src 'self'; font-src 'self'; connect-src 'self' blob: data:; worker-src 'self' blob:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");

$state = !is_configured() ? 'setup' : (is_logged_in() ? 'app' : 'login');
$v = fn (string $f): string => substr((string) sha1_file(__DIR__ . "/$f"), 0, 10);
$cats = '';
foreach (CATEGORIES as $key => $label) {
    $cats .= '<label class="pick"><input type="radio" name="cat" value="' . $key . '"><span>' . $label . '</span></label>';
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#5a0e1b">
<title>Website uploads | Garnet Events</title>
<link rel="icon" href="/assets/img/favicon.ico">
<link rel="apple-touch-icon" href="/assets/img/apple-touch-icon.png">
<link rel="stylesheet" href="app.css?v=<?= $v('app.css') ?>">
<script type="module" src="app.js?v=<?= $v('app.js') ?>"></script>
</head>
<body data-state="<?= $state ?>" data-limit="<?= server_limit() ?>" data-cats='<?= htmlspecialchars(json_encode(CATEGORIES), ENT_QUOTES) ?>'>

<header class="bar">
  <a class="bar__brand" href="/" aria-label="Garnet Events home"><img src="/assets/img/logo-nav-dark.png" alt="" width="247" height="220"><span>Website uploads</span></a>
  <nav class="bar__links" data-when="app">
    <a href="/" target="_blank" rel="noopener">View site</a>
    <button type="button" data-logout>Log out</button>
  </nav>
</header>

<main>
  <section class="card card--narrow" data-view="setup">
    <h1>Uploads aren't switched on yet</h1>
    <p>No password has been set for this page. Ask your web developer to set one, then come back.</p>
  </section>

  <section class="card card--narrow" data-view="login">
    <h1>Log in to update the website</h1>
    <form class="login" id="login" novalidate>
      <label for="password">Password</label>
      <input id="password" name="password" type="password" autocomplete="current-password" required>
      <p class="error" id="login-error" role="alert" hidden></p>
      <button class="btn btn--primary" type="submit">Log in</button>
    </form>
  </section>

  <div data-view="app">
    <div class="switch" role="tablist" aria-label="What to update">
      <button type="button" role="tab" id="tab-gallery" aria-controls="view-gallery" aria-selected="true">Gallery</button>
      <button type="button" role="tab" id="tab-site" aria-controls="view-site" aria-selected="false" tabindex="-1">Site photos &amp; videos</button>
      <button type="button" role="tab" id="tab-ig" aria-controls="view-ig" aria-selected="false" tabindex="-1">Instagram</button>
    </div>

    <div class="view" id="view-gallery" role="tabpanel" aria-labelledby="tab-gallery">
    <section class="card" aria-labelledby="add-title">
      <h1 id="add-title">Add to the gallery</h1>
      <p class="lead">Photos and videos go live on <a href="/gallery.html" target="_blank" rel="noopener">garnetevents.in/gallery</a> as soon as they finish uploading.</p>

      <fieldset class="step">
        <legend><span class="step__n">1</span>Which kind of event?</legend>
        <div class="picks" id="cats"><?= $cats ?></div>
      </fieldset>

      <div class="step">
        <label class="legend" for="caption"><span class="step__n">2</span>Caption <span class="optional">optional</span></label>
        <input id="caption" type="text" maxlength="<?= MAX_CAPTION ?>" placeholder="e.g. Mehendi evening, ITC Royal Bengal" autocomplete="off">
        <p class="hint">Shown under every file you choose next. You can change each one later.</p>
      </div>

      <div class="step">
        <p class="legend"><span class="step__n">3</span>Photos and videos</p>
        <label class="drop" id="drop">
          <input id="files" type="file" accept="image/*,video/*" multiple>
          <span class="drop__title">Choose photos or videos</span>
          <span class="drop__hint">or drag them here. Videos are compressed on this device before they upload, so keep this page open until they finish.</span>
        </label>
        <p class="error" id="pick-error" role="alert" hidden></p>
      </div>

      <ul class="queue" id="queue" aria-live="polite"></ul>
    </section>

    <section class="card" aria-labelledby="list-title">
      <div class="card__head">
        <h2 id="list-title">On the gallery <span id="count"></span></h2>
        <p class="hint">Newest first. Use the arrows to change the order.</p>
      </div>
      <p class="empty" id="empty" hidden>Nothing here yet. Your first upload will appear here and on the website.</p>
      <ul class="items" id="items"></ul>
    </section>
    </div>

    <div class="view" id="view-site" role="tabpanel" aria-labelledby="tab-site" hidden>
      <section class="card" aria-labelledby="site-title">
        <h1 id="site-title">Photos &amp; videos on the site</h1>
        <p class="lead">Replace any photo or video on the website. The new one fills the same frame and goes live as soon as it finishes uploading. <strong>Undo</strong> puts the original back.</p>
        <p class="hint">Videos play silently on a loop, so their sound is removed and only the first 15 seconds are kept. They're compressed on this device first, so keep this page open until each one says "Live".</p>
        <div class="spots" id="spots" aria-live="polite"><p class="empty">Loading…</p></div>
      </section>
    </div>

    <div class="view" id="view-ig" role="tabpanel" aria-labelledby="tab-ig" hidden>
      <section class="card" aria-labelledby="ig-title">
        <h1 id="ig-title">Instagram posts</h1>
        <p class="lead">The home page shows the latest posts and reels from Instagram. New posts appear on their own within an hour.</p>
        <div id="ig-status" aria-live="polite"><p class="empty">Loading…</p></div>
      </section>

      <section class="card" aria-labelledby="hl-title">
        <h2 id="hl-title">Highlights</h2>
        <p class="lead">Instagram doesn't share highlights with websites, so add them here. Each one shows as a circle on the home page and plays like a story.</p>
        <form class="hl-new" id="hl-new" novalidate>
          <label for="hl-name">New highlight</label>
          <div class="hl-new__row">
            <input id="hl-name" type="text" maxlength="24" placeholder="e.g. Haldi, Décor, Sangeet" autocomplete="off">
            <button class="btn btn--primary" type="submit">Create</button>
          </div>
        </form>
        <p class="hint">Videos keep their sound and their first 30 seconds, cropped to an upright story shape. Keep this page open until each one finishes.</p>
        <ul class="hls" id="hls" aria-live="polite"></ul>
      </section>
    </div>
  </div>
</main>

<div class="toast" id="toast" role="status" aria-live="polite"></div>
</body>
</html>
