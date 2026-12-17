/* Gallery uploads page.
   Photos are resized in the browser (which also turns iPhone HEIC into JPEG on Safari and drops
   location data) and the server makes the WebP sizes. Videos are converted here to H.264 MP4
   with mediabunny (WebCodecs): iPhone HEVC footage does not play on many Android phones or
   Windows PCs, and Hostinger cannot run ffmpeg. */

const MAX_SECONDS = 90;      // longer videos are trimmed to their first 90 seconds
const LONG_EDGE = 1280;      // video size: 1280 px on the long side
const VIDEO_BITRATE = 2500000;
const PHOTO_MAX_W = 1600;    // the gallery never shows photos wider than 1600 px
const PHOTO_MAX_H = 2400;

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
  } catch (ex) {
    err.textContent = ex.message;
    err.hidden = false;
  } finally {
    btn.disabled = false;
  }
});

document.querySelector("[data-logout]").addEventListener("click", async () => {
  if (busy() && !confirm("Uploads are still running. Log out and stop them?")) return;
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

async function preparePhoto(file) {
  let bmp;
  try {
    bmp = await decodeImage(file);
  } catch (_) {
    if (/^image\/(jpeg|png|webp)$/.test(file.type)) return file; // the server can still read it
    throw new Error("This browser can't open this photo (often an iPhone HEIC file). Try Safari, or save it as JPEG first.");
  }
  const scale = Math.min(1, PHOTO_MAX_W / bmp.width, PHOTO_MAX_H / bmp.height);
  const canvas = document.createElement("canvas");
  canvas.width = Math.round(bmp.width * scale);
  canvas.height = Math.round(bmp.height * scale);
  canvas.getContext("2d").drawImage(bmp, 0, 0, canvas.width, canvas.height);
  bmp.close && bmp.close();
  return canvasBlob(canvas, "image/jpeg", 0.9);
}

function grabPoster(blob) {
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
      const scale = Math.min(1, 1080 / v.videoWidth);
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

let mediabunny;
async function prepareVideo(file, onProgress) {
  mediabunny ||= await import("./vendor/mediabunny.min.js");
  const m = mediabunny;
  const input = new m.Input({ formats: m.ALL_FORMATS, source: new m.BlobSource(file) });
  let track = null;
  try { track = await input.getPrimaryVideoTrack(); } catch (_) { /* not a container we know */ }
  if (!track) throw new Error("This file isn't a video we can read.");

  const dw = track.displayWidth;
  const dh = track.displayHeight;
  const scale = Math.min(1, LONG_EDGE / Math.max(dw, dh));
  const width = 2 * Math.round((dw * scale) / 2);
  const height = 2 * Math.round((dh * scale) / 2);
  const duration = await input.computeDuration();
  const trimmed = duration > MAX_SECONDS + 0.5;

  const canConvert = (await track.canDecode()) && (await m.canEncodeVideo("avc", { width, height, bitrate: VIDEO_BITRATE }));
  if (!canConvert) {
    const mime = await input.getMimeType();
    if (track.codec === "avc" && mime.startsWith("video/mp4") && !trimmed) return { blob: file, w: dw, h: dh, note: "uploaded without compressing" };
    throw new Error("This browser can't convert this video. Open this page in Chrome, or Safari on an up-to-date iPhone or Mac, and try again.");
  }

  let fps = 0;
  try { fps = (await track.computePacketStats(120)).averagePacketRate; } catch (_) { /* keep the source frame rate */ }
  const audio = await input.getPrimaryAudioTrack();
  const keepAudio = !!audio && (await audio.canDecode()) && (await m.canEncodeAudio("aac", { numberOfChannels: 2, sampleRate: 48000, bitrate: 128000 }));

  const output = new m.Output({ format: new m.Mp4OutputFormat({ fastStart: "in-memory" }), target: new m.BufferTarget() });
  const conversion = await m.Conversion.init({
    input,
    output,
    tracks: "primary",
    showWarnings: false,
    tags: {}, // drop the source's metadata, which on phones includes where it was filmed
    video: { width, height, fit: "contain", codec: "avc", bitrate: VIDEO_BITRATE, forceTranscode: true, ...(fps > 31 ? { frameRate: 30 } : {}) },
    audio: keepAudio ? { codec: "aac", bitrate: 128000, numberOfChannels: 2, sampleRate: 48000 } : { discard: true },
    ...(trimmed ? { trim: { start: 0, end: MAX_SECONDS } } : {}),
  });
  if (!conversion.isValid) throw new Error("This video couldn't be converted in this browser. Try Chrome or Safari.");
  conversion.onProgress = (p) => onProgress(p);
  await conversion.execute();
  const notes = [];
  if (trimmed) notes.push(`shortened to the first ${MAX_SECONDS} seconds`);
  if (audio && !keepAudio) notes.push("sound removed");
  return { blob: new Blob([output.target.buffer], { type: "video/mp4" }), w: width, h: height, note: notes.join(", ") };
}

/* ---------- the upload queue ---------- */

const queue = [];
let running = false;
const busy = () => running || queue.length > 0;

window.addEventListener("beforeunload", (e) => {
  if (busy()) { e.preventDefault(); e.returnValue = ""; }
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

if (body.dataset.state === "app") loadItems();
if (body.dataset.state === "login") $("#password").focus();
