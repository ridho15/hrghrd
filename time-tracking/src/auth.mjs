// Auth: scrypt-hashed passwords, persistent SQLite sessions via HttpOnly cookies,
// CSRF verification, login & agent brute-force rate limiting.
import { randomBytes, scryptSync, timingSafeEqual } from 'node:crypto';
import {
  getEmployee, getEmployeeByToken, getDeviceByToken, getUserByUsername, getUserById,
  createSessionRecord, getSessionRecord, deleteSessionRecord, deleteSessionsByUser, pruneExpiredSessions,
} from './db.mjs';

// No built-in default: the env-password login only works when ADMIN_PASSWORD or
// ADMIN_PASSWORD_HASH is set, and the well-known 'admin123' is refused in production.
const RAW_ADMIN_PASSWORD = process.env.ADMIN_PASSWORD || '';
const ADMIN_PASSWORD = process.env.NODE_ENV === 'production' && RAW_ADMIN_PASSWORD === 'admin123' ? '' : RAW_ADMIN_PASSWORD;
const ADMIN_PASSWORD_HASH = process.env.ADMIN_PASSWORD_HASH || '';
const BOOTSTRAP_ENABLED = (process.env.ADMIN_BOOTSTRAP || 'on').toLowerCase() !== 'off';
const TRUST_PROXY = process.env.TRUST_PROXY === '1';

export const DASHBOARD_COOKIE = 'hrg_sid';
export const PORTAL_COOKIE = 'hrg_me_sid';
const TTL_MS = 12 * 60 * 60 * 1000;
const TTL_SEC = TTL_MS / 1000;

// ---- Password hashing (scrypt) ----
export function hashPassword(password) {
  const salt = randomBytes(16);
  const key = scryptSync(String(password), salt, 64);
  return `scrypt$${salt.toString('hex')}$${key.toString('hex')}`;
}
export function verifyPassword(password, stored) {
  try {
    const [scheme, saltHex, keyHex] = String(stored).split('$');
    if (scheme !== 'scrypt') return false;
    const key = Buffer.from(keyHex, 'hex');
    const test = scryptSync(String(password), Buffer.from(saltHex, 'hex'), key.length);
    return key.length === test.length && timingSafeEqual(key, test);
  } catch { return false; }
}
const DUMMY_HASH = hashPassword(randomBytes(8).toString('hex'));

function plainEqual(a, b) {
  const ab = Buffer.from(String(a)), bb = Buffer.from(String(b));
  return ab.length === bb.length && timingSafeEqual(ab, bb);
}

export function isUsingDefaultAdminPassword() {
  return BOOTSTRAP_ENABLED && !ADMIN_PASSWORD_HASH && ADMIN_PASSWORD === 'admin123';
}

export const USERNAME_RE = /^[A-Za-z0-9._-]{3,32}$/;

// ---- Client IP ----
export function clientIp(req) {
  if (TRUST_PROXY) {
    // The right-most hop is the address our own reverse proxy saw; earlier entries are client-supplied.
    const hops = String(req.headers['x-forwarded-for'] || '').split(',').map(s => s.trim()).filter(Boolean);
    const fwd = hops.length ? hops[hops.length - 1] : '';
    if (fwd) return fwd;
  }
  return req.socket?.remoteAddress || 'unknown';
}

// ---- Cookies & CSRF ----
export function parseCookies(req) {
  const out = new Map();
  const raw = req.headers['cookie'];
  if (!raw) return out;
  for (const part of String(raw).split(';')) {
    const idx = part.indexOf('=');
    if (idx <= 0) continue;
    const k = part.slice(0, idx).trim();
    const v = part.slice(idx + 1).trim();
    try { out.set(k, decodeURIComponent(v)); } catch { out.set(k, v); }
  }
  return out;
}

export function isSecureRequest(req) {
  if (req.socket?.encrypted) return true;
  if (TRUST_PROXY) {
    const proto = String(req.headers['x-forwarded-proto'] || '').split(',')[0].trim().toLowerCase();
    if (proto === 'https') return true;
  }
  return false;
}

export function sessionCookieHeader(name, value, req, maxAge = TTL_SEC) {
  const parts = [`${name}=${encodeURIComponent(value)}`, 'Path=/', 'HttpOnly', 'SameSite=Lax'];
  if (maxAge != null) parts.push(`Max-Age=${maxAge}`);
  if (isSecureRequest(req)) parts.push('Secure');
  return parts.join('; ');
}

export function verifyCsrf(req, session) {
  if (!session || !session.csrfToken) return false;
  const hdr = String(req.headers['x-csrf-token'] || '');
  const expected = String(session.csrfToken);
  if (!hdr || hdr.length !== expected.length) return false;
  let tokenMatch = false;
  try {
    tokenMatch = timingSafeEqual(Buffer.from(hdr), Buffer.from(expected));
  } catch { return false; }
  if (!tokenMatch) return false;

  const origin = req.headers['origin'];
  const host = req.headers['host'];
  if (origin && host) {
    try {
      if (new URL(origin).host !== host) return false;
    } catch { return false; }
  }
  return true;
}

// ---- Rate limiting (login + agent/portal token failures) ----
// Failures are never reset by a successful login so valid credentials cannot bypass brute-force checks.
const attempts = new Map();
const WINDOW_MS = 10 * 60 * 1000;
const LIMITS = { ip: 30, user: 10, agent: 20 };

function pruneAttempts(now) {
  if (attempts.size < 5000) return;
  for (const [k, v] of attempts) if (now - v.first > WINDOW_MS) attempts.delete(k);
}
function checkLimit(keys) {
  const now = Date.now();
  pruneAttempts(now);
  return keys.some(([kind, key]) => {
    const a = attempts.get(key);
    return Boolean(a && now - a.first <= WINDOW_MS && a.count >= LIMITS[kind]);
  });
}
function recordFailure(keys) {
  const now = Date.now();
  for (const [, key] of keys) {
    const a = attempts.get(key);
    if (!a || now - a.first > WINDOW_MS) attempts.set(key, { count: 1, first: now });
    else a.count++;
  }
}

function loginKeys(ip, username) {
  return [['ip', `ip:${ip}`], ['user', `user:${(username || '#bootstrap-admin').toLowerCase()}`]];
}
export function rateLimited(ip, username) {
  return checkLimit(loginKeys(ip, username));
}
export function rateLimitedAgent(ip) {
  return checkLimit([['agent', `agent:${ip}`]]);
}
export function noteAgentFailure(ip) {
  recordFailure([['agent', `agent:${ip}`]]);
}

// ---- Login & Persistent Sessions ----
function maybePruneSessions() {
  if (Math.random() < 0.05) pruneExpiredSessions(new Date().toISOString());
}

export function login({ username, password, ip }) {
  let identity = null;
  const name = typeof username === 'string' ? username.trim() : '';
  if (name) {
    const user = getUserByUsername(name);
    const ok = verifyPassword(password, user ? user.password_hash : DUMMY_HASH);
    if (user && ok) identity = { userId: user.id, role: user.role, username: user.username };
  } else if (BOOTSTRAP_ENABLED && (ADMIN_PASSWORD_HASH || ADMIN_PASSWORD)) {
    const ok = ADMIN_PASSWORD_HASH ? verifyPassword(password, ADMIN_PASSWORD_HASH)
                                   : plainEqual(password, ADMIN_PASSWORD);
    if (ok) identity = { userId: null, role: 'admin', username: 'admin' };
  }
  if (!identity) {
    recordFailure(loginKeys(ip, name));
    return null;
  }
  maybePruneSessions();
  const sid = randomBytes(24).toString('hex');
  const csrfToken = randomBytes(24).toString('hex');
  const expiresAt = new Date(Date.now() + TTL_MS).toISOString();
  createSessionRecord({
    id: sid, kind: 'dashboard', userId: identity.userId,
    role: identity.role, username: identity.username, csrfToken, expiresAt,
  });
  return { sid, csrfToken, role: identity.role, username: identity.username };
}

export function portalLogin({ token, ip }) {
  const emp = getEmployeeByToken(String(token || '').trim());
  if (!emp) {
    noteAgentFailure(ip);
    return null;
  }
  maybePruneSessions();
  const sid = randomBytes(24).toString('hex');
  const csrfToken = randomBytes(24).toString('hex');
  const expiresAt = new Date(Date.now() + TTL_MS).toISOString();
  createSessionRecord({
    id: sid, kind: 'portal', employeeId: emp.id,
    role: 'employee', username: emp.name, csrfToken, expiresAt,
  });
  return { sid, csrfToken, employee: emp };
}

// Re-reads live DB state on every call so revocations, deletions, or role changes take effect immediately.
export function getSession(req, kind = 'dashboard') {
  const sid = parseCookies(req).get(kind === 'portal' ? PORTAL_COOKIE : DASHBOARD_COOKIE);
  if (!sid) return null;
  const s = getSessionRecord(sid);
  if (!s || s.kind !== kind || Date.parse(s.expires_at) < Date.now()) {
    if (s) deleteSessionRecord(sid);
    return null;
  }
  if (kind === 'portal') {
    const emp = s.employee_id != null ? getEmployee(s.employee_id) : null;
    if (!emp || !emp.active) { deleteSessionRecord(sid); return null; }
    return { sid, employeeId: emp.id, employee: emp, role: 'employee', username: emp.name, csrfToken: s.csrf_token };
  }
  if (s.user_id != null) {
    const user = getUserById(s.user_id);
    if (!user) { deleteSessionRecord(sid); return null; }
    return { sid, userId: user.id, role: user.role, username: user.username, csrfToken: s.csrf_token };
  }
  if (!BOOTSTRAP_ENABLED) { deleteSessionRecord(sid); return null; }
  return { sid, userId: null, role: s.role, username: s.username, csrfToken: s.csrf_token };
}

export function hasRole(req, roles) {
  const s = getSession(req, 'dashboard');
  return s && roles.includes(s.role) ? s : null;
}

export function logout(req, kind = 'dashboard') {
  const sid = parseCookies(req).get(kind === 'portal' ? PORTAL_COOKIE : DASHBOARD_COOKIE);
  if (sid) deleteSessionRecord(sid);
}

export function purgeUserSessions(userId) {
  deleteSessionsByUser(userId);
}

function bearer(req) {
  const m = /^Bearer\s+(\S+)$/i.exec(req.headers['authorization'] || '');
  return m ? m[1] : null;
}

/** Agent credentials: a personal employee token, or a shared-computer device token. */
export function authAgent(req) {
  const token = bearer(req);
  const employee = getEmployeeByToken(token);
  if (employee) return { employee };
  const device = getDeviceByToken(token);
  if (device) return { device };
  return null;
}
