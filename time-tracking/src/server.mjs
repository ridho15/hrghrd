// HTTP server — zero external deps (node:http + node:sqlite).
import http from 'node:http';
import https from 'node:https';
import { readFile } from 'node:fs/promises';
import { readFileSync } from 'node:fs';
import { createHash, createHmac, timingSafeEqual } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { dirname, join, normalize, extname, sep } from 'node:path';
import {
  db, createEmployee, getEmployee, listEmployees, setEmployeeActive, regenerateAgentToken,
  recordHeartbeat, recordInterval, agentStates, offlineAgents, recentAlerts, offlineThresholdMin,
  listCategories, setCategory, observedApps, getSetting, setSetting,
  trackedSeconds, hasOverlappingTimesheet, createTimesheet, listTimesheetsByEmployee,
  listTimesheets, reviewTimesheet, pendingTimesheetCount,
  createUser, listUsers, deleteUser,
  createDevice, getDevice, getDeviceByCode, getDefaultDeviceByBranch, listDevices, listDevicesByBranch,
  updateDevice, setDeviceActive, regenerateDeviceToken, recordDeviceHeartbeat, currentDeviceSession,
  deviceEmployeeForInterval, endDeviceSession, endEmployeeDeviceSessions, startDeviceSession, employeeDeviceSessions,
  employeeForHrisUser, findEmployeeForHrisUser, getEmployeeByHrisUser, syncHrisBranch, syncHrisUser,
  writeAuditLog, listAuditLogs,
  paginationMeta, queryEmployees, queryDevices, queryTimesheets, queryObservedApps,
} from './db.mjs';
import { FRIENDLY, makeReferenceCode, toFriendlyError } from './messages.mjs';
import {
  login, portalLogin, logout, getSession, hasRole, verifyCsrf,
  sessionCookieHeader, DASHBOARD_COOKIE, PORTAL_COOKIE,
  rateLimited, rateLimitedAgent, noteAgentFailure, clientIp, authAgent,
  purgeUserSessions, isUsingDefaultAdminPassword, hashPassword, USERNAME_RE,
} from './auth.mjs';
import { startAlertMonitor, isSafeWebhookUrl } from './alerts.mjs';
import { buildKpiReport } from './report.mjs';
import { allEmployeesSummary, employeeSummary, employeeTimeline } from './kpi.mjs';
import { isValidTimeZone, isValidDate, dateRangeUtc, localDateOf, daysBetween, safeTz } from './tz.mjs';

const __dirname = dirname(fileURLToPath(import.meta.url));
const PUBLIC_DIR = join(__dirname, '..', 'public');
const PORT = Number(process.env.PORT || 3000);

const MIME = {
  '.html': 'text/html; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.ico': 'image/x-icon',
  '.woff2': 'font/woff2',
  '.txt': 'text/plain; charset=utf-8',
};

const SECURITY_HEADERS = {
  'x-content-type-options': 'nosniff',
  'x-frame-options': 'SAMEORIGIN',
  'referrer-policy': 'no-referrer',
  'cross-origin-opener-policy': 'same-origin',
  // No inline scripts anywhere: injected markup can't execute even if it slips through.
  'content-security-policy': "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
    + "img-src 'self' data:; media-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'none'; "
    + "form-action 'self'; frame-ancestors 'self'",
};

class HttpError extends Error {
  constructor(status, message) { super(message); this.status = status; }
}
const bad = (msg) => new HttpError(400, msg);
const invalid = (msg) => new HttpError(422, msg); // well-formed but rejected → agent drops it

function send(res, status, body, headers = {}) {
  const data = typeof body === 'string' || Buffer.isBuffer(body) ? body : JSON.stringify(body);
  res.writeHead(status, { 'content-type': 'application/json; charset=utf-8', ...SECURITY_HEADERS, ...headers });
  res.end(data);
}

async function readRaw(req, limit = 64 * 1024) {
  const chunks = [];
  let size = 0;
  for await (const c of req) {
    size += c.length;
    if (size > limit) throw new HttpError(413, FRIENDLY.PAYLOAD_TOO_LARGE);
    chunks.push(c);
  }
  return Buffer.concat(chunks);
}

function parseJsonObject(buf) {
  if (!buf.length) return {};
  let v;
  try { v = JSON.parse(buf.toString('utf8')); }
  catch { throw bad(FRIENDLY.INVALID_BODY); }
  if (!v || typeof v !== 'object' || Array.isArray(v)) throw bad(FRIENDLY.INVALID_BODY);
  return v;
}

async function readJson(req, limit = 64 * 1024) {
  return parseJsonObject(await readRaw(req, limit));
}

// ---- HRIS integration (signed webhook) ----
// HRIS signs `${timestamp}\n${METHOD}\n${path?query}\n${sha256hex(rawBody)}` with HMAC-SHA256
// using HRIS_WEBHOOK_SECRET and sends X-HRG-Timestamp (unix seconds) + X-HRG-Signature (hex).
// Method and path are signed so a captured request cannot be replayed against another
// endpoint (e.g. token rotation); each write (POST) signature is accepted once within the 5-minute window.
const HRIS_SECRET = process.env.HRIS_WEBHOOK_SECRET || '';
const seenHrisSignatures = new Map();
function hrisCanonical(ts, method, pathQuery, raw) {
  const bodyHash = createHash('sha256').update(raw || Buffer.alloc(0)).digest('hex');
  return `${ts}\n${String(method).toUpperCase()}\n${pathQuery}\n${bodyHash}`;
}
function verifyHrisSignature(req, raw, url) {
  const ts = Number(req.headers['x-hrg-timestamp']);
  const sig = String(req.headers['x-hrg-signature'] || '');
  const now = Date.now() / 1000;
  if (!Number.isInteger(ts) || Math.abs(now - ts) > 300) return false;
  if (!/^[0-9a-f]{64}$/.test(sig)) return false;
  const expected = createHmac('sha256', HRIS_SECRET)
    .update(hrisCanonical(ts, req.method, url.pathname + url.search, raw)).digest();
  if (!timingSafeEqual(expected, Buffer.from(sig, 'hex'))) return false;
  if (req.method === 'GET') return true; // read-only; method+path binding already blocks reuse on writes
  for (const [k, exp] of seenHrisSignatures) if (exp < now) seenHrisSignatures.delete(k);
  if (seenHrisSignatures.has(sig)) return false;
  seenHrisSignatures.set(sig, ts + 301);
  return true;
}

function eventInstant(v) {
  const t = v == null ? Date.now() : Date.parse(v);
  if (!Number.isFinite(t)) throw bad('at must be an ISO timestamp');
  if (t > Date.now() + 5 * 60 * 1000 || t < Date.now() - 7 * 86400 * 1000) throw bad('at out of range');
  return new Date(Math.min(t, Date.now())).toISOString();
}

function kioskOpenUrl(device) {
  if (!device.kiosk_url) return null;
  try {
    const u = new URL(device.kiosk_url);
    u.searchParams.set('device', device.code);
    return u.toString();
  } catch { return null; }
}

function deviceView(d) {
  return d && { ...d, kiosk_open_url: kioskOpenUrl(d) };
}

function validKioskUrl(v) {
  const s = optStr(v, 300, 'kiosk_url');
  if (!s) return null;
  let u;
  try { u = new URL(s); } catch { throw bad('Alamat kiosk belum valid. Awali dengan https:// atau http://.'); }
  if (u.protocol !== 'https:' && u.protocol !== 'http:') throw bad('Alamat kiosk belum valid. Awali dengan https:// atau http://.');
  return u.toString();
}

// ---- Small validators ----
function optStr(v, max, field) {
  if (v == null || v === '') return null;
  if (typeof v !== 'string') throw bad('Format isian belum sesuai.');
  const s = v.replace(/[\u0000-\u001f\u007f]/g, '').trim();
  if (s.length > max) throw bad(`Isian terlalu panjang, maksimal ${max} karakter.`);
  return s || null;
}
function nonNegInt(v, field, max) {
  if (typeof v !== 'number' || !Number.isInteger(v) || v < 0 || v > max)
    throw invalid(`${field} must be an integer 0..${max}`);
  return v;
}

// Validate + normalize one agent interval. Timestamps are re-serialized with
// toISOString() so lexical range comparisons in SQL are always correct.
function validateInterval(b) {
  const s = Date.parse(b.started_at), e = Date.parse(b.ended_at);
  if (!Number.isFinite(s) || !Number.isFinite(e)) throw invalid('started_at/ended_at must be ISO timestamps');
  if (e <= s) throw invalid('ended_at must be after started_at');
  const span = (e - s) / 1000;
  if (span > 24 * 3600) throw invalid('interval longer than 24h');
  const now = Date.now();
  if (e > now + 5 * 60 * 1000) throw invalid('interval is in the future');
  if (s < now - 45 * 86400 * 1000) throw invalid('interval older than 45 days');
  const active = nonNegInt(b.active_seconds, 'active_seconds', 86400);
  const idle = nonNegInt(b.idle_seconds ?? 0, 'idle_seconds', 86400);
  if (active + idle > span + 60) throw invalid('active+idle exceeds the interval length');
  const clientId = b.client_id == null ? null : String(b.client_id);
  if (clientId && !/^[A-Za-z0-9-]{8,64}$/.test(clientId)) throw invalid('client_id format');
  let app = null;
  try { app = optStr(b.foreground_app, 128, 'foreground_app'); } catch (err) { throw invalid(err.message); }
  let site = null;
  try {
    const rawSite = optStr(b.website_domain, 128, 'website_domain');
    if (rawSite) {
      const low = rawSite.toLowerCase();
      if (!/^[a-z0-9][a-z0-9._:-]{0,127}$/.test(low)) throw bad('website_domain format');
      site = low;
    }
  } catch (err) { throw invalid(err.message); }
  let breakdown = null;
  if (b.app_breakdown != null) {
    if (!Array.isArray(b.app_breakdown) || b.app_breakdown.length > 25)
      throw invalid('app_breakdown must be an array of at most 25 entries');
    breakdown = [];
    for (const entry of b.app_breakdown) {
      if (!entry || typeof entry !== 'object') throw invalid('invalid app_breakdown entry');
      const eApp = optStr(entry.app_name, 128, 'app_name') || '';
      const rawESite = optStr(entry.website_domain, 128, 'website_domain');
      const eSite = rawESite ? rawESite.toLowerCase() : null;
      if (eSite && !/^[a-z0-9][a-z0-9._:-]{0,127}$/.test(eSite)) throw invalid('website_domain format');
      const eSec = nonNegInt(entry.active_seconds ?? 0, 'breakdown.active_seconds', 86400);
      if ((eApp || eSite) && eSec > 0) breakdown.push({ app_name: eApp, website_domain: eSite, active_seconds: eSec });
    }
  }
  return {
    client_id: clientId,
    hostname: typeof b.hostname === 'string' ? b.hostname.slice(0, 64) : null,
    started_at: new Date(s).toISOString(),
    ended_at: new Date(e).toISOString(),
    active_seconds: active,
    idle_seconds: idle,
    keystrokes: nonNegInt(b.keystrokes ?? 0, 'keystrokes', Math.ceil(span) * 25 + 100),
    mouse_moves: nonNegInt(b.mouse_moves ?? 0, 'mouse_moves', Math.ceil(span) * 1000 + 1000),
    foreground_app: app,
    website_domain: site,
    app_breakdown: breakdown,
  };
}

// Query → range for KPI/timeline: local dates (preferred) or raw ISO instants.
function rangeQuery(url) {
  const q = {};
  const fromDate = url.searchParams.get('fromDate'), toDate = url.searchParams.get('toDate');
  if (fromDate || toDate) {
    if (!isValidDate(fromDate) || !isValidDate(toDate) || fromDate > toDate || daysBetween(fromDate, toDate) > 400)
      throw bad(FRIENDLY.BAD_DATE_RANGE);
    q.fromDate = fromDate; q.toDate = toDate;
    return q;
  }
  for (const k of ['from', 'to']) {
    const v = url.searchParams.get(k);
    if (v) {
      const t = Date.parse(v);
      if (!Number.isFinite(t)) throw bad(FRIENDLY.BAD_DATE_RANGE);
      q[k] = new Date(t).toISOString();
    }
  }
  return q;
}

function pageQuery(url, { defaultLimit = 20, maxLimit = 100 } = {}) {
  const page = Math.max(1, parseInt(url.searchParams.get('page') || '1', 10) || 1);
  const rawLimit = parseInt(url.searchParams.get('limit') || String(defaultLimit), 10);
  const limit = Number.isFinite(rawLimit) ? Math.max(1, Math.min(maxLimit, rawLimit)) : defaultLimit;
  const q = (url.searchParams.get('q') || '').trim().slice(0, 80);
  return { page, limit, q };
}

// ---- CSV ----
function csvCell(v) {
  let s = String(v ?? '');
  if (/^[=+\-@\t\r]/.test(s)) s = "'" + s; // block spreadsheet formula injection
  return /[",\n\r]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
}
const toCsv = (headers, rows) =>
  '﻿' + [headers.join(','), ...rows.map(r => r.map(csvCell).join(','))].join('\r\n') + '\r\n';
function sendCsv(res, filename, text) {
  const safe = filename.replace(/[^0-9A-Za-z_.-]/g, '_');
  res.writeHead(200, {
    'content-type': 'text/csv; charset=utf-8',
    'content-disposition': `attachment; filename="${safe}"`,
    ...SECURITY_HEADERS,
  });
  res.end(text);
}
const hms = (sec) => {
  sec = Math.round(sec || 0);
  const p = (n) => String(n).padStart(2, '0');
  return `${p(Math.floor(sec / 3600))}:${p(Math.floor(sec % 3600 / 60))}:${p(sec % 60)}`;
};

// ---- Static files ----
async function serveStatic(res, urlPath) {
  if (urlPath === '/favicon.ico') {
    res.writeHead(204, { 'cache-control': 'public, max-age=86400', ...SECURITY_HEADERS });
    res.end();
    return;
  }
  const rel = urlPath === '/' ? '/index.html' : urlPath;
  if (rel.includes('\0')) return send(res, 400, { error: FRIENDLY.INVALID_BODY });
  const full = normalize(join(PUBLIC_DIR, rel));
  if (!full.startsWith(PUBLIC_DIR + sep)) return send(res, 403, { error: FRIENDLY.FORBIDDEN_ADMIN });
  try {
    const data = await readFile(full);
    res.writeHead(200, {
      'content-type': MIME[extname(full)] || 'application/octet-stream',
      // Fonts never change in place; app files are revalidated on every load.
      'cache-control': extname(full) === '.woff2' ? 'public, max-age=604800' : 'no-cache',
      ...SECURITY_HEADERS,
    });
    res.end(data);
  } catch {
    send(res, 404, { error: FRIENDLY.NOT_FOUND });
  }
}

function withAgentState(rows) {
  const states = new Map(agentStates(offlineThresholdMin()).map(s => [s.id, s]));
  return rows.map(r => ({ ...r, agent: states.get(r.employee.id) || { state: 'none' } }));
}

const handler = async (req, res) => {
  try {
    const url = new URL(req.url, 'http://localhost');
    const path = url.pathname;
    const method = req.method || 'GET';

    if (path === '/api/health') return send(res, 200, { ok: true });

    // ---------- HRIS attendance events (signed) ----------
    if (path === '/api/integration/hris/attendance' && method === 'POST') {
      if (!HRIS_SECRET) return send(res, 503, { error: 'HRIS integration is not configured' });
      const raw = await readRaw(req, 16 * 1024);
      if (!verifyHrisSignature(req, raw, url)) return send(res, 401, { error: 'invalid signature' });
      const b = parseJsonObject(raw);
      const event = b.event;
      if (event !== 'check_in' && event !== 'check_out') throw bad('event must be check_in or check_out');
      const u = b.user || {};
      if (!Number.isInteger(u.id) || u.id <= 0) throw bad('user.id required');
      const email = optStr(u.email, 120, 'user.email');
      const name = optStr(u.name, 100, 'user.name');
      const at = eventInstant(b.at);
      const code = b.device_code == null ? null : String(b.device_code).trim().toUpperCase();
      if (code && !/^[A-Z0-9]{4,16}$/.test(code)) throw bad('device_code format');
      const branchCode = b.branch_code == null ? null : String(b.branch_code).trim().toUpperCase();
      if (branchCode && !/^[A-Z0-9_-]{1,24}$/.test(branchCode)) throw bad('branch_code format');

      if (event === 'check_out') {
        const existing = findEmployeeForHrisUser({ id: u.id, email });
        const ended = existing ? endEmployeeDeviceSessions(existing.id, at) : 0;
        return send(res, 200, { ok: true, ended });
      }
      const device = code ? getDeviceByCode(code) : (branchCode ? getDefaultDeviceByBranch(branchCode) : null);
      if (!code && !branchCode) return send(res, 200, { ok: true, ignored: 'no_device' });
      if (!device) return send(res, 200, { ok: true, ignored: code ? 'unknown_device' : 'no_branch_device' });
      const emp = employeeForHrisUser({ id: u.id, email, name });
      if (!emp.active) return send(res, 200, { ok: true, ignored: 'employee_inactive' });
      const { changed } = startDeviceSession(device.id, emp.id, at);
      return send(res, 200, {
        ok: true,
        changed,
        employee_id: emp.id,
        device: device.label,
        device_code: device.code,
        fallback: !code && Boolean(branchCode),
      });
    }

    // ---------- HRIS master sync (branches -> default shared PC, users -> employees) ----------
    if (path === '/api/integration/hris/sync' && method === 'POST') {
      if (!HRIS_SECRET) return send(res, 503, { error: 'HRIS integration is not configured' });
      const raw = await readRaw(req, 512 * 1024);
      if (!verifyHrisSignature(req, raw, url)) return send(res, 401, { error: 'invalid signature' });
      const b = parseJsonObject(raw);
      const branches = Array.isArray(b.branches) ? b.branches : [];
      const users = Array.isArray(b.users) ? b.users : [];

      let branchesSynced = 0;
      for (const br of branches) {
        if (!br || typeof br !== 'object') continue;
        const code = optStr(br.code, 24, 'branch.code');
        const name = optStr(br.name, 100, 'branch.name');
        if (!code || !name) continue;
        syncHrisBranch({
          code,
          name,
          active: br.active !== false,
          kiosk_url: br.kiosk_url ? validKioskUrl(br.kiosk_url) : null,
        });
        branchesSynced += 1;
      }

      let usersSynced = 0;
      for (const u of users) {
        if (!u || typeof u !== 'object' || !Number.isInteger(u.id) || u.id <= 0) continue;
        const email = optStr(u.email, 120, 'user.email');
        const name = optStr(u.name, 100, 'user.name') || email || `Karyawan HRIS ${u.id}`;
        const dept = optStr(u.department, 80, 'user.department');
        const pos = optStr(u.position, 80, 'user.position');
        const resEmp = syncHrisUser({
          id: u.id,
          name,
          email,
          department: dept,
          position: pos,
          active: u.active !== false,
          target_hours: u.target_hours ?? 8,
        });
        if (resEmp) usersSynced += 1;
      }

      return send(res, 200, { ok: true, branches_synced: branchesSynced, users_synced: usersSynced });
    }

    const mHrisEmp = /^\/api\/integration\/hris\/employees\/(\d+)(?:\/(token))?$/.exec(path);
    if (mHrisEmp) {
      if (!HRIS_SECRET) return send(res, 503, { error: 'HRIS integration is not configured' });
      const hrisUserId = Number(mHrisEmp[1]);
      if (method === 'GET' && !mHrisEmp[2]) {
        if (!verifyHrisSignature(req, null, url)) return send(res, 401, { error: 'invalid signature' });
        const emp = getEmployeeByHrisUser(hrisUserId);
        if (!emp) return send(res, 404, { error: 'employee not found' });
        const state = agentStates(offlineThresholdMin()).find(s => s.id === emp.id) || { state: 'none' };
        return send(res, 200, { employee: { ...emp, agent: state } });
      }
      if (method === 'POST' && mHrisEmp[2] === 'token') {
        const raw = await readRaw(req, 16 * 1024);
        if (!verifyHrisSignature(req, raw, url)) return send(res, 401, { error: 'invalid signature' });
        let emp = getEmployeeByHrisUser(hrisUserId);
        if (!emp) return send(res, 404, { error: 'employee not found' });
        emp = regenerateAgentToken(emp.id);
        return send(res, 200, { employee: emp });
      }
    }

    const mHrisBranchDev = /^\/api\/integration\/hris\/branches\/([A-Za-z0-9_-]{1,24})\/devices$/.exec(path);
    if (mHrisBranchDev) {
      if (!HRIS_SECRET) return send(res, 503, { error: 'HRIS integration is not configured' });
      const branchCode = mHrisBranchDev[1].toUpperCase();
      if (method === 'GET') {
        if (!verifyHrisSignature(req, null, url)) return send(res, 401, { error: 'invalid signature' });
        const devices = listDevicesByBranch(branchCode, { includeToken: true }).map(deviceView);
        return send(res, 200, { branch_code: branchCode, devices });
      }
      if (method === 'POST') {
        const raw = await readRaw(req, 16 * 1024);
        if (!verifyHrisSignature(req, raw, url)) return send(res, 401, { error: 'invalid signature' });
        const b = parseJsonObject(raw);
        const label = optStr(b.label, 80, 'label');
        if (!label) throw bad('Nama komputer wajib diisi');
        const kioskUrl = b.kiosk_url ? validKioskUrl(b.kiosk_url) : null;
        const dev = createDevice({ label, kiosk_url: kioskUrl, branch_code: branchCode, is_default: false });
        return send(res, 201, { device: deviceView(dev) });
      }
    }

    // ---------- HRIS KPI pull (signed GET) ----------
    if (path === '/api/integration/hris/kpi' && method === 'GET') {
      if (!HRIS_SECRET) return send(res, 503, { error: 'HRIS integration is not configured' });
      if (!verifyHrisSignature(req, null, url)) return send(res, 401, { error: 'invalid signature' });
      if (!url.searchParams.get('fromDate')) throw bad('fromDate/toDate required');
      const q = rangeQuery(url);
      const states = new Map(agentStates(offlineThresholdMin()).map(s => [s.id, s]));
      const employees = allEmployeesSummary(q).map(s => {
        const st = states.get(s.employee.id);
        return {
          hris_user_id: s.employee.hris_user_id ?? null,
          email: s.employee.email,
          name: s.employee.name,
          active_seconds: s.active_seconds,
          idle_seconds: s.idle_seconds,
          keystrokes: s.keystrokes,
          mouse_moves: s.mouse_moves,
          active_days: s.active_days,
          days: s.days,
          productive_pct: s.kpi.productivePct,
          activity_pct: s.kpi.activityPct,
          score: s.kpi.score,
          productivity: s.productivity,
          top_apps: s.top_apps,
          top_websites: s.top_websites,
          agent_state: st?.state || 'none',
          last_seen: st?.last_seen || null,
        };
      });
      return send(res, 200, { range: { fromDate: q.fromDate, toDate: q.toDate }, employees });
    }

    // ---------- HRIS single employee KPI detail + timeline + shared PC sessions ----------
    if (path === '/api/integration/hris/kpi/employee' && method === 'GET') {
      if (!HRIS_SECRET) return send(res, 503, { error: 'HRIS integration is not configured' });
      if (!verifyHrisSignature(req, null, url)) return send(res, 401, { error: 'invalid signature' });
      const rawId = Number(url.searchParams.get('hris_user_id') || 0);
      const email = optStr(url.searchParams.get('email'), 120, 'email');
      if (!Number.isInteger(rawId) && !email) throw bad('hris_user_id or email required');
      const q = rangeQuery(url);
      const emp = findEmployeeForHrisUser({ id: rawId > 0 ? rawId : null, email });
      if (!emp) {
        return send(res, 200, {
          found: false,
          range: q,
          agent: { state: 'none' },
          summary: null,
          timeline: [],
          device_sessions: [],
        });
      }
      const st = agentStates(offlineThresholdMin()).find(s => s.id === emp.id) || { state: 'none' };
      const sum = employeeSummary(emp.id, q, { appLimit: 20, siteLimit: 20 });
      const timeline = employeeTimeline(emp.id, q);
      const sessions = employeeDeviceSessions(emp.id, sum?.range?.from || null, sum?.range?.to || null);
      return send(res, 200, {
        found: true,
        range: sum.range,
        agent: st,
        summary: sum,
        timeline,
        device_sessions: sessions,
      });
    }

    // ---------- HRIS app & website productivity categories sync (signed) ----------
    if (path === '/api/integration/hris/categories' && method === 'GET') {
      if (!HRIS_SECRET) return send(res, 503, { error: 'HRIS integration is not configured' });
      if (!verifyHrisSignature(req, null, url)) return send(res, 401, { error: 'invalid signature' });
      const pq = pageQuery(url, { defaultLimit: 50, maxLimit: 100 });
      const category = url.searchParams.get('category') || '';
      return send(res, 200, queryObservedApps({ q: pq.q, category, page: pq.page, limit: pq.limit }));
    }

    if (path === '/api/integration/hris/categories' && method === 'POST') {
      if (!HRIS_SECRET) return send(res, 503, { error: 'HRIS integration is not configured' });
      const raw = await readRaw(req, 8192);
      if (!verifyHrisSignature(req, raw, url)) return send(res, 401, { error: 'invalid signature' });
      const b = parseJsonObject(raw);
      try {
        const out = setCategory(b.app_name, b.category);
        writeAuditLog({ actor: 'hris_sync', actorRole: 'admin', action: 'category_update', targetType: 'app_category', targetId: out.app_name, detail: out.category });
        return send(res, 200, { ok: true, ...out });
      } catch (e) { throw bad(toFriendlyError(e.message)); }
    }

    // ---------- Agent & Portal shared helpers ----------
    const submitTimesheetFor = async (emp, req) => {
      const b = await readJson(req);
      const start = b.period_start, end = b.period_end;
      if (!isValidDate(start) || !isValidDate(end)) throw bad('Tanggal periode tidak valid.');
      if (end < start) throw bad('Tanggal "Sampai" tidak boleh sebelum tanggal "Dari".');
      if (daysBetween(start, end) > 62) throw bad('Periode terlalu panjang, maksimal 62 hari.');
      const tz = safeTz(emp.timezone);
      if (start > localDateOf(new Date(), tz)) throw bad('Periode tidak boleh dimulai di masa depan.');
      if (typeof b.note === 'string' && b.note.length > 500) throw bad('Catatan maksimal 500 karakter.');
      const note = optStr(b.note, 500, 'note');
      if (hasOverlappingTimesheet(emp.id, start, end))
        return send(res, 409, { error: FRIENDLY.OVERLAP_TIMESHEET });
      const r = dateRangeUtc(start, end, tz);
      const ts = createTimesheet(emp.id, {
        period_start: start, period_end: end, note,
        tracked_seconds: trackedSeconds(emp.id, r.from, r.to),
      });
      return send(res, 201, { ok: true, timesheet: ts });
    };

    // ---------- Portal (/me.html, HttpOnly cookie + CSRF) ----------
    if (path === '/api/portal/login' && method === 'POST') {
      const ip = clientIp(req);
      if (rateLimitedAgent(ip)) return send(res, 429, { error: FRIENDLY.RATE_LIMITED });
      const b = await readJson(req, 4096);
      const result = portalLogin({ token: b.token, ip });
      if (!result) return send(res, 401, { error: FRIENDLY.UNAUTHORIZED_PORTAL });
      writeAuditLog({ actor: result.employee.name, actorRole: 'employee', action: 'portal_login', targetType: 'employee', targetId: result.employee.id });
      return send(res, 200, {
        ok: true, csrf_token: result.csrfToken,
        employee: { name: result.employee.name, timezone: result.employee.timezone, target_hours: result.employee.target_hours ?? 8 },
      }, { 'set-cookie': sessionCookieHeader(PORTAL_COOKIE, result.sid, req) });
    }
    if (path === '/api/portal/logout' && method === 'POST') {
      const pSession = getSession(req, 'portal');
      if (pSession && !verifyCsrf(req, pSession)) return send(res, 403, { error: FRIENDLY.FORBIDDEN_CSRF });
      if (pSession) writeAuditLog({ actor: pSession.username, actorRole: 'employee', action: 'portal_logout', targetType: 'employee', targetId: pSession.employeeId });
      logout(req, 'portal');
      return send(res, 200, { ok: true }, { 'set-cookie': sessionCookieHeader(PORTAL_COOKIE, '', req, 0) });
    }
    if (path.startsWith('/api/portal/')) {
      const pSession = getSession(req, 'portal');
      if (!pSession) return send(res, 401, { error: FRIENDLY.UNAUTHORIZED_PORTAL });
      if (method === 'POST' && !verifyCsrf(req, pSession))
        return send(res, 403, { error: FRIENDLY.FORBIDDEN_CSRF });
      if (path === '/api/portal/me' && method === 'GET') {
        const q = rangeQuery(url);
        return send(res, 200, {
          csrf_token: pSession.csrfToken,
          summary: employeeSummary(pSession.employeeId, q),
          timeline: employeeTimeline(pSession.employeeId, q),
        });
      }
      if (path === '/api/portal/timesheets' && method === 'GET')
        return send(res, 200, { timesheets: listTimesheetsByEmployee(pSession.employeeId) });
      if (path === '/api/portal/timesheets' && method === 'POST')
        return await submitTimesheetFor(pSession.employee, req);
      return send(res, 404, { error: FRIENDLY.NOT_FOUND });
    }

    // ---------- Agent API (HrgTracker.exe Bearer token + rate limit on invalid attempts) ----------
    if (path.startsWith('/api/agent/')) {
      const ip = clientIp(req);
      if (rateLimitedAgent(ip)) return send(res, 429, { error: FRIENDLY.RATE_LIMITED });
      const who = authAgent(req);
      if (!who) {
        noteAgentFailure(ip);
        return send(res, 401, { error: FRIENDLY.UNAUTHORIZED_PORTAL });
      }

      if (who.device) {
        const device = who.device;
        if (path === '/api/agent/heartbeat' && method === 'POST') {
          const b = await readJson(req);
          const hb = {
            hostname: typeof b.hostname === 'string' ? b.hostname.slice(0, 64) : null,
            agent_version: typeof b.agent_version === 'string' ? b.agent_version.slice(0, 32) : null,
            paused: b.paused === true,
          };
          recordDeviceHeartbeat(device.id, hb);
          const session = currentDeviceSession(device.id);
          const current = session && session.active ? session : null;
          if (current) recordHeartbeat(current.employee_id, hb);
          return send(res, 200, {
            ok: true, mode: 'device',
            employee: current ? current.name : null,
            employee_id: current ? current.employee_id : null,
            target_hours: current ? current.target_hours : null,
            device: { code: device.code, label: device.label },
            kiosk_url: kioskOpenUrl(device),
          });
        }
        if (path === '/api/agent/activity' && method === 'POST') {
          const b = await readJson(req);
          const iv = validateInterval(b);
          // Shared PC: only recent intervals (offline catch-up of up to 7 days) are attributed,
          // so the device token cannot rewrite colleagues' older sessions.
          if (Date.parse(iv.started_at) < Date.now() - 7 * 86400 * 1000) return send(res, 200, { ok: true, dropped: 'too_old' });
          const empId = deviceEmployeeForInterval(device.id, iv.started_at, iv.ended_at);
          // Nobody checked in on this computer at that time: nothing is stored.
          if (!empId) return send(res, 200, { ok: true, dropped: 'no_session' });
          const { id, duplicate } = recordInterval(empId, iv);
          return send(res, duplicate ? 200 : 201, { ok: true, duplicate, interval_id: duplicate ? null : id });
        }
        return send(res, 403, { error: 'Fitur ini hanya untuk token pribadi karyawan.' });
      }

      const emp = who.employee;

      if (path === '/api/agent/heartbeat' && method === 'POST') {
        const b = await readJson(req);
        recordHeartbeat(emp.id, {
          hostname: typeof b.hostname === 'string' ? b.hostname.slice(0, 64) : null,
          agent_version: typeof b.agent_version === 'string' ? b.agent_version.slice(0, 32) : null,
          paused: b.paused === true,
        });
        return send(res, 200, { ok: true, mode: 'employee', employee: emp.name, employee_id: emp.id, target_hours: emp.target_hours ?? 8 });
      }

      if (path === '/api/agent/activity' && method === 'POST') {
        const b = await readJson(req);
        const iv = validateInterval(b);
        const { id, duplicate } = recordInterval(emp.id, iv);
        recordHeartbeat(emp.id, {
          hostname: iv.hostname,
          agent_version: typeof b.agent_version === 'string' ? b.agent_version.slice(0, 32) : null,
          paused: b.paused === true,
        });
        // Duplicates are acknowledged with 200 so the agent drops them from its queue.
        return send(res, duplicate ? 200 : 201, { ok: true, duplicate, interval_id: duplicate ? null : id });
      }

      // Self-view: an employee sees ONLY their own data.
      if (path === '/api/agent/me' && method === 'GET') {
        const q = rangeQuery(url);
        return send(res, 200, {
          summary: employeeSummary(emp.id, q),
          timeline: employeeTimeline(emp.id, q),
        });
      }

      if (path === '/api/agent/timesheets' && method === 'POST')
        return await submitTimesheetFor(emp, req);

      if (path === '/api/agent/timesheets' && method === 'GET')
        return send(res, 200, { timesheets: listTimesheetsByEmployee(emp.id) });

      return send(res, 404, { error: FRIENDLY.NOT_FOUND });
    }

    // ---------- Dashboard auth (HttpOnly cookie + CSRF) ----------
    if (path === '/api/login' && method === 'POST') {
      const ip = clientIp(req);
      const b = await readJson(req, 4096);
      const username = typeof b.username === 'string' ? b.username.trim() : '';
      if (rateLimited(ip, username)) return send(res, 429, { error: FRIENDLY.RATE_LIMITED });
      const result = login({ username, password: typeof b.password === 'string' ? b.password : '', ip });
      if (!result) {
        writeAuditLog({ actor: username || 'admin', actorRole: 'anonymous', action: 'login_failed', targetType: 'dashboard' });
        return send(res, 401, { error: FRIENDLY.BAD_LOGIN });
      }
      writeAuditLog({ actor: result.username, actorRole: result.role, action: 'login_success', targetType: 'dashboard' });
      return send(res, 200, {
        ok: true, role: result.role, username: result.username,
        csrf_token: result.csrfToken, default_password: isUsingDefaultAdminPassword(),
      }, { 'set-cookie': sessionCookieHeader(DASHBOARD_COOKIE, result.sid, req) });
    }

    if (path === '/api/logout' && method === 'POST') {
      const session = getSession(req, 'dashboard');
      if (session && !verifyCsrf(req, session)) return send(res, 403, { error: FRIENDLY.FORBIDDEN_CSRF });
      if (session) writeAuditLog({ actor: session.username, actorRole: session.role, action: 'logout', targetType: 'dashboard' });
      logout(req, 'dashboard');
      return send(res, 200, { ok: true }, { 'set-cookie': sessionCookieHeader(DASHBOARD_COOKIE, '', req, 0) });
    }

    // ---------- Admin API (admin or manager cookie session + CSRF on mutations) ----------
    if (path.startsWith('/api/admin/')) {
      const session = hasRole(req, ['admin', 'manager']);
      if (!session) return send(res, 401, { error: FRIENDLY.UNAUTHORIZED_DASHBOARD });
      if (method !== 'GET' && method !== 'HEAD' && !verifyCsrf(req, session))
        return send(res, 403, { error: FRIENDLY.FORBIDDEN_CSRF });
      const isAdmin = session.role === 'admin';
      const adminOnly =
        (path.startsWith('/api/admin/employees') && method !== 'GET') ||
        (path === '/api/admin/categories' && method === 'POST') ||
        (path === '/api/admin/settings' && method === 'POST') ||
        (path.startsWith('/api/admin/devices') && method !== 'GET') ||
        path === '/api/admin/audit-logs' ||
        path.startsWith('/api/admin/users');
      if (adminOnly && !isAdmin) return send(res, 403, { error: FRIENDLY.FORBIDDEN_ADMIN });

      if (path === '/api/admin/me' && method === 'GET')
        return send(res, 200, { role: session.role, username: session.username, csrf_token: session.csrfToken, default_password: isAdmin && isUsingDefaultAdminPassword() });

      if (path === '/api/admin/audit-logs' && method === 'GET')
        return send(res, 200, { logs: listAuditLogs(100) });

      // ---- Users ----
      if (path === '/api/admin/users' && method === 'GET')
        return send(res, 200, { users: listUsers() });
      if (path === '/api/admin/users' && method === 'POST') {
        const b = await readJson(req, 4096);
        const username = typeof b.username === 'string' ? b.username.trim() : '';
        if (!USERNAME_RE.test(username)) throw bad('Username harus 3–32 karakter (huruf, angka, titik, _, atau -).');
        if (typeof b.password !== 'string' || b.password.length < 8 || b.password.length > 128)
          throw bad('Kata sandi minimal 8 karakter.');
        const role = b.role === 'admin' ? 'admin' : 'manager';
        try {
          const created = createUser({ username, password_hash: hashPassword(b.password), role });
          writeAuditLog({ actor: session.username, actorRole: session.role, action: 'user_create', targetType: 'user', targetId: created.id, detail: `${created.username} (${created.role})` });
          return send(res, 201, { user: created });
        } catch (e) {
          if (/UNIQUE/.test(String(e))) throw bad('Username ini sudah dipakai. Pilih username lain.');
          throw e;
        }
      }
      const mUser = /^\/api\/admin\/users\/(\d+)$/.exec(path);
      if (mUser && method === 'DELETE') {
        const id = Number(mUser[1]);
        if (session.userId === id) throw bad('Akun yang sedang Anda pakai tidak bisa dihapus.');
        const ok = deleteUser(id);
        purgeUserSessions(id);
        if (ok) writeAuditLog({ actor: session.username, actorRole: session.role, action: 'user_delete', targetType: 'user', targetId: id });
        return send(res, 200, { ok });
      }

      // ---- KPI & employees (server pagination + search) ----
      if (path === '/api/admin/kpi' && method === 'GET') {
        const q = rangeQuery(url);
        const pq = pageQuery(url, { defaultLimit: 20, maxLimit: 100 });
        const sort = url.searchParams.get('sort') || 'score_asc';
        const qLow = pq.q.toLowerCase();
        let all = withAgentState(allEmployeesSummary(q));
        if (qLow) {
          all = all.filter(r =>
            String(r.employee.name || '').toLowerCase().includes(qLow) ||
            String(r.employee.department || '').toLowerCase().includes(qLow) ||
            String(r.employee.position || '').toLowerCase().includes(qLow));
        }
        if (sort === 'score_desc') all.sort((a, b) => b.kpi.score - a.kpi.score);
        else if (sort === 'name_asc') all.sort((a, b) => a.employee.name.localeCompare(b.employee.name, 'id'));
        else all.sort((a, b) => a.kpi.score - b.kpi.score);
        const pagination = paginationMeta(all.length, pq.page, pq.limit);
        const rows = all.slice((pagination.page - 1) * pagination.limit, pagination.page * pagination.limit);
        return send(res, 200, {
          ...q, threshold_min: offlineThresholdMin(),
          employees: rows, pagination,
        });
      }

      if (path === '/api/admin/employees' && method === 'GET') {
        const pq = pageQuery(url, { defaultLimit: 50, maxLimit: 100 });
        const active = url.searchParams.get('active') || 'all';
        const { rows, pagination } = queryEmployees({ includeToken: isAdmin, q: pq.q, active, page: pq.page, limit: pq.limit });
        return send(res, 200, { employees: rows, pagination });
      }

      if (path === '/api/admin/employees' && method === 'POST') {
        const b = await readJson(req, 8192);
        const name = optStr(b.name, 100, 'name');
        if (!name) throw bad('Nama lengkap karyawan wajib diisi.');
        const email = optStr(b.email, 120, 'email');
        if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) throw bad('Alamat email belum lengkap. Contoh: budi@perusahaan.co.id.');
        const timezone = b.timezone == null || b.timezone === '' ? 'Asia/Jakarta' : b.timezone;
        if (!isValidTimeZone(timezone)) throw bad('Pilih zona waktu kerja yang tersedia (WIB, WITA, WIT, atau UTC).');
        const target = b.target_hours == null || b.target_hours === '' ? 8 : Number(b.target_hours);
        if (!Number.isFinite(target) || target < 1 || target > 24) throw bad('Target jam kerja per hari harus antara 1 sampai 24 jam.');
        try {
          const emp = createEmployee({
            name, email, timezone, target_hours: target,
            department: optStr(b.department, 100, 'department'),
            position: optStr(b.position, 100, 'position'),
          });
          writeAuditLog({ actor: session.username, actorRole: session.role, action: 'employee_create', targetType: 'employee', targetId: emp.id, detail: emp.name });
          return send(res, 201, { employee: emp }); // includes agent_token (admin only route)
        } catch (e) {
          if (/UNIQUE/.test(String(e))) throw bad('Alamat email ini sudah dipakai karyawan lain.');
          throw e;
        }
      }

      const mActive = /^\/api\/admin\/employees\/(\d+)\/active$/.exec(path);
      if (mActive && method === 'POST') {
        const b = await readJson(req, 1024);
        if (!getEmployee(Number(mActive[1]))) return send(res, 404, { error: FRIENDLY.NOT_FOUND });
        const updated = setEmployeeActive(Number(mActive[1]), b.active === true);
        writeAuditLog({ actor: session.username, actorRole: session.role, action: 'employee_active_change', targetType: 'employee', targetId: updated.id, detail: updated.active ? 'active' : 'inactive' });
        return send(res, 200, { employee: updated });
      }

      const mRegen = /^\/api\/admin\/employees\/(\d+)\/regenerate-token$/.exec(path);
      if (mRegen && method === 'POST') {
        if (!getEmployee(Number(mRegen[1]))) return send(res, 404, { error: FRIENDLY.NOT_FOUND });
        const updated = regenerateAgentToken(Number(mRegen[1]));
        writeAuditLog({ actor: session.username, actorRole: session.role, action: 'employee_token_rotate', targetType: 'employee', targetId: updated.id, detail: updated.name });
        return send(res, 200, { employee: updated });
      }

      // ---- Shared computers ----
      if (path === '/api/admin/devices' && method === 'GET') {
        const pq = pageQuery(url, { defaultLimit: 20, maxLimit: 100 });
        const active = url.searchParams.get('active') || 'all';
        const { rows, pagination } = queryDevices({ includeToken: isAdmin, q: pq.q, active, page: pq.page, limit: pq.limit });
        return send(res, 200, { devices: rows.map(deviceView), hris_integration: Boolean(HRIS_SECRET), pagination });
      }
      if (path === '/api/admin/devices' && method === 'POST') {
        const b = await readJson(req, 4096);
        const label = optStr(b.label, 80, 'label');
        if (!label) throw bad('Nama komputer bersama wajib diisi.');
        const branchCode = optStr(b.branch_code, 24, 'branch_code');
        const dev = deviceView(createDevice({ label, kiosk_url: validKioskUrl(b.kiosk_url), branch_code: branchCode }));
        writeAuditLog({ actor: session.username, actorRole: session.role, action: 'device_create', targetType: 'device', targetId: dev.id, detail: dev.label });
        return send(res, 201, { device: dev });
      }
      const mDev = /^\/api\/admin\/devices\/(\d+)(?:\/(active|regenerate-token|release))?$/.exec(path);
      if (mDev && method === 'POST') {
        const id = Number(mDev[1]);
        if (!getDevice(id)) return send(res, 404, { error: FRIENDLY.NOT_FOUND });
        const b = await readJson(req, 4096);
        if (mDev[2] === 'active') {
          const dev = deviceView(setDeviceActive(id, b.active === true));
          writeAuditLog({ actor: session.username, actorRole: session.role, action: 'device_active_change', targetType: 'device', targetId: id, detail: dev.active ? 'active' : 'inactive' });
          return send(res, 200, { device: dev });
        }
        if (mDev[2] === 'regenerate-token') {
          const dev = deviceView(regenerateDeviceToken(id));
          writeAuditLog({ actor: session.username, actorRole: session.role, action: 'device_token_rotate', targetType: 'device', targetId: id, detail: dev.label });
          return send(res, 200, { device: dev });
        }
        if (mDev[2] === 'release') {
          endDeviceSession(id, new Date().toISOString());
          writeAuditLog({ actor: session.username, actorRole: session.role, action: 'device_release', targetType: 'device', targetId: id });
          return send(res, 200, { device: deviceView(getDevice(id, { includeToken: true })) });
        }
        const label = optStr(b.label, 80, 'label');
        if (!label) throw bad('Nama komputer bersama wajib diisi.');
        const dev = deviceView(updateDevice(id, { label, kiosk_url: validKioskUrl(b.kiosk_url) }));
        writeAuditLog({ actor: session.username, actorRole: session.role, action: 'device_update', targetType: 'device', targetId: id, detail: dev.label });
        return send(res, 200, { device: dev });
      }

      const mTimeline = /^\/api\/admin\/employees\/(\d+)\/timeline$/.exec(path);
      if (mTimeline && method === 'GET') {
        const id = Number(mTimeline[1]);
        if (!getEmployee(id)) return send(res, 404, { error: FRIENDLY.NOT_FOUND });
        const q = rangeQuery(url);
        return send(res, 200, { summary: employeeSummary(id, q), timeline: employeeTimeline(id, q) });
      }

      // ---- Export ----
      if (path === '/api/admin/export/kpi.csv' && method === 'GET') {
        const q = rangeQuery(url);
        const rows = allEmployeesSummary(q).map(s => [
          s.employee.name, s.employee.department || '', s.employee.position || '', s.employee.timezone,
          hms(s.working_seconds), hms(s.active_seconds), hms(s.idle_seconds), s.days,
          s.kpi.activityPct, s.kpi.productivePct, s.keystrokes, s.mouse_moves,
          Math.round(s.productivity.productive / 60), Math.round(s.productivity.neutral / 60),
          Math.round(s.productivity.unproductive / 60), s.kpi.score,
        ]);
        const csv = toCsv(
          ['Nama', 'Departemen', 'Posisi', 'Timezone', 'Working Time', 'Active', 'Idle', 'Hari kerja',
           'Activity %', 'Produktif %', 'Keystrokes', 'Mouse Moves',
           'Produktif (m)', 'Netral (m)', 'Non-produktif (m)', 'KPI'], rows);
        const label = q.fromDate ? `${q.fromDate}_${q.toDate}` : 'all';
        return sendCsv(res, `kpi_${label}.csv`, csv);
      }

      if (path === '/api/admin/report' && method === 'GET') {
        const html = buildKpiReport(rangeQuery(url));
        res.writeHead(200, { 'content-type': 'text/html; charset=utf-8', ...SECURITY_HEADERS });
        return res.end(html);
      }

      // ---- Alerts & settings ----
      if (path === '/api/admin/alerts' && method === 'GET') {
        const thr = offlineThresholdMin();
        return send(res, 200, {
          threshold_min: thr,
          webhook_configured: !!getSetting('alert_webhook_url', ''),
          offline: offlineAgents(thr),
          recent: recentAlerts(20),
        });
      }

      if (path === '/api/admin/settings' && method === 'POST') {
        const b = await readJson(req, 4096);
        if (b.offline_threshold_min != null) {
          const n = Number(b.offline_threshold_min);
          if (!Number.isInteger(n) || n < 1 || n > 1440) throw bad('Batas offline harus diisi antara 1 sampai 1.440 menit.');
          setSetting('offline_threshold_min', n);
          writeAuditLog({ actor: session.username, actorRole: session.role, action: 'settings_update', targetType: 'setting', targetId: 'offline_threshold_min', detail: String(n) });
        }
        if (b.alert_webhook_url != null) {
          const u = String(b.alert_webhook_url).trim();
          if (u && !(await isSafeWebhookUrl(u)))
            throw bad('Alamat webhook harus berupa tautan internet publik yang valid (https://...), bukan alamat jaringan lokal.');
          setSetting('alert_webhook_url', u); // '' clears it
          writeAuditLog({ actor: session.username, actorRole: session.role, action: 'settings_update', targetType: 'setting', targetId: 'alert_webhook_url', detail: u ? 'configured' : 'cleared' });
        }
        return send(res, 200, { ok: true });
      }

      // ---- Timesheets ----
      if (path === '/api/admin/timesheets' && method === 'GET') {
        const status = url.searchParams.get('status') || '';
        if (status && !['submitted', 'approved', 'rejected'].includes(status))
          throw bad(toFriendlyError('invalid status'));
        const pq = pageQuery(url, { defaultLimit: 20, maxLimit: 100 });
        const { rows, pagination } = queryTimesheets({ status, q: pq.q, page: pq.page, limit: pq.limit });
        return send(res, 200, { pending: pendingTimesheetCount(), timesheets: rows, pagination });
      }

      const mReview = /^\/api\/admin\/timesheets\/(\d+)\/review$/.exec(path);
      if (mReview && method === 'POST') {
        const b = await readJson(req, 4096);
        try {
          const ts = reviewTimesheet(Number(mReview[1]), b.decision, optStr(b.note, 500, 'note'));
          writeAuditLog({ actor: session.username, actorRole: session.role, action: `timesheet_${ts.status}`, targetType: 'timesheet', targetId: ts.id });
          return send(res, 200, { ok: true, timesheet: ts });
        } catch (e) {
          if (e instanceof HttpError) throw e;
          throw bad(toFriendlyError(e.message));
        }
      }

      // ---- Categories ----
      if (path === '/api/admin/categories' && method === 'GET') {
        const pq = pageQuery(url, { defaultLimit: 20, maxLimit: 100 });
        const category = url.searchParams.get('category') || '';
        const { rows, pagination } = queryObservedApps({ q: pq.q, category, page: pq.page, limit: pq.limit });
        return send(res, 200, { categories: listCategories(), observed: rows, pagination });
      }

      if (path === '/api/admin/categories' && method === 'POST') {
        const b = await readJson(req, 4096);
        try {
          const out = setCategory(b.app_name, b.category);
          writeAuditLog({ actor: session.username, actorRole: session.role, action: 'category_update', targetType: 'app_category', targetId: out.app_name, detail: out.category });
          return send(res, 200, { ok: true, ...out });
        } catch (e) { throw bad(toFriendlyError(e.message)); }
      }

      return send(res, 404, { error: FRIENDLY.NOT_FOUND });
    }

    if (path.startsWith('/api/')) return send(res, 404, { error: FRIENDLY.NOT_FOUND });

    // ---------- Static dashboard ----------
    if (method === 'GET' || method === 'HEAD') return serveStatic(res, path);
    return send(res, 405, { error: FRIENDLY.METHOD_NOT_ALLOWED });
  } catch (err) {
    if (err instanceof HttpError) return send(res, err.status, { error: toFriendlyError(err.message) });
    const reference_code = makeReferenceCode();
    console.error(`[${reference_code}] Unhandled error:`, err);
    if (!res.headersSent) return send(res, 500, { error: FRIENDLY.SERVER_ERROR, reference_code });
    res.end();
  }
};

// HTTPS when TLS_CERT + TLS_KEY are provided, otherwise HTTP (put behind a
// TLS-terminating reverse proxy such as nginx/Caddy in production).
const TLS_CERT = process.env.TLS_CERT, TLS_KEY = process.env.TLS_KEY;
const server = TLS_CERT && TLS_KEY
  ? https.createServer({ cert: readFileSync(TLS_CERT), key: readFileSync(TLS_KEY) }, handler)
  : http.createServer(handler);
const scheme = TLS_CERT && TLS_KEY ? 'https' : 'http';

server.listen(PORT, () => {
  console.log(`hrghrd server on ${scheme}://localhost:${PORT}`);
  if (isUsingDefaultAdminPassword())
    console.log('WARNING: ADMIN_PASSWORD is "admin123". Set ADMIN_PASSWORD_HASH (or a strong ADMIN_PASSWORD) before going live.');
  if (!process.env.ADMIN_PASSWORD && !process.env.ADMIN_PASSWORD_HASH)
    console.log('NOTICE: no ADMIN_PASSWORD/ADMIN_PASSWORD_HASH set, so the built-in admin login is disabled (dashboard users still work).');
  startAlertMonitor(() => new Map(listEmployees().map(e => [e.id, e.name])));
});

// Graceful shutdown (docker stop / systemd): finish in-flight requests, close DB.
for (const sig of ['SIGTERM', 'SIGINT']) {
  process.on(sig, () => {
    server.close(() => { try { db.close(); } catch {} process.exit(0); });
    setTimeout(() => process.exit(0), 5000).unref();
  });
}
