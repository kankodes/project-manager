/* Garnet Events & Production — site behaviour. No dependencies; the site works without it. */
(function () {
  "use strict";

  var doc = document.documentElement;
  var reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  var saveData = !!(navigator.connection && navigator.connection.saveData);
  doc.classList.add("js");

  /* Header: transparent over the hero, solid white once past it */
  var header = document.querySelector(".site-header");
  var hero = document.querySelector(".hero");
  if (header && hero) {
    var onScroll = function () {
      header.classList.toggle("is-solid", window.scrollY > hero.offsetHeight - header.offsetHeight - 8);
    };
    window.addEventListener("scroll", onScroll, { passive: true });
    window.addEventListener("resize", onScroll);
    onScroll();
  }

  /* Mobile menu */
  var toggle = document.querySelector(".menu-toggle");
  var menu = document.getElementById("mobile-menu");
  if (toggle && menu) {
    var setMenu = function (open) {
      toggle.setAttribute("aria-expanded", String(open));
      toggle.setAttribute("aria-label", open ? "Close menu" : "Open menu");
      menu.classList.toggle("is-open", open);
      menu.inert = !open;
      document.body.classList.toggle("menu-open", open);
      if (open) { var first = menu.querySelector("a"); if (first) first.focus(); }
    };
    menu.inert = true;
    toggle.addEventListener("click", function () {
      setMenu(toggle.getAttribute("aria-expanded") !== "true");
    });
    menu.addEventListener("click", function (e) { if (e.target.closest("a")) setMenu(false); });
    document.addEventListener("keydown", function (e) {
      if (e.key === "Escape" && menu.classList.contains("is-open")) { setMenu(false); toggle.focus(); }
    });
    window.matchMedia("(min-width: 1100px)").addEventListener("change", function (mq) { if (mq.matches) setMenu(false); });
  }

  /* Reveal on scroll (also used for gallery tiles added later from the feed) */
  var io = !reduceMotion && "IntersectionObserver" in window && new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      if (entry.isIntersecting) { entry.target.classList.add("is-in"); io.unobserve(entry.target); }
    });
  }, { rootMargin: "0px 0px -6% 0px", threshold: 0 });
  var reveal = function (els) {
    Array.prototype.forEach.call(els, function (el) { if (io) io.observe(el); else el.classList.add("is-in"); });
  };
  reveal(document.querySelectorAll("[data-reveal]"));

  /* Hero video: portrait cut for upright phones, 16:9 for anything wide; no autoplay for reduced motion or data saver */
  document.querySelectorAll("video[data-src-lg]").forEach(function (video) {
    var wide = window.matchMedia("(min-width: 900px), (min-aspect-ratio: 1/1)").matches;
    var btn = video.closest(".hero").querySelector(".media-toggle");
    if (wide && video.dataset.posterLg) video.poster = video.dataset.posterLg;
    if (reduceMotion || saveData) {
      if (btn) btn.hidden = true;
      return;
    }
    video.src = wide ? video.dataset.srcLg : video.dataset.srcSm;
    var playPromise = video.play();
    if (playPromise && playPromise.catch) playPromise.catch(function () { if (btn) btn.setAttribute("aria-pressed", "true"); });
    if (btn) {
      btn.addEventListener("click", function () {
        if (video.paused) { video.play(); btn.setAttribute("aria-pressed", "false"); btn.setAttribute("aria-label", "Pause background video"); }
        else { video.pause(); btn.setAttribute("aria-pressed", "true"); btn.setAttribute("aria-label", "Play background video"); }
      });
    }
  });

  /* Gallery: tiles built into the page plus whatever the team has added at /upload/
     (media/gallery.json). The grid section stays hidden until it has something in it. */
  var grid = document.querySelector(".gallery");
  var items = Array.prototype.slice.call(document.querySelectorAll(".gallery__item"));
  var escapeHtml = function (s) {
    return String(s).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; });
  };
  var tile = function (it, n) {
    var srcset = it.srcset.map(function (s) { return s[0] + " " + s[1] + "w"; }).join(", ");
    var small = it.srcset.length ? it.srcset[Math.min(1, it.srcset.length - 1)][0] : "";
    var label = (it.type === "video" ? "Play video" : "Open image") + (it.caption ? ": " + it.caption : "");
    var media = small
      ? '<img src="' + escapeHtml(small) + '" srcset="' + escapeHtml(srcset) + '" sizes="(min-width: 900px) 33vw, 50vw" width="' + it.w + '" height="' + it.h + '" alt="' + escapeHtml(it.alt) + '" loading="lazy" decoding="async"' + (it.full ? ' data-full="' + escapeHtml(it.full) + '"' : "") + ">"
      : '<span class="gallery__blank" style="aspect-ratio:' + it.w + "/" + it.h + '"></span>';
    var fig = document.createElement("figure");
    fig.className = "gallery__item";
    fig.dataset.cat = it.cat;
    if (it.video) fig.dataset.video = it.video;
    fig.setAttribute("data-reveal", "");
    fig.style.setProperty("--d", n % 3);
    fig.innerHTML = '<button class="gallery__btn" type="button" aria-label="' + escapeHtml(label) + '">' + media +
      (it.video ? '<span class="gallery__play" aria-hidden="true"><svg viewBox="0 0 16 16"><path d="M5 3l8 5-8 5z" fill="currentColor"/></svg></span>' : "") +
      "</button>" + (it.caption ? "<figcaption>" + escapeHtml(it.caption) + "</figcaption>" : "");
    return fig;
  };

  var setUpGallery = function () {
    var section = grid.closest("section");
    if (section) section.hidden = !items.length;
    if (!items.length) return;

    var chips = document.querySelectorAll(".chip[data-filter]");
    chips.forEach(function (chip) {
      chip.addEventListener("click", function () {
        var f = chip.dataset.filter;
        chips.forEach(function (c) { c.setAttribute("aria-pressed", String(c === chip)); });
        items.forEach(function (item) { item.hidden = !(f === "all" || item.dataset.cat === f); });
      });
    });

    /* Lightbox (native <dialog>: focus trap and Esc for free) */
    var lb = document.getElementById("lightbox");
    if (!lb || typeof lb.showModal !== "function") return;
    var lbImg = lb.querySelector("img");
    var lbVideo = lb.querySelector("video");
    var lbCap = lb.querySelector(".lightbox__caption");
    var lbCount = lb.querySelector(".lightbox__count");
    var current = 0;
    var visible = function () { return items.filter(function (i) { return !i.hidden; }); };
    var stopVideo = function () {
      if (!lbVideo) return;
      lbVideo.pause();
      lbVideo.removeAttribute("src");
      lbVideo.load();
      lbVideo.hidden = true;
    };
    var show = function (idx) {
      var list = visible();
      current = (idx + list.length) % list.length;
      var item = list[current];
      var img = item.querySelector("img");
      var cap = item.querySelector("figcaption");
      stopVideo();
      if (item.dataset.video && lbVideo) {
        lbImg.hidden = true;
        lbVideo.poster = img ? img.currentSrc || img.src : "";
        lbVideo.src = item.dataset.video;
        lbVideo.hidden = false;
        var p = lbVideo.play(); if (p && p.catch) p.catch(function () {});
      } else {
        lbImg.hidden = false;
        lbImg.src = img.dataset.full || img.currentSrc || img.src;
        lbImg.alt = img.alt;
      }
      lbCap.textContent = cap ? cap.textContent : "";
      lbCount.textContent = (current + 1) + " / " + list.length;
    };
    items.forEach(function (item) {
      item.querySelector(".gallery__btn").addEventListener("click", function () {
        show(visible().indexOf(item));
        lb.showModal();
      });
    });
    lb.addEventListener("close", stopVideo);
    lb.querySelector("[data-lb-prev]").addEventListener("click", function () { show(current - 1); });
    lb.querySelector("[data-lb-next]").addEventListener("click", function () { show(current + 1); });
    lb.querySelector("[data-lb-close]").addEventListener("click", function () { lb.close(); });
    lb.addEventListener("keydown", function (e) {
      if (e.target === lbVideo) return; // arrow keys seek inside the video player
      if (e.key === "ArrowRight") show(current + 1);
      if (e.key === "ArrowLeft") show(current - 1);
    });
    var touchX = null;
    lb.addEventListener("touchstart", function (e) { touchX = e.touches[0].clientX; }, { passive: true });
    lb.addEventListener("touchend", function (e) {
      if (touchX === null) return;
      var dx = e.changedTouches[0].clientX - touchX;
      if (Math.abs(dx) > 50) show(current + (dx < 0 ? 1 : -1));
      touchX = null;
    });
  };

  if (grid && grid.dataset.feed && window.fetch) {
    fetch(grid.dataset.feed + "?t=" + Date.now(), { cache: "no-store" })
      .then(function (r) { return r.ok ? r.json() : { items: [] }; })
      .catch(function () { return { items: [] }; })
      .then(function (feed) {
        var added = (feed.items || []).map(tile);
        added.forEach(function (fig) { grid.appendChild(fig); });
        items = items.concat(added);
        setUpGallery();
        reveal(added);
      });
  } else if (grid) {
    setUpGallery();
  }

  /* Enquiry form: there is no mail server behind a static site, so hand the
     enquiry to WhatsApp with every field filled in. */
  var form = document.getElementById("enquiry-form");
  if (form) {
    form.addEventListener("submit", function (e) {
      e.preventDefault();
      if (!form.reportValidity()) return;
      var data = new FormData(form);
      var lines = [
        "Hello Garnet Events, I'd like to enquire about an event.",
        "",
        "Name: " + data.get("name"),
        "Phone: " + data.get("phone"),
        "Event: " + data.get("event"),
        data.get("date") ? "Date: " + data.get("date") : "",
        data.get("city") ? "City: " + data.get("city") : "",
        data.get("guests") ? "Guests: " + data.get("guests") : "",
        data.get("message") ? "\n" + data.get("message") : ""
      ].filter(function (l, i) { return l !== "" || i === 1; });
      var url = "https://wa.me/" + form.dataset.whatsapp + "?text=" + encodeURIComponent(lines.join("\n"));
      window.open(url, "_blank", "noopener");
    });
  }

  /* Horizontal rails: buttons, progress bar, mouse drag */
  document.querySelectorAll("[data-rail]").forEach(function (rail) {
    var track = rail.querySelector(".rail__track");
    var prev = rail.querySelector("[data-rail-prev]");
    var next = rail.querySelector("[data-rail-next]");
    var bar = rail.querySelector(".rail__progress span");
    var step = function () {
      var item = track.querySelector(".rail__item");
      var gap = parseFloat(getComputedStyle(track).columnGap) || 0;
      return item ? item.getBoundingClientRect().width + gap : track.clientWidth * 0.8;
    };
    var update = function () {
      var max = track.scrollWidth - track.clientWidth;
      var ratio = max > 0 ? track.scrollLeft / max : 1;
      if (bar) bar.style.width = (Math.max(track.clientWidth / track.scrollWidth, 0) * 100 + ratio * (1 - track.clientWidth / track.scrollWidth) * 100) + "%";
      if (prev) prev.disabled = track.scrollLeft <= 2;
      if (next) next.disabled = track.scrollLeft >= max - 2;
    };
    if (prev) prev.addEventListener("click", function () { track.scrollBy({ left: -step(), behavior: reduceMotion ? "auto" : "smooth" }); });
    if (next) next.addEventListener("click", function () { track.scrollBy({ left: step(), behavior: reduceMotion ? "auto" : "smooth" }); });
    track.addEventListener("scroll", update, { passive: true });
    window.addEventListener("resize", update);
    update();

    var startX = 0, startLeft = 0, dragging = false, moved = false;
    track.addEventListener("pointerdown", function (e) {
      if (e.pointerType !== "mouse" || e.button !== 0) return;
      dragging = true; moved = false; startX = e.clientX; startLeft = track.scrollLeft;
    });
    window.addEventListener("pointermove", function (e) {
      if (!dragging) return;
      var dx = e.clientX - startX;
      if (!moved && Math.abs(dx) > 5) { moved = true; track.classList.add("is-dragging"); }
      if (moved) track.scrollLeft = startLeft - dx;
    });
    window.addEventListener("pointerup", function () {
      if (!dragging) return;
      dragging = false;
      if (moved) {
        var s = step();
        var target = Math.round(track.scrollLeft / s) * s;
        track.classList.remove("is-dragging");
        track.scrollTo({ left: target, behavior: reduceMotion ? "auto" : "smooth" });
      }
    });
    track.addEventListener("click", function (e) { if (moved) { e.preventDefault(); moved = false; } }, true);
  });

  /* Testimonials: one at a time */
  document.querySelectorAll("[data-quotes]").forEach(function (box) {
    var quotes = box.querySelectorAll(".quote");
    var count = box.querySelector("[data-q-count]");
    var i = 0;
    var pad = function (n) { return (n < 10 ? "0" : "") + n; };
    var go = function (n) {
      quotes[i].classList.remove("is-active");
      i = (n + quotes.length) % quotes.length;
      quotes[i].classList.add("is-active");
      if (count) count.textContent = pad(i + 1) + " / " + pad(quotes.length);
    };
    box.querySelector("[data-q-prev]").addEventListener("click", function () { go(i - 1); });
    box.querySelector("[data-q-next]").addEventListener("click", function () { go(i + 1); });
  });

  /* In-page clips: load and play only while on screen; poster only for reduced motion or data saver */
  var clips = document.querySelectorAll("video[data-inview-src]");
  if (clips.length && !reduceMotion && !saveData && "IntersectionObserver" in window) {
    var clipIo = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        var v = entry.target;
        if (entry.isIntersecting) {
          if (!v.src) v.src = v.dataset.inviewSrc;
          var pr = v.play(); if (pr && pr.catch) pr.catch(function () {});
        } else if (!v.paused) v.pause();
      });
    }, { threshold: .25 });
    clips.forEach(function (v) { clipIo.observe(v); });
  }

  /* Services tabs (all panels stay visible without JS) */
  document.querySelectorAll("[data-tabs]").forEach(function (box) {
    var tabs = Array.prototype.slice.call(box.querySelectorAll("[role=tab]"));
    var panels = tabs.map(function (t) { return document.getElementById(t.getAttribute("aria-controls")); });
    var select = function (idx, focus) {
      tabs.forEach(function (t, n) {
        var on = n === idx;
        t.setAttribute("aria-selected", String(on));
        t.tabIndex = on ? 0 : -1;
        panels[n].hidden = !on;
        if (on) { panels[n].classList.remove("is-entering"); void panels[n].offsetWidth; panels[n].classList.add("is-entering"); }
      });
      if (focus) tabs[idx].focus();
    };
    tabs.forEach(function (t, n) {
      t.addEventListener("click", function () { select(n); history.replaceState(null, "", "#" + panels[n].id); });
      t.addEventListener("keydown", function (e) {
        if (e.key === "ArrowRight") select((n + 1) % tabs.length, true);
        if (e.key === "ArrowLeft") select((n - 1 + tabs.length) % tabs.length, true);
      });
    });
    var fromHash = function () {
      var idx = panels.findIndex(function (p) { return "#" + p.id === location.hash; });
      select(idx < 0 ? 0 : idx);
      if (idx >= 0) box.scrollIntoView();
    };
    window.addEventListener("hashchange", fromHash);
    fromHash();
  });

  /* Gentle parallax on large images (wide screens only) */
  var plx = document.querySelectorAll("[data-parallax]");
  if (plx.length && !reduceMotion && window.matchMedia("(min-width: 900px)").matches) {
    var ticking = false;
    var vh = window.innerHeight;
    var run = function () {
      plx.forEach(function (el) {
        var box = el.parentElement.getBoundingClientRect();
        if (box.bottom < -100 || box.top > vh + 100) return;
        var p = (box.top + box.height / 2 - vh / 2) / (vh / 2 + box.height / 2);
        el.style.transform = "translate3d(0," + (p * -6).toFixed(2) + "%,0) scale(1.14)";
      });
      ticking = false;
    };
    window.addEventListener("scroll", function () { if (!ticking) { ticking = true; requestAnimationFrame(run); } }, { passive: true });
    window.addEventListener("resize", function () { vh = window.innerHeight; run(); });
    run();
  }

  /* Instagram (home): latest posts from Instagram and the highlights the team adds at /upload/,
     both served by /instagram.php. Highlights open in a story viewer. */
  var insta = document.querySelector("[data-insta]");
  var story = document.getElementById("story");
  var IG_ICONS = {
    reel: '<svg class="insta__type" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="5"/><path d="M3 8.5h18M9 3l2.6 5.5M14.5 3l2.6 5.5"/><path d="m10.2 11.6 4.4 2.6-4.4 2.6z" fill="currentColor" stroke="none"/></svg>',
    album: '<svg class="insta__type" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="7" y="7" width="14" height="14" rx="3"/><path d="M17 3H6a3 3 0 0 0-3 3v11"/></svg>'
  };
  if (insta && window.fetch) {
    fetch(insta.dataset.insta, { cache: "no-store" }).then(function (r) { return r.ok ? r.json() : null; }).then(function (data) {
      if (!data) return;
      if (data.profile) insta.querySelector("[data-insta-avatar]").src = data.profile;
      if (data.followers) insta.querySelector("[data-insta-followers]").textContent = Number(data.followers).toLocaleString("en-IN") + " followers";
      var posts = data.posts || [];
      if (posts.length) {
        var grid = insta.querySelector("[data-insta-grid]");
        grid.innerHTML = posts.slice(0, 9).map(function (p, n) {
          var kind = p.type === "reel" ? "Reel" : p.type === "album" ? "Post" : "Photo";
          var cap = (p.caption || "").split("\n")[0];
          return '<a class="insta__post" href="' + escapeHtml(p.link) + '" target="_blank" rel="noopener" data-reveal style="--d:' + (n % 4) + '"' +
            ' aria-label="' + escapeHtml(kind + " on Instagram" + (cap ? ": " + cap.slice(0, 90) : "")) + '">' +
            '<img src="' + escapeHtml(p.src) + '" srcset="' + escapeHtml(p.srcset) + '" sizes="' + (n ? "(min-width: 1100px) 25vw, (min-width: 700px) 33vw, 50vw" : "(min-width: 1100px) 50vw, (min-width: 700px) 66vw, 100vw") + '"' +
            ' width="' + (p.w | 0) + '" height="' + (p.h | 0) + '" alt="" loading="lazy" decoding="async">' +
            (IG_ICONS[p.type] || "") +
            '<span class="insta__over">' + (cap ? "<p>" + escapeHtml(cap) + "</p>" : "") + "<span>View on Instagram</span></span></a>";
        }).join("");
        grid.hidden = false;
        insta.querySelector("[data-insta-more]").hidden = false;
        reveal(grid.querySelectorAll("[data-reveal]"));
      }
      var hls = (data.highlights || []).filter(function (h) { return h.items && h.items.length; });
      if (hls.length && story && story.showModal) {
        var seen = [];
        try { seen = JSON.parse(localStorage.getItem("garnet-seen-highlights") || "[]"); } catch (e) { /* private mode */ }
        var box = insta.querySelector("[data-insta-stories]");
        var list = box.querySelector(".insta__rings");
        list.innerHTML = hls.map(function (h, i) {
          return '<li><button class="insta__ring' + (seen.indexOf(h.id) > -1 ? " is-seen" : "") + '" type="button" data-hl="' + i + '">' +
            '<span class="insta__ring-img"><img src="' + escapeHtml(h.cover || "") + '" alt="" loading="lazy"></span>' +
            '<span class="insta__ring-title">' + escapeHtml(h.title) + "</span></button></li>";
        }).join("");
        box.hidden = false;
        list.addEventListener("click", function (e) {
          var b = e.target.closest("[data-hl]");
          if (b) openStory(hls, +b.dataset.hl, b, seen);
        });
      }
    }).catch(function () { /* the section keeps its heading and follow link */ });
  }

  function openStory(hls, start, opener, seen) {
    var frame = story.querySelector(".story__frame");
    var media = story.querySelector(".story__media");
    var bars = story.querySelector(".story__bars");
    var pauseBtn = story.querySelector("[data-story-pause]");
    var soundBtn = story.querySelector("[data-story-sound]");
    var hi = start, ii = 0, raf = 0, startedAt = 0, elapsed = 0, paused = false, current = null;
    var PHOTO_MS = 5000;
    var sound = story.dataset.sound === "1";

    function markSeen(h) {
      if (seen.indexOf(h.id) < 0) seen.push(h.id);
      try { localStorage.setItem("garnet-seen-highlights", JSON.stringify(seen)); } catch (e) { /* ignore */ }
      var ring = document.querySelector('.insta__ring[data-hl="' + hls.indexOf(h) + '"]');
      if (ring) ring.classList.add("is-seen");
    }
    function fill(n, frac) { var b = bars.children[n]; if (b) b.firstChild.style.width = (frac * 100).toFixed(2) + "%"; }
    function stop() { cancelAnimationFrame(raf); if (current && current.pause) current.pause(); }
    function tick() {
      var frac;
      if (current.tagName === "VIDEO") frac = current.duration ? current.currentTime / current.duration : 0;
      else frac = Math.min(1, (elapsed + (paused ? 0 : performance.now() - startedAt)) / PHOTO_MS);
      fill(ii, frac);
      if (current.tagName === "IMG" && frac >= 1) return next();
      raf = requestAnimationFrame(tick);
    }
    function show() {
      stop();
      var h = hls[hi], it = h.items[ii];
      markSeen(h);
      story.querySelector(".story__title").textContent = h.title;
      story.querySelector(".story__cover").src = h.cover || "";
      if (bars.children.length !== h.items.length || bars.dataset.hl !== String(hi)) {
        bars.innerHTML = h.items.map(function () { return "<i><b></b></i>"; }).join("");
        bars.dataset.hl = String(hi);
      }
      for (var n = 0; n < h.items.length; n++) fill(n, n < ii ? 1 : 0);
      media.innerHTML = "";
      elapsed = 0;
      if (it.type === "video") {
        var v = document.createElement("video");
        v.playsInline = true; v.muted = !sound; v.preload = "auto";
        if (it.poster) v.poster = it.poster;
        v.src = it.src;
        v.addEventListener("ended", next);
        v.addEventListener("error", function () { setTimeout(next, 1200); });
        current = v;
        media.appendChild(v);
        if (!paused) { var pr = v.play(); if (pr && pr.catch) pr.catch(function () { v.muted = true; sound = false; syncSound(); v.play().catch(function () {}); }); }
        soundBtn.hidden = false;
      } else {
        var img = new Image();
        img.alt = h.title;
        img.src = it.src;
        current = img;
        media.appendChild(img);
        soundBtn.hidden = true;
      }
      syncSound();
      startedAt = performance.now();
      raf = requestAnimationFrame(tick);
      var nx = h.items[ii + 1] || (hls[hi + 1] && hls[hi + 1].items[0]);
      if (nx && nx.type === "image") { var pre = new Image(); pre.src = nx.src; }
    }
    function next() {
      if (ii + 1 < hls[hi].items.length) ii++;
      else if (hi + 1 < hls.length) { hi++; ii = 0; }
      else return story.close();
      show();
    }
    function prev() {
      if (ii > 0) ii--;
      else if (hi > 0) { hi--; ii = 0; }
      show();
    }
    function setPaused(on) {
      if (on === paused) return;
      paused = on;
      pauseBtn.setAttribute("aria-pressed", String(on));
      if (current.tagName === "VIDEO") { if (on) current.pause(); else current.play().catch(function () {}); }
      else if (on) elapsed += performance.now() - startedAt;
      else startedAt = performance.now();
    }
    function syncSound() {
      soundBtn.setAttribute("aria-pressed", String(sound));
      soundBtn.querySelector(".visually-hidden").textContent = sound ? "Turn sound off" : "Turn sound on";
      if (current && current.tagName === "VIDEO") current.muted = !sound;
    }

    // Holding a finger (or the mouse) on the story pauses it; a short tap moves on.
    var holdTimer = 0, held = false, downY = null;
    function onDown(e) { held = false; downY = e.clientY; holdTimer = setTimeout(function () { held = true; setPaused(true); }, 220); }
    function onUp(e) {
      clearTimeout(holdTimer);
      if (downY !== null && e.clientY - downY > 90) { downY = null; return story.close(); } // swipe down closes
      downY = null;
      if (held) { setPaused(false); }
    }
    function onTap(e) {
      if (held) { held = false; e.preventDefault(); return; }
      if (e.currentTarget.hasAttribute("data-story-next")) next(); else prev();
    }
    function onKey(e) {
      if (e.key === "ArrowRight") { e.preventDefault(); next(); }
      else if (e.key === "ArrowLeft") { e.preventDefault(); prev(); }
      else if (e.key === " " && e.target.tagName !== "BUTTON") { e.preventDefault(); setPaused(!paused); }
    }
    var taps = story.querySelectorAll(".story__tap");
    var handlers = [
      [frame, "pointerdown", onDown], [frame, "pointerup", onUp], [frame, "pointercancel", onUp],
      [taps[0], "click", onTap], [taps[1], "click", onTap], [story, "keydown", onKey],
      [pauseBtn, "click", function () { setPaused(!paused); }],
      [soundBtn, "click", function () { sound = !sound; story.dataset.sound = sound ? "1" : ""; syncSound(); }],
      [story.querySelector("[data-story-close]"), "click", function () { story.close(); }],
      [story, "click", function (e) { if (e.target === story) story.close(); }]
    ];
    handlers.forEach(function (h) { h[0].addEventListener(h[1], h[2]); });
    story.addEventListener("close", function cleanup() {
      stop();
      media.innerHTML = "";
      handlers.forEach(function (h) { h[0].removeEventListener(h[1], h[2]); });
      story.removeEventListener("close", cleanup);
      pauseBtn.setAttribute("aria-pressed", "false");
      document.body.style.overflow = "";
      if (opener) opener.focus();
    });
    document.body.style.overflow = "hidden";
    story.showModal();
    show();
  }

  /* Footer year */
  document.querySelectorAll("[data-year]").forEach(function (el) { el.textContent = new Date().getFullYear(); });
})();
