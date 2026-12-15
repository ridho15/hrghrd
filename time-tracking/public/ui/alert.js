import { $, esc } from './dom.js';

const MAX_VISIBLE = 3;
const KIND_CLASS = { ok: 'alert-ok', warn: 'alert-warn', danger: 'alert-danger', info: 'alert-info' };
const active = new Map();

function ensureRegion() {
  let el = $('#alert-region');
  if (!el) {
    el = document.createElement('div');
    el.id = 'alert-region';
    el.className = 'alert-stack';
    el.setAttribute('aria-live', 'polite');
    const main = $('main');
    if (main) main.prepend(el);
  }
  return el;
}

function renderAlerts() {
  const region = ensureRegion();
  const list = [...active.values()];
  region.innerHTML = list.map(a => `
    <div class="alert-item ${KIND_CLASS[a.kind] || KIND_CLASS.info}" data-alert-key="${esc(a.key)}" role="${a.kind === 'danger' || a.kind === 'warn' ? 'alert' : 'status'}">
      <div class="alert-item-body">
        ${a.title ? `<span class="alert-item-title">${esc(a.title)}${a.count > 1 ? `<span class="alert-count">${a.count}×</span>` : ''}</span>` : ''}
        <p class="alert-item-msg">${esc(a.message)}${!a.title && a.count > 1 ? `<span class="alert-count">${a.count}×</span>` : ''}</p>
        ${a.referenceCode ? `<p class="alert-item-ref">Kode bantuan: ${esc(a.referenceCode)}</p>` : ''}
      </div>
      <button type="button" class="alert-close" data-close-key="${esc(a.key)}" aria-label="Tutup pemberitahuan">×</button>
    </div>`).join('');
  region.querySelectorAll('.alert-close').forEach(btn => {
    btn.addEventListener('click', () => dismissAlert(btn.dataset.closeKey));
  });
}

export function dismissAlert(key) {
  const entry = active.get(key);
  if (entry?.timer) clearTimeout(entry.timer);
  active.delete(key);
  renderAlerts();
}

export function clearAlerts() {
  for (const entry of active.values()) {
    if (entry.timer) clearTimeout(entry.timer);
  }
  active.clear();
  const region = $('#alert-region');
  if (region) region.innerHTML = '';
}

/**
 * Push a deduplicated alert into AlertContainer.
 * Reuses active item for same `key` (incrementing counter) and caps visible list to 3.
 */
export function pushAlert({ key, kind = 'info', title = '', message, referenceCode = null, autoCloseMs } = {}) {
  const normKey = key || `${kind}:${title}:${message}`;
  const prev = active.get(normKey);
  if (prev?.timer) clearTimeout(prev.timer);

  if (!prev && active.size >= MAX_VISIBLE) {
    const oldestKey = active.keys().next().value;
    const oldest = active.get(oldestKey);
    if (oldest?.timer) clearTimeout(oldest.timer);
    active.delete(oldestKey);
  }

  const timeoutMs = autoCloseMs !== undefined ? autoCloseMs : (kind === 'ok' || kind === 'info' ? 5000 : 9000);
  const timer = timeoutMs > 0 ? setTimeout(() => dismissAlert(normKey), timeoutMs) : null;
  active.set(normKey, {
    key: normKey,
    kind,
    title,
    message: String(message || ''),
    referenceCode,
    count: prev ? prev.count + 1 : 1,
    timer,
  });
  renderAlerts();
}

/**
 * Prevent concurrent / rapid double-clicks on a button or action trigger.
 */
export async function withSubmitLock(triggerEl, fn, siblingButtons = []) {
  if (!triggerEl) return fn();
  if (triggerEl.dataset.busy === '1') return;
  const targets = [triggerEl, ...siblingButtons].filter(Boolean);
  triggerEl.dataset.busy = '1';
  const prevDisabled = targets.map(b => b.disabled);
  targets.forEach(b => { b.disabled = true; b.setAttribute('aria-busy', 'true'); });
  try {
    return await fn();
  } finally {
    delete triggerEl.dataset.busy;
    targets.forEach((b, i) => { b.disabled = prevDisabled[i]; b.removeAttribute('aria-busy'); });
  }
}
