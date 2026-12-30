'use strict';

const sizeLabel = (bytes) => {
  if (bytes < 1000) return `${bytes} B`;
  const exponent = Math.min(3, Math.floor(Math.log(bytes) / Math.log(1000)));
  return `${Number((bytes / 1000 ** exponent).toFixed(1))} ${['B', 'KB', 'MB', 'GB'][exponent]}`;
};

const element = (tag, text, className) => {
  const node = document.createElement(tag);
  if (text !== undefined) node.textContent = text;
  if (className) node.className = className;
  return node;
};

const timeLabel = (seconds) => {
  if (seconds < 60) return `${Math.max(1, Math.round(seconds))}s`;
  const minutes = Math.ceil(seconds / 60);
  return minutes >= 60 ? `${Math.floor(minutes / 60)}h ${minutes % 60}m` : `${minutes}m`;
};

// Fatal failures are not worth another attempt with the same request.
const fail = (message, { fatal = false, status } = {}) => Object.assign(new Error(message), { fatal, status });

async function api(path, data, timeout = 30000) {
  let response;
  try {
    response = await fetch(path, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(data), signal: AbortSignal.timeout(timeout),
    });
  } catch {
    throw fail('Could not reach the server. Check your connection and try again.');
  }
  // A proxy in front of the server may answer with a page of its own.
  const result = await response.json().catch(() => null);
  if (!response.ok || !result) {
    const { status } = response;
    throw fail(result?.error?.message || `Request failed (${status}). Please try again.`, {
      status, fatal: status >= 400 && status < 500 && status !== 408 && status !== 429,
    });
  }
  return result;
}

const ATTEMPTS = 8;

// Waits 1, 2, 4 … 30 seconds before another attempt, and for as long as the device is offline.
async function pause(attempt, signal) {
  await new Promise((resolve) => {
    setTimeout(resolve, Math.min(30000, 1000 * 2 ** attempt));
    signal?.addEventListener('abort', resolve, { once: true });
  });
  if (!navigator.onLine && !signal?.aborted) {
    await new Promise((resolve) => {
      window.addEventListener('online', resolve, { once: true });
      signal?.addEventListener('abort', resolve, { once: true });
    });
  }
  signal?.throwIfAborted();
}

async function persist(action, signal) {
  for (let attempt = 0; ; attempt++) {
    try {
      return await action();
    } catch (failure) {
      if (failure.fatal || attempt >= 4) throw failure;
      await pause(attempt, signal);
    }
  }
}

// The browser streams the blob from disk; it is never read into memory here.
function put(url, headers, blob, progress, signal, timeout = 0) {
  return new Promise((resolve, reject) => {
    signal.throwIfAborted();
    const xhr = new XMLHttpRequest();
    let stalled;
    const alive = () => {
      clearTimeout(stalled);
      stalled = setTimeout(() => xhr.abort(), 120000);
    };
    const cancel = () => xhr.abort();
    xhr.open('PUT', url);
    xhr.timeout = timeout;
    for (const [key, value] of Object.entries(headers)) xhr.setRequestHeader(key, value);
    xhr.upload.addEventListener('progress', (event) => { alive(); progress(event.loaded); });
    xhr.addEventListener('load', () => resolve(xhr));
    xhr.addEventListener('error', () => {
      // A file changed or removed on disk fails just like the network does.
      blob.slice(0, 1).arrayBuffer().then(
        () => reject(fail('Could not reach storage. Check your connection and try again.')),
        () => reject(fail('The file can no longer be read. Choose it again.', { fatal: true })),
      );
    });
    xhr.addEventListener('timeout', () => reject(fail('The upload took too long. Please try again.')));
    xhr.addEventListener('abort', () => reject(fail('The upload was interrupted. Please try again.')));
    xhr.addEventListener('loadend', () => {
      clearTimeout(stalled);
      signal.removeEventListener('abort', cancel);
    });
    signal.addEventListener('abort', cancel, { once: true });
    alive();
    xhr.send(blob);
  });
}

async function putWhole(file, upload, progress, signal) {
  // Leave five minutes of the one-hour upload window for verification and retries.
  const { status } = await put(upload.upload.url, upload.upload.headers, file, progress, signal, 55 * 60 * 1000);
  // A retry can find an object written by the previous attempt: completion checks its size.
  if ((status < 200 || status >= 300) && status !== 412) throw fail('Storage refused the upload. Please try again.');
}

const partLength = (upload, number) => Math.min(upload.part_size, upload.size - (number - 1) * upload.part_size);
const partsDone = (upload) => {
  let bytes = 0;
  for (let number = 1; number <= upload.parts; number++) if (upload.etags[number - 1]) bytes += partLength(upload, number);
  return bytes;
};

async function putParts(file, upload, progress, signal) {
  const stop = new AbortController();
  const ended = AbortSignal.any([signal, stop.signal]);
  const queue = [];
  for (let number = 1; number <= upload.parts; number++) if (!upload.etags[number - 1]) queue.push(number);
  const sending = new Map();
  const urls = new Map();
  let asking;
  const report = () => progress(partsDone(upload) + [...sending.values()].reduce((sum, bytes) => sum + bytes, 0));
  const usable = (number) => urls.get(number)?.until > Date.now();

  async function ask(number) {
    const wanted = [number, ...queue.filter((next) => next !== number && !usable(next))].slice(0, 8);
    const asked = Date.now();
    const answer = await api(`/api/uploads/${upload.id}/parts`, { token: upload.token, parts: wanted });
    // After a cancel nothing may be kept.
    ended.throwIfAborted();
    for (const { part, url } of answer.urls) urls.set(part, { url, until: asked + answer.url_seconds * 900 });
    upload.upload_until = answer.upload_until;
    saved.write(upload);
  }

  async function urlOf(number) {
    while (!usable(number)) {
      ended.throwIfAborted();
      asking ??= ask(number).finally(() => { asking = undefined; });
      await asking;
    }
    return urls.get(number).url;
  }

  async function send(number) {
    const start = (number - 1) * upload.part_size;
    const blob = file.slice(start, start + partLength(upload, number));
    const xhr = await put(await urlOf(number), {}, blob, (bytes) => {
      sending.set(number, Math.min(bytes, blob.size));
      report();
    }, ended);
    if (xhr.status < 200 || xhr.status >= 300) throw fail('Storage refused a part of the file. Please try again.');
    const etag = xhr.getResponseHeader('ETag');
    if (!etag) {
      throw fail('Storage does not show the ETag of uploaded parts. The CORS rule of the bucket must have "ExposeHeaders": ["ETag"].', { fatal: true });
    }
    ended.throwIfAborted();
    upload.etags[number - 1] = etag.replaceAll('"', '');
    saved.write(upload);
  }

  async function work() {
    for (let number; (number = queue.shift()) !== undefined;) {
      for (let attempt = 0; ; attempt++) {
        try {
          await send(number);
          sending.delete(number);
          report();
          break;
        } catch (failure) {
          sending.delete(number);
          // It may have expired: the next attempt gets a new one.
          urls.delete(number);
          report();
          if (ended.aborted || failure.fatal || attempt >= ATTEMPTS - 1) throw failure;
          await pause(attempt, ended);
        }
      }
    }
  }

  report();
  try {
    await Promise.all([work(), work(), work(), work()]);
  } finally {
    stop.abort();
  }
}

// Uploads in parts that can go on after a reload, when the same file is chosen again.
const saved = {
  prefix: 'drop:upload:',
  write(upload) {
    try { localStorage.setItem(this.prefix + upload.id, JSON.stringify(upload)); } catch { /* Then it cannot be resumed. */ }
  },
  remove(upload) {
    try { localStorage.removeItem(this.prefix + upload.id); } catch { /* Nothing was kept. */ }
  },
  all() {
    const uploads = [];
    try {
      for (const key of Object.keys(localStorage)) {
        if (!key.startsWith(this.prefix)) continue;
        const upload = JSON.parse(localStorage.getItem(key));
        if (Date.parse(upload.upload_until) > Date.now()) uploads.push(upload);
        else localStorage.removeItem(key);
      }
    } catch { /* Storage is turned off or was changed by hand. */ }
    return uploads;
  },
};

// Keeps two tabs from working on one upload. Returns what lets go of it, or null when another has it.
function hold(upload) {
  if (!navigator.locks) return Promise.resolve(() => {});
  return new Promise((resolve) => {
    navigator.locks.request(saved.prefix + upload.id, { ifAvailable: true }, (lock) => {
      if (!lock) return resolve(null);
      return new Promise((release) => { resolve(release); });
    }).catch(() => resolve(() => {}));
  });
}

const abortUpload = (upload) => persist(() => api(`/api/uploads/${upload.id}/abort`, { token: upload.token }))
  .catch(() => { /* The server gives it up by itself when its time is over. */ });

async function copyLink(button, link, input, status) {
  try {
    await navigator.clipboard.writeText(link);
    button.textContent = 'Copied';
    if (status) status.textContent = 'Link copied.';
    setTimeout(() => { button.textContent = 'Copy link'; }, 2000);
  } catch {
    if (!input) {
      input = element('input');
      input.readOnly = true;
      input.value = link;
      input.setAttribute('aria-label', 'Sharing link — select and copy');
      button.after(input);
    }
    input.focus();
    input.select();
    if (status) status.textContent = 'Select and copy the link above.';
  }
}

const uploader = document.querySelector('[data-uploader]');
if (uploader) {
  const zone = uploader;
  const picker = uploader.querySelector('input[type="file"]');
  const list = uploader.querySelector('[data-upload-list]');
  const error = uploader.querySelector('[data-upload-error]');
  const maxBytes = Number(uploader.dataset.maxBytes);
  const unfinished = new Map();
  let queue = Promise.resolve();
  let active = 0;
  let dragDepth = 0;

  function addRow(name, text) {
    uploader.querySelector('[data-upload-results]').hidden = false;
    const row = element('div', undefined, 'upload-item');
    const status = element('p', text, 'muted');
    status.setAttribute('role', 'status');
    row.append(element('p', name, 'filename strong'), status);
    list.append(row);
    return { row, status };
  }

  function addButton(parent, text, action) {
    const button = element('button', text);
    button.type = 'button';
    button.addEventListener('click', action);
    parent.append(button);
    return button;
  }

  async function takeSaved(file) {
    for (const upload of saved.all()) {
      if (upload.name !== file.name || upload.size !== file.size || upload.modified !== file.lastModified) continue;
      const release = await hold(upload);
      if (!release) continue;
      unfinished.get(upload.id)?.remove();
      unfinished.delete(upload.id);
      return { upload, release };
    }
    return null;
  }

  async function begin(file) {
    const { multipart, ...upload } = await api('/api/uploads', { name: file.name, size: file.size });
    if (!multipart) return { upload, release: () => {} };
    Object.assign(upload, multipart, { name: file.name, size: file.size, modified: file.lastModified, etags: [] });
    const release = await hold(upload) || (() => {});
    saved.write(upload);
    return { upload, release };
  }

  // Bytes sent, speed over the last seconds and time left. Not a live region: it changes every second.
  function meter(size, progress, detail) {
    let bytes = 0;
    let samples = [];
    const show = () => {
      const now = performance.now();
      samples = [...samples.filter((sample) => now - sample.now < 15000), { now, bytes }];
      const seconds = (now - samples[0].now) / 1000;
      const speed = seconds > 0 ? (bytes - samples[0].bytes) / seconds : 0;
      const text = [`${Math.floor(size ? bytes / size * 100 : 0)}%`, `${sizeLabel(bytes)} of ${sizeLabel(size)}`];
      if (speed > 0) text.push(`${sizeLabel(Math.round(speed))}/s`, `${timeLabel((size - bytes) / speed)} left`);
      if (!navigator.onLine) text.push('waiting for the connection');
      detail.textContent = text.join(' · ');
    };
    const timer = setInterval(show, 1000);
    return {
      update(value) {
        const first = !samples.length;
        bytes = Math.min(size, value);
        progress.value = size ? bytes / size * 100 : 0;
        if (first) show();
      },
      stop() { clearInterval(timer); },
    };
  }

  function addFile(file) {
    const { row, status } = addRow(file.name, `Queued · ${sizeLabel(file.size)}`);
    if (file.size > maxBytes) {
      status.textContent = `Too large. The limit is ${sizeLabel(maxBytes)} per file.`;
      status.className = 'error';
      return;
    }
    const progress = element('progress');
    progress.max = 100;
    progress.value = 0;
    progress.setAttribute('aria-label', `Upload progress for ${file.name}`);
    const detail = element('p', undefined, 'muted');
    detail.hidden = true;
    const actions = element('div', undefined, 'actions');
    row.append(progress, detail, actions);
    let upload;
    let release = () => {};
    let sent = false;
    let cancelled = false;
    let controller;

    const retry = addButton(actions, 'Try again', () => {
      retry.hidden = true;
      status.textContent = 'Queued';
      status.className = 'muted';
      queue = queue.then(run);
    });
    retry.hidden = true;
    const cancel = addButton(actions, 'Cancel', () => {
      cancelled = true;
      controller?.abort();
      actions.remove();
      progress.hidden = true;
      detail.hidden = true;
      status.textContent = 'Cancelled';
      status.className = 'muted';
      forget(true);
    });

    function forget(abort) {
      if (upload?.parts) {
        saved.remove(upload);
        if (abort) abortUpload(upload);
      }
      release();
      release = () => {};
      upload = undefined;
      sent = false;
    }

    async function prepare() {
      if (upload && Date.parse(upload.upload_until) <= Date.now()) forget(false);
      if (upload) return false;
      status.textContent = `Preparing · ${sizeLabel(file.size)}`;
      const found = await takeSaved(file);
      ({ upload, release } = found || await begin(file));
      if (cancelled) forget(true);
      controller.signal.throwIfAborted();
      return Boolean(found);
    }

    async function send() {
      const resumed = await prepare();
      try {
        if (!sent) {
          status.textContent = `${resumed ? 'Resuming' : 'Uploading'} · ${sizeLabel(file.size)}`;
          detail.hidden = false;
          const speed = meter(file.size, progress, detail);
          try {
            await (upload.parts ? putParts : putWhole)(file, upload, speed.update, controller.signal);
          } finally {
            speed.stop();
            detail.hidden = true;
          }
          controller.signal.throwIfAborted();
          sent = true;
        }
        progress.value = 100;
        cancel.hidden = true;
        status.textContent = 'Finishing upload…';
        const { id, token, etags } = upload;
        // Storage needs some time to join many parts.
        return await persist(() => api(`/api/uploads/${id}/complete`, etags ? { token, etags } : { token }, 90000));
      } catch (failure) {
        if (cancelled || !upload) throw failure;
        const gone = [404, 410].includes(failure.status);
        // Nothing more can come of this upload; another attempt must begin a new one.
        if (failure.fatal && (upload.parts || gone)) forget(!gone);
        if (resumed && gone) {
          cancel.hidden = false;
          return send();
        }
        throw failure;
      }
    }

    async function run() {
      if (cancelled) return;
      controller = new AbortController();
      active++;
      retry.hidden = true;
      cancel.hidden = false;
      progress.hidden = false;
      status.className = 'muted';
      row.setAttribute('aria-busy', 'true');
      try {
        const shared = await send();
        forget(false);
        actions.remove();
        progress.hidden = true;
        status.textContent = `${sizeLabel(file.size)} · available for `;
        const expires = element('time', '24h');
        expires.dateTime = shared.expires_at;
        expires.dataset.expires = shared.expires_at;
        status.append(expires);
        const group = element('div', undefined, 'input-group');
        const input = element('input');
        input.type = 'text';
        input.readOnly = true;
        input.value = shared.url;
        input.setAttribute('aria-label', `Sharing link for ${file.name}`);
        input.addEventListener('focus', () => input.select());
        group.append(input);
        const copy = addButton(group, 'Copy link', () => copyLink(copy, shared.url, input));
        row.append(group);
        updateCountdowns();
      } catch (failure) {
        if (cancelled) return;
        status.textContent = failure.message || 'Upload failed. Please try again.';
        status.className = 'error';
        progress.hidden = true;
        retry.hidden = false;
        cancel.hidden = false;
      } finally {
        active--;
        row.removeAttribute('aria-busy');
      }
    }
    queue = queue.then(run);
  }

  function addFiles(files) {
    error.hidden = true;
    if (files.length > 20) {
      error.textContent = 'Choose up to 20 files at a time.';
      error.hidden = false;
      return;
    }
    for (const file of files) addFile(file);
  }

  async function showUnfinished() {
    for (const upload of saved.all()) {
      const release = await hold(upload);
      // Another tab is still uploading it.
      if (!release) continue;
      release();
      const percent = Math.floor(partsDone(upload) / upload.size * 100);
      const { row } = addRow(upload.name, `Interrupted at ${percent}% of ${sizeLabel(upload.size)}. Choose the same file to continue.`);
      unfinished.set(upload.id, row);
      const actions = element('div', undefined, 'actions');
      row.append(actions);
      addButton(actions, 'Choose file', () => picker.click());
      addButton(actions, 'Cancel', async () => {
        row.remove();
        unfinished.delete(upload.id);
        uploader.querySelector('[data-upload-results]').hidden = !list.children.length;
        const mine = await hold(upload);
        if (!mine) return;
        saved.remove(upload);
        mine();
        abortUpload(upload);
      });
    }
  }
  showUnfinished();
  window.addEventListener('beforeunload', (event) => { if (active) event.preventDefault(); });

  uploader.querySelector('[data-choose]').addEventListener('click', () => picker.click());
  picker.addEventListener('change', () => { addFiles([...picker.files]); picker.value = ''; });
  zone.addEventListener('dragenter', (event) => { event.preventDefault(); dragDepth++; zone.dataset.dragging = ''; });
  zone.addEventListener('dragover', (event) => { event.preventDefault(); event.dataTransfer.dropEffect = 'copy'; });
  zone.addEventListener('dragleave', () => { if (--dragDepth <= 0) { dragDepth = 0; delete zone.dataset.dragging; } });
  zone.addEventListener('drop', (event) => {
    event.preventDefault();
    dragDepth = 0;
    delete zone.dataset.dragging;
    addFiles([...event.dataTransfer.files]);
  });
  // Do not navigate away and open a file if it is accidentally dropped outside the target.
  document.addEventListener('dragover', (event) => event.preventDefault());
  document.addEventListener('drop', (event) => event.preventDefault());
}

for (const button of document.querySelectorAll('[data-copy]')) {
  button.addEventListener('click', () => copyLink(button, button.dataset.copy, null, document.querySelector('[data-copy-status]')));
}

function updateCountdowns() {
  for (const time of document.querySelectorAll('[data-expires]')) {
    const remaining = Date.parse(time.dataset.expires) - Date.now();
    if (remaining <= 0) {
      time.textContent = 'Expired';
      const scope = time.closest('tr, .upload-item, .file-details');
      for (const action of scope?.querySelectorAll('button, a') || []) {
        action.setAttribute('aria-disabled', 'true');
        if (action.tagName === 'BUTTON') action.disabled = true;
        if (action.tagName === 'A') action.removeAttribute('href');
      }
    } else {
      const minutes = Math.ceil(remaining / 60000);
      time.textContent = minutes >= 60 ? `${Math.floor(minutes / 60)}h ${minutes % 60}m` : `${minutes}m`;
    }
  }
}
updateCountdowns();
setInterval(updateCountdowns, 15000);
