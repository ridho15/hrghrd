// Agent offline-alert monitor. Logs online/offline transitions once a minute and
// optionally posts to a Slack/Teams-compatible webhook (guarded against SSRF).
import { lookup } from 'node:dns/promises';
import { isIP } from 'node:net';
import { getSetting, agentStates, logAlert, lastAlertTypes, offlineThresholdMin } from './db.mjs';

function isBlockedIp(ip) {
  let clean = String(ip || '').toLowerCase();
  if (clean.startsWith('::ffff:')) clean = clean.slice(7);
  const v = isIP(clean);
  if (v === 4) {
    const [a, b] = clean.split('.').map(Number);
    if (a === 0 || a === 10 || a === 127) return true;
    if (a === 100 && b >= 64 && b <= 127) return true;
    if (a === 169 && b === 254) return true;
    if (a === 172 && b >= 16 && b <= 31) return true;
    if (a === 192 && b === 168) return true;
    if (a >= 224) return true;
    return false;
  }
  if (v === 6) {
    return clean === '::' || clean === '::1' || clean.startsWith('fe80:') || clean.startsWith('fc') || clean.startsWith('fd');
  }
  return true;
}

/** Validates webhook URL against internal/loopback/metadata targets (SEC-10). */
export async function isSafeWebhookUrl(raw) {
  let u;
  try { u = new URL(String(raw || '').trim()); } catch { return false; }
  if (u.protocol !== 'https:' && u.protocol !== 'http:') return false;
  if (u.username || u.password || u.href.length > 500) return false;
  const host = u.hostname.toLowerCase().replace(/^\[|\]$/g, '');
  if (!host || host === 'localhost' || host.endsWith('.localhost') || host.endsWith('.local') || host.endsWith('.internal')) return false;
  if (isIP(host)) return !isBlockedIp(host);
  if (!host.includes('.')) return false; // internal single-label Docker service hostnames
  try {
    const resolved = await Promise.race([
      lookup(host, { all: true }),
      new Promise((_, rej) => setTimeout(() => rej(new Error('dns timeout')), 1500)),
    ]);
    if (Array.isArray(resolved) && resolved.some(r => isBlockedIp(r.address))) return false;
  } catch { /* Offline or unresolvable hostnames still undergo strict literal/host checks */ }
  return true;
}

// Last known state per employee. Seeded from the alert log so a server restart
// does not re-alert (or re-fire the webhook) for agents already known offline.
let prevState = null;

async function fireWebhook(employeeName, type, minutes) {
  const url = getSetting('alert_webhook_url', '');
  if (!url || !(await isSafeWebhookUrl(url))) return;
  const text = type === 'offline'
    ? `HRG Tracker: agent ${employeeName} offline, ${minutes} menit tanpa laporan.`
    : `HRG Tracker: agent ${employeeName} kembali online.`;
  try {
    await fetch(url, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ text }),
      redirect: 'error',
      signal: AbortSignal.timeout(8000),
    });
  } catch { /* best effort */ }
}

export function evaluateAlerts(names) {
  if (!prevState) prevState = lastAlertTypes();
  for (const s of agentStates(offlineThresholdMin())) {
    const state = s.state === 'offline' ? 'offline' : 'online'; // paused agents still heartbeat
    const prev = prevState.get(s.id) ?? 'online';
    if (state !== prev) {
      logAlert(s.id, state, state === 'offline' ? s.offline_minutes : null);
      fireWebhook(names.get(s.id) || `#${s.id}`, state, s.offline_minutes);
    }
    prevState.set(s.id, state);
  }
}

export function startAlertMonitor(getNames, intervalMs = 60_000) {
  const run = () => {
    try { evaluateAlerts(getNames()); }
    catch (e) { console.error('alert monitor:', e.message); }
  };
  run();
  const timer = setInterval(run, intervalMs);
  timer.unref?.();
  return timer;
}
