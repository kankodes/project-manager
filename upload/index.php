<?php
/* Gallery uploads: the page Garnet's team uses to add photos and videos to gallery.html. */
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
<title>Gallery uploads | Garnet Events</title>
<link rel="icon" href="/assets/img/favicon.ico">
<link rel="apple-touch-icon" href="/assets/img/apple-touch-icon.png">
<link rel="stylesheet" href="app.css?v=<?= $v('app.css') ?>">
<script type="module" src="app.js?v=<?= $v('app.js') ?>"></script>
</head>
<body data-state="<?= $state ?>" data-limit="<?= server_limit() ?>" data-cats='<?= htmlspecialchars(json_encode(CATEGORIES), ENT_QUOTES) ?>'>

<header class="bar">
  <a class="bar__brand" href="/" aria-label="Garnet Events home"><img src="/assets/img/logo-nav-dark.png" alt="" width="247" height="220"><span>Gallery uploads</span></a>
  <nav class="bar__links" data-when="app">
    <a href="/gallery.html" target="_blank" rel="noopener">View gallery</a>
    <button type="button" data-logout>Log out</button>
  </nav>
</header>

<main>
  <section class="card card--narrow" data-view="setup">
    <h1>Uploads aren't switched on yet</h1>
    <p>No password has been set for this page. Ask your web developer to set one, then come back.</p>
  </section>

  <section class="card card--narrow" data-view="login">
    <h1>Log in to add to the gallery</h1>
    <form class="login" id="login" novalidate>
      <label for="password">Password</label>
      <input id="password" name="password" type="password" autocomplete="current-password" required>
      <p class="error" id="login-error" role="alert" hidden></p>
      <button class="btn btn--primary" type="submit">Log in</button>
    </form>
  </section>

  <div data-view="app">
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
</main>

<div class="toast" id="toast" role="status" aria-live="polite"></div>
</body>
</html>
