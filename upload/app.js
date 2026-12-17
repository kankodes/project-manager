/* Website uploads page: the Gallery tab adds to gallery.html, the Website tab swaps the photos
   and videos built into the pages ("spots", see upload/lib.php).
   Photos are resized in the browser (which also turns iPhone HEIC into JPEG on Safari and drops
   location data) and the server makes the WebP sizes. Videos are converted here to H.264 MP4
   with mediabunny (WebCodecs): iPhone HEVC footage does not play on many Android phones or
   Windows PCs, and Hostinger cannot run ffmpeg. */

const MAX_SECONDS = 90;      // longer videos are trimmed to their first 90 seconds
const LONG_EDGE = 1280;      // video size: 1280 px on the long side
const VIDEO_BITRATE = 2500000;
const PHOTO_MAX_W = 1600;    // the gallery never shows photos wider than 1600 px
const PHOTO_MAX_H = 2400;
const SPOT_SECONDS = 15;     // site videos loop silently: keep the first 15 seconds, no sound
const SPOT_PHOTO_MAX = 2400; // full-width banners need up to 2400 px

const body = document.body;
const LIMIT = Number(body.dataset.limit) || 0;
const CATS = JSON.parse(body.dataset.cats);
const $ = (sel) => document.querySelector(sel);
const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);
const mb = (bytes) => (bytes / 1048576).toFixed(bytes < 10485760 ? 1 : 0) + " MB";

let items = [];

/* ---------- server ---------- */

function api(action, fields = {}, onProgress) {
  return new Promise((resolve, reject) => {
    const fd = new FormData();
    for (const [k, v] of Object.entries(fields)) {
      if (v == null) continue;
      if (Array.isArray(v)) fd.append(k, v[0], v[1]); else fd.append(k, v);
    }
    const xhr = new XMLHttpRequest();
    xhr.open("POST", "api.php?action=" + action);
    xhr.setRequestHeader("X-Garnet", "1");
    xhr.responseType = "json";
    if (onProgress) xhr.upload.onprogress = (e) => { if (e.lengthComputable) onProgress(e.loaded / e.total); };
    xhr.onload = () => {
      const res = xhr.response || {};
      if (xhr.status >= 200 && xhr.status < 300) return resolve(res);
      if (xhr.status === 401 && action !== "login") showLogin("Your login has expired. Please log in again.");
      reject(new Error(res.error || "The server did not answer (" + xhr.status + "). Please try again."));
    };
    xhr.onerror = () => reject(new Error("No connection. Check the internet and try again."));
    xhr.send(fd);
  });
}

let toastTimer;
function toast(msg, bad = false) {
  const t = $("#toast");
  t.textContent = msg;
  t.classList.toggle("is-bad", bad);
  t.classList.add("is-on");
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => t.classList.remove("is-on"), bad ? 5000 : 2200);
}

/* ---------- login ---------- */

function showLogin(message) {
  body.dataset.state = "login";
  const err = $("#login-error");
  err.textContent = message || "";
  err.hidden = !message;
  $("#password").focus();
}

$("#login").addEventListener("submit", async (e) => {
  e.preventDefault();
  const btn = e.target.querySelector("button");
  const err = $("#login-error");
  err.hidden = true;
  btn.disabled = true;
  try {
    await api("login", { password: $("#password").value });
    $("#password").value = "";
    body.dataset.state = "app";
    loadItems();
    if (location.hash === "#site") showTab(1);
  } catch (ex) {
    err.textContent = ex.message;
    err.hidden = false;
  } finally {
    btn.disabled = false;
  }
});

document.querySelector("[data-logout]").addEventListener("click", async () => {
  if ((busy() || spotBusy()) && !confirm("Uploads are still running. Log out and stop them?")) return;
  try { await api("logout"); } catch (_) { /* the cookie is gone either way once the page reloads */ }
  location.reload();
});

/* ---------- items on the gallery ---------- */

async function loadItems() {
  try {
    items = (await api("list")).items;
    renderItems();
  } catch (ex) {
    toast(ex.message, true);
  }
}

function catOptions(selected) {
  return Object.entries(CATS).map(([k, l]) => `<option value="${k}"${k === selected ? " selected" : ""}>${esc(l)}</option>`).join("");
}

function renderItems() {
  const list = $("#items");
  const live = items.filter((i) => !i.hidden).length;
  $("#count").textContent = items.length ? `(${live} showing${items.length > live ? `, ${items.length - live} hidden` : ""})` : "";
  $("#empty").hidden = items.length > 0;
  list.innerHTML = items.map((it, n) => {
    const kind = it.type === "video" ? "video" : "photo";
    const thumb = it.thumb ? `<img src="${esc(it.thumb)}" alt="" loading="lazy">` : "";
    return `<li class="item${it.hidden ? " is-hidden" : ""}" data-id="${it.id}">
      <div class="item__thumb">${thumb}${it.type === "video" ? '<span class="tag">Video</span>' : ""}</div>
      <div class="item__fields">
        <select data-field="cat" aria-label="Category for this ${kind}">${catOptions(it.cat)}</select>
        <input type="text" data-field="caption" maxlength="140" value="${esc(it.caption)}" placeholder="Add a caption" aria-label="Caption for this ${kind}">
        ${it.hidden ? '<p class="item__state"><strong>Hidden</strong> from the website</p>' : ""}
      </div>
      <div class="item__actions">
        <button type="button" class="icon" data-act="up" aria-label="Move up"${n === 0 ? " disabled" : ""}>↑</button>
        <button type="button" class="icon" data-act="down" aria-label="Move down"${n === items.length - 1 ? " disabled" : ""}>↓</button>
        <button type="button" data-act="hide">${it.hidden ? "Show" : "Hide"}</button>
        <button type="button" class="del" data-act="delete">Delete</button>
      </div>
    </li>`;
  }).join("");
}

function replaceItem(updated) {
  items = items.map((i) => (i.id === updated.id ? updated : i));
  renderItems();
}

$("#items").addEventListener("change", async (e) => {
  const field = e.target.dataset.field;
  if (!field) return;
  const id = e.target.closest(".item").dataset.id;
  try {
    replaceItem((await api("update", { id, [field]: e.target.value })).item);
    toast("Saved");
  } catch (ex) {
    toast(ex.message, true);
  }
});

$("#items").addEventListener("keydown", (e) => {
  if (e.key === "Enter" && e.target.dataset.field === "caption") e.target.blur();
});

$("#items").addEventListener("click", async (e) => {
  const btn = e.target.closest("button[data-act]");
  if (!btn) return;
  const row = btn.closest(".item");
  const id = row.dataset.id;
  const it = items.find((i) => i.id === id);
  const act = btn.dataset.act;
  try {
    if (act === "up" || act === "down") {
      items = (await api("move", { id, dir: act })).items;
      renderItems();
      const moved = $(`.item[data-id="${id}"] [data-act="${act}"]`);
      (moved && !moved.disabled ? moved : $(`.item[data-id="${id}"] select`)).focus();
    } else if (act === "hide") {
      replaceItem((await api("update", { id, hidden: it.hidden ? "0" : "1" })).item);
      toast(it.hidden ? "Showing on the website" : "Hidden from the website");
    } else if (act === "delete") {
      const what = it.type === "video" ? "video" : "photo";
      if (!confirm(`Delete this ${what} from the website? This can't be undone.`)) return;
      await api("delete", { id });
      items = items.filter((i) => i.id !== id);
      renderItems();
      toast("Deleted");
    }
  } catch (ex) {
    toast(ex.message, true);
  }
});

/* ---------- preparing files ---------- */

function canvasBlob(canvas, type, quality) {
  return new Promise((resolve, reject) => canvas.toBlob((b) => (b ? resolve(b) : reject(new Error("Could not prepare this photo."))), type, quality));
}

async function decodeImage(file) {
  try { return await createImageBitmap(file, { imageOrientation: "from-image" }); } catch (_) { /* older Safari: no options */ }
  return createImageBitmap(file);
}

async function preparePhoto(file, maxW = PHOTO_MAX_W, maxH = PHOTO_MAX_H) {
  let bmp;
  try {
    bmp = await decodeImage(file);
  } catch (_) {
    if (/^image\/(jpeg|png|webp)$/.test(file.type)) return file; // the server can still read it
    throw new Error("This browser can't open this photo (often an iPhone HEIC file). Try Safari, or save it as JPEG first.");
  }
  const scale = Math.min(1, maxW / bmp.width, maxH / bmp.height);
  const canvas = document.createElement("canvas");
  canvas.width = Math.round(bmp.width * scale);
  canvas.height = Math.round(bmp.height * scale);
  canvas.getContext("2d").drawImage(bmp, 0, 0, canvas.width, canvas.height);
  bmp.close && bmp.close();
  return canvasBlob(canvas, "image/jpeg", 0.9);
}

function grabPoster(blob, maxW = 1080) {
  return new Promise((resolve) => {
    const url = URL.createObjectURL(blob);
    const v = document.createElement("video");
    let done = false;
    const finish = (result) => {
      if (done) return;
      done = true;
      URL.revokeObjectURL(url);
      v.removeAttribute("src");
      v.load();
      resolve(result);
    };
    v.muted = true;
    v.playsInline = true;
    v.preload = "auto";
    v.addEventListener("loadedmetadata", () => { v.currentTime = Math.min(1, (v.duration || 0) / 3); });
    v.addEventListener("seeked", () => {
      const scale = Math.min(1, maxW / v.videoWidth);
      const c = document.createElement("canvas");
      c.width = Math.round(v.videoWidth * scale);
      c.height = Math.round(v.videoHeight * scale);
      c.getContext("2d").drawImage(v, 0, 0, c.width, c.height);
      c.toBlob((b) => finish(b ? { blob: b, w: c.width, h: c.height } : null), "image/jpeg", 0.88);
    }, { once: true });
    v.addEventListener("error", () => finish(null));
    setTimeout(() => finish(null), 20000);
    v.src = url;
  });
}

const even = (n) => Math.max(2, 2 * Math.round(n / 2));

/* Gallery videos: 1280 px on the long side, up to 90 seconds, with sound. */
function prepareVideo(file, onProgress) {
  return convertVideo(file, { long: LONG_EDGE, seconds: MAX_SECONDS, audio: true, bitrate: VIDEO_BITRATE }, onProgress);
}

/* opts: long (px on the long side, keeps the shape) or box [w, h] (cropped from the centre to that
   shape, never enlarged); seconds (trim); audio (keep sound); bitrate (else sized to the picture). */
let mediabunny;
async function convertVideo(file, opts, onProgress) {
  mediabunny ||= await import("./vendor/mediabunny.min.js");
  const m = mediabunny;
  const input = new m.Input({ formats: m.ALL_FORMATS, source: new m.BlobSource(file) });
  let track = null;
  try { track = await input.getPrimaryVideoTrack(); } catch (_) { /* not a container we know */ }
  if (!track) throw new Error("This file isn't a video we can read.");

  const dw = track.displayWidth;
  const dh = track.displayHeight;
  let width, height, fit = "contain";
  if (opts.box) {
    const [bw, bh] = opts.box;
    const cropW = Math.min(dw, (dh * bw) / bh); // the widest strip of the source with the box's shape
    width = even(Math.min(bw, cropW));
    height = even((width * bh) / bw);
    fit = "cover";
  } else {
    const scale = Math.min(1, opts.long / Math.max(dw, dh));
    width = even(dw * scale);
    height = even(dh * scale);
  }
  // About 2.5 Mbps for a 1920x1080 cut, like the site's own page-top videos; never under 0.8 Mbps.
  const bitrate = opts.bitrate || Math.min(3000000, Math.max(800000, Math.round(width * height * 30 * 0.04)));
  const duration = await input.computeDuration();
  const trimmed = duration > opts.seconds + 0.5;

  const canConvert = (await track.canDecode()) && (await m.canEncodeVideo("avc", { width, height, bitrate }));
  if (!canConvert) {
    const mime = await input.getMimeType();
    if (track.codec === "avc" && mime.startsWith("video/mp4") && !trimmed) return { blob: file, w: dw, h: dh, note: "uploaded without compressing" };
    throw new Error("This browser can't convert this video. Open this page in Chrome, or Safari on an up-to-date iPhone or Mac, and try again.");
  }

  let fps = 0;
  try { fps = (await track.computePacketStats(120)).averagePacketRate; } catch (_) { /* keep the source frame rate */ }
  const audio = await input.getPrimaryAudioTrack();
  const keepAudio = opts.audio && !!audio && (await audio.canDecode()) && (await m.canEncodeAudio("aac", { numberOfChannels: 2, sampleRate: 48000, bitrate: 128000 }));

  const output = new m.Output({ format: new m.Mp4OutputFormat({ fastStart: "in-memory" }), target: new m.BufferTarget() });
  const conversion = await m.Conversion.init({
    input,
    output,
    tracks: "primary",
    showWarnings: false,
    tags: {}, // drop the source's metadata, which on phones includes where it was filmed
    video: { width, height, fit, codec: "avc", bitrate, forceTranscode: true, ...(fps > 31 ? { frameRate: 30 } : {}) },
    audio: keepAudio ? { codec: "aac", bitrate: 128000, numberOfChannels: 2, sampleRate: 48000 } : { discard: true },
    ...(trimmed ? { trim: { start: 0, end: opts.seconds } } : {}),
  });
  if (!conversion.isValid) throw new Error("This video couldn't be converted in this browser. Try Chrome or Safari.");
  conversion.onProgress = (p) => onProgress(p);
  await conversion.execute();
  const notes = [];
  if (trimmed) notes.push(`shortened to the first ${opts.seconds} seconds`);
  if (audio && !keepAudio && opts.audio) notes.push("sound removed");
  return { blob: new Blob([output.target.buffer], { type: "video/mp4" }), w: width, h: height, note: notes.join(", ") };
}

/* ---------- the upload queue ---------- */

const queue = [];
let running = false;
const busy = () => running || queue.length > 0;

window.addEventListener("beforeunload", (e) => {
  if (busy() || spotBusy()) { e.preventDefault(); e.returnValue = ""; }
});

function addJob(file, cat, caption) {
  const isVideo = file.type.startsWith("video/") || /\.(mov|mp4|m4v|webm|mkv|avi|3gp)$/i.test(file.name);
  const isPhoto = file.type.startsWith("image/") || /\.(jpe?g|png|webp|heic|heif)$/i.test(file.name);
  const li = document.createElement("li");
  li.className = "job";
  li.innerHTML = `<div class="job__thumb"></div>
    <div><p class="job__name">${esc(file.name)}</p><p class="job__status">Waiting…</p><div class="job__bar"><span></span></div></div>
    <button class="job__x" type="button" aria-label="Remove from list" hidden>×</button>`;
  $("#queue").append(li);
  li.querySelector(".job__x").addEventListener("click", () => li.remove());
  const job = { file, cat, caption, kind: isVideo ? "video" : "image", li };
  if (!isVideo && !isPhoto) return fail(job, "Not a photo or video.");
  if (job.kind === "image" && file.type.startsWith("image/") && !/heic|heif/i.test(file.type)) setThumb(job, file);
  queue.push(job);
  run();
}

function setThumb(job, blob) {
  const url = URL.createObjectURL(blob);
  job.li.querySelector(".job__thumb").innerHTML = `<img src="${url}" alt="">`;
}

function status(job, text, progress) {
  job.li.querySelector(".job__status").textContent = text;
  if (progress != null) job.li.querySelector(".job__bar span").style.width = Math.round(progress * 100) + "%";
}

function fail(job, message) {
  job.li.classList.add("is-error");
  status(job, message);
  job.li.querySelector(".job__x").hidden = false;
}

async function run() {
  if (running) return;
  running = true;
  while (queue.length) {
    const job = queue.shift();
    try {
      let fields;
      let note = "";
      if (job.kind === "image") {
        status(job, "Preparing photo…", 0);
        const blob = await preparePhoto(job.file);
        setThumb(job, blob);
        fields = { kind: "image", file: [blob, "photo.jpg"] };
      } else {
        status(job, "Opening video…", 0);
        const v = await prepareVideo(job.file, (p) => status(job, `Compressing video ${Math.round(p * 100)}% · keep this page open`, p * 0.8));
        const poster = await grabPoster(v.blob);
        if (poster) setThumb(job, poster.blob);
        note = v.note;
        fields = { kind: "video", file: [v.blob, "video.mp4"], poster: poster ? [poster.blob, "poster.jpg"] : null, w: v.w, h: v.h };
      }
      const size = fields.file[0].size + (fields.poster ? fields.poster[0].size : 0);
      if (LIMIT && size > LIMIT) throw new Error(`Too big to upload (${mb(size)}; the server takes up to ${mb(LIMIT)}).`);
      const start = job.kind === "video" ? 0.8 : 0;
      const res = await api("upload", { ...fields, cat: job.cat, caption: job.caption }, (p) => status(job, `Uploading ${Math.round(p * 100)}%`, start + p * (1 - start)));
      items.unshift(res.item);
      renderItems();
      job.li.classList.add("is-done");
      status(job, "On the website" + (note ? ` (${note})` : ""), 1);
      job.li.querySelector(".job__x").hidden = false;
    } catch (ex) {
      fail(job, ex.message || "Something went wrong. Please try again.");
    }
  }
  running = false;
}

let waiting = []; // files chosen before a category: they start as soon as one is picked
function takeFiles(fileList) {
  const err = $("#pick-error");
  const cat = (document.querySelector('input[name="cat"]:checked') || {}).value;
  if (!fileList.length) return;
  if (!cat) {
    waiting = Array.from(fileList);
    err.textContent = `Now choose which kind of event ${waiting.length === 1 ? "this is" : "these are"} from (step 1) and the upload will start.`;
    err.hidden = false;
    $("#cats input").focus();
    return;
  }
  err.hidden = true;
  const caption = $("#caption").value.trim();
  Array.from(fileList).forEach((f) => addJob(f, cat, caption));
}

$("#files").addEventListener("change", (e) => {
  takeFiles(e.target.files);
  e.target.value = "";
});

const drop = $("#drop");
["dragenter", "dragover"].forEach((t) => drop.addEventListener(t, (e) => { e.preventDefault(); drop.classList.add("is-over"); }));
["dragleave", "drop"].forEach((t) => drop.addEventListener(t, () => drop.classList.remove("is-over")));
drop.addEventListener("drop", (e) => { e.preventDefault(); takeFiles(e.dataTransfer.files); });
$("#cats").addEventListener("change", () => {
  $("#pick-error").hidden = true;
  if (waiting.length) { const files = waiting; waiting = []; takeFiles(files); }
});

/* ---------- tabs: Gallery | Photos & videos on the site ---------- */

const tabs = [$("#tab-gallery"), $("#tab-site")];
function showTab(i, focus) {
  tabs.forEach((t, n) => {
    const on = n === i;
    t.setAttribute("aria-selected", String(on));
    t.tabIndex = on ? 0 : -1;
    document.getElementById(t.getAttribute("aria-controls")).hidden = !on;
  });
  if (focus) tabs[i].focus();
  history.replaceState(null, "", i === 1 ? "#site" : location.pathname);
  if (i === 1 && !spots) loadSpots();
}
tabs.forEach((t, i) => {
  t.addEventListener("click", () => showTab(i));
  t.addEventListener("keydown", (e) => {
    if (e.key === "ArrowRight" || e.key === "ArrowLeft") showTab(1 - i, true);
  });
});

/* ---------- the site's own photos and videos ---------- */

let spots = null;
const spotJobs = [];
let spotRunning = null;
const spotBusy = () => !!spotRunning || spotJobs.length > 0;
const PAGE_NAMES = { "index.html": "Home", "about.html": "About", "services.html": "Services", "gallery.html": "Gallery", "contact.html": "Contact" };

async function loadSpots() {
  try {
    spots = (await api("spots")).spots;
    renderSpots();
  } catch (ex) {
    $("#spots").innerHTML = `<p class="error">${esc(ex.message)}</p>`;
  }
}

function spotRow(sp) {
  const thumb = sp.thumb ? `<img src="${esc(sp.thumb)}" alt="" loading="lazy">` : '<span class="spot__empty">Empty</span>';
  const where = sp.pages.map((p) => PAGE_NAMES[p] || p).join(", ");
  const queued = spotJobs.some((j) => j.id === sp.id) || (spotRunning && spotRunning.id === sp.id);
  const state = sp.changed
    ? `<strong class="ok">Replaced</strong> ${sp.updated ? "on " + new Date(sp.updated).toLocaleDateString(undefined, { day: "numeric", month: "short" }) : ""}`
    : sp.thumb ? "Original" : "Nothing here yet";
  const caption = sp.kind === "work" && sp.changed
    ? `<input type="text" data-caption maxlength="140" value="${esc(sp.caption)}" placeholder="Caption, e.g. Sangeet stage" aria-label="Caption for ${esc(sp.label)}">`
    : "";
  return `<li class="spot${queued ? " is-busy" : ""}" data-id="${esc(sp.id)}">
    <div class="spot__thumb">${thumb}${sp.type === "video" ? '<span class="tag">Video</span>' : ""}</div>
    <div class="spot__info">
      <p class="spot__label">${esc(sp.label)}</p>
      <p class="spot__meta">${esc(where)} · ${esc(sp.shape)}</p>
      <p class="spot__state">${state}</p>
      ${caption}
      <div class="spot__progress" hidden><p class="spot__status"></p><div class="job__bar"><span></span></div></div>
    </div>
    <div class="spot__actions">
      <label class="btn btn--primary btn--sm"><input type="file" accept="image/*,video/*" data-replace${queued ? " disabled" : ""}>${sp.thumb ? "Replace" : "Add"}</label>
      ${sp.changed ? `<button type="button" class="btn btn--sm" data-undo${queued ? " disabled" : ""}>Undo</button>` : ""}
      <a class="btn btn--sm btn--quiet" href="${esc(sp.link)}" target="_blank" rel="noopener">See it</a>
    </div>
  </li>`;
}

function renderSpots() {
  const groups = [];
  spots.forEach((sp) => {
    let g = groups.find((x) => x.name === sp.group);
    if (!g) groups.push((g = { name: sp.group, list: [] }));
    g.list.push(sp);
  });
  $("#spots").innerHTML = groups.map((g) => `<h2 class="spots__group">${esc(g.name)}</h2><ul class="spot-list">${g.list.map(spotRow).join("")}</ul>`).join("");
  spotJobs.concat(spotRunning ? [spotRunning] : []).forEach(showSpotStatus);
}

function updateSpot(sp) {
  spots = spots.map((s) => (s.id === sp.id ? sp : s));
  const row = $(`.spot[data-id="${sp.id}"]`);
  if (row) row.outerHTML = spotRow(sp);
}

function spotStatus(job, text, progress, bad) {
  job.text = text;
  job.progress = progress;
  job.bad = !!bad;
  showSpotStatus(job);
}

function showSpotStatus(job) {
  const row = $(`.spot[data-id="${job.id}"]`);
  if (!row || job.text == null) return;
  const box = row.querySelector(".spot__progress");
  box.hidden = false;
  box.classList.toggle("is-error", job.bad);
  box.querySelector(".spot__status").textContent = job.text;
  box.querySelector(".job__bar").hidden = job.progress == null;
  if (job.progress != null) box.querySelector(".job__bar span").style.width = Math.round(job.progress * 100) + "%";
}

$("#spots").addEventListener("change", async (e) => {
  const row = e.target.closest(".spot");
  if (!row) return;
  const sp = spots.find((s) => s.id === row.dataset.id);
  if (e.target.matches("[data-replace]")) {
    const file = e.target.files[0];
    e.target.value = "";
    if (!file) return;
    const isVideo = file.type.startsWith("video/") || /\.(mov|mp4|m4v|webm|mkv|avi|3gp)$/i.test(file.name);
    const isPhoto = file.type.startsWith("image/") || /\.(jpe?g|png|webp|heic|heif)$/i.test(file.name);
    if (!isVideo && !isPhoto) return toast("That's not a photo or video.", true);
    spotJobs.push({ id: sp.id, file, isVideo });
    row.classList.add("is-busy");
    row.querySelectorAll("[data-replace], [data-undo]").forEach((b) => (b.disabled = true));
    spotStatus(spotJobs[spotJobs.length - 1], spotRunning ? "Waiting for the upload before it…" : "Starting…", 0);
    runSpots();
  } else if (e.target.matches("[data-caption]")) {
    try {
      updateSpot((await api("spot_caption", { spot: sp.id, caption: e.target.value })).spot);
      toast("Caption saved");
    } catch (ex) {
      toast(ex.message, true);
    }
  }
});

$("#spots").addEventListener("keydown", (e) => {
  if (e.key === "Enter" && e.target.matches("[data-caption]")) e.target.blur();
});

$("#spots").addEventListener("click", async (e) => {
  const btn = e.target.closest("[data-undo]");
  if (!btn) return;
  const sp = spots.find((s) => s.id === btn.closest(".spot").dataset.id);
  if (!confirm(`Put the original back in "${sp.label}"? Your replacement will be deleted.`)) return;
  btn.disabled = true;
  try {
    updateSpot((await api("spot_reset", { spot: sp.id })).spot);
    toast("Original is back on the website");
  } catch (ex) {
    btn.disabled = false;
    toast(ex.message, true);
  }
});

async function prepareSpot(sp, job) {
  if (!job.isVideo) {
    spotStatus(job, "Preparing photo…", 0);
    return { kind: "image", file: [await preparePhoto(job.file, SPOT_PHOTO_MAX, SPOT_PHOTO_MAX), "photo.jpg"] };
  }
  const base = { seconds: SPOT_SECONDS, audio: false };
  const say = (from, span, what) => (p) => spotStatus(job, `Compressing ${what}${Math.round(p * 100)}% · keep this page open`, (from + p * span) * 0.8);
  if (sp.kind === "hero") {
    // One cut for wide screens, one upright cut for phones, as the page-top videos have always had.
    const lg = await convertVideo(job.file, { ...base, box: [1920, 1080] }, say(0, 0.6, "wide version "));
    const sm = await convertVideo(job.file, { ...base, box: [720, 1280] }, say(0.6, 0.4, "phone version "));
    const plg = await grabPoster(lg.blob, 1920);
    const psm = await grabPoster(sm.blob, 720);
    return { kind: "video", lg: [lg.blob, "lg.mp4"], sm: [sm.blob, "sm.mp4"], poster_lg: plg ? [plg.blob, "plg.jpg"] : null,
             poster_sm: psm ? [psm.blob, "psm.jpg"] : null, note: lg.note };
  }
  const v = await convertVideo(job.file, { ...base, long: sp.vmax }, say(0, 1, "video "));
  const poster = await grabPoster(v.blob, 1080);
  return { kind: "video", file: [v.blob, "video.mp4"], poster: poster ? [poster.blob, "poster.jpg"] : null, w: v.w, h: v.h, note: v.note };
}

async function runSpots() {
  if (spotRunning) return;
  while (spotJobs.length) {
    const job = (spotRunning = spotJobs.shift());
    const sp = spots.find((s) => s.id === job.id);
    try {
      const { note, ...fields } = await prepareSpot(sp, job);
      const size = Object.values(fields).reduce((n, v) => n + (Array.isArray(v) ? v[0].size : 0), 0);
      if (LIMIT && size > LIMIT) throw new Error(`Too big to upload (${mb(size)}; the server takes up to ${mb(LIMIT)}).`);
      const start = job.isVideo ? 0.8 : 0;
      const res = await api("spot_set", { ...fields, spot: sp.id, caption: sp.caption || "" }, (p) => spotStatus(job, `Uploading ${Math.round(p * 100)}%`, start + p * (1 - start)));
      spotRunning = null;
      updateSpot(res.spot);
      spotStatus(job, "Live on the website" + (note ? ` (${note})` : ""), null);
      toast(`${sp.label}: live on the website`);
    } catch (ex) {
      spotRunning = null;
      updateSpot(sp);
      spotStatus(job, ex.message || "Something went wrong. Please try again.", null, true);
    }
  }
}

if (body.dataset.state === "app") {
  loadItems();
  if (location.hash === "#site") showTab(1);
}
if (body.dataset.state === "login") $("#password").focus();
