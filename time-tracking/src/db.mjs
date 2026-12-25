// SQLite database layer (Node's built-in node:sqlite; Node >= 22.13).
// All SQL lives in this file so a future PostgreSQL port stays contained here.
import { DatabaseSync } from 'node:sqlite';
import { randomBytes } from 'node:crypto';

const DB_PATH = process.env.DB_PATH || './hrghrd.db';
export const db = new DatabaseSync(DB_PATH);

db.exec('PRAGMA journal_mode = WAL;');
db.exec('PRAGMA foreign_keys = ON;');
db.exec('PRAGMA busy_timeout = 5000;');

db.exec(`
CREATE TABLE IF NOT EXISTS employees (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  name          TEXT NOT NULL,
  email         TEXT UNIQUE,
  department    TEXT,
  position      TEXT,
  agent_token   TEXT UNIQUE NOT NULL,
  target_hours  REAL NOT NULL DEFAULT 8,      -- expected working hours per day
  timezone      TEXT NOT NULL DEFAULT 'Asia/Jakarta',
  active        INTEGER NOT NULL DEFAULT 1,
  created_at    TEXT NOT NULL DEFAULT (datetime('now'))
);

-- Each row = one reporting interval sent by the (visible) desktop agent.
-- We store COUNTS only (keystrokes / mouse moves) and time, never key contents.
CREATE TABLE IF NOT EXISTS activity_intervals (
  id              INTEGER PRIMARY KEY AUTOINCREMENT,
  employee_id     INTEGER NOT NULL REFERENCES employees(id) ON DELETE CASCADE,
  client_id       TEXT,                       -- agent-generated id (idempotent retries)
  hostname        TEXT,
  started_at      TEXT NOT NULL,              -- normalized ISO 8601 UTC (toISOString)
  ended_at        TEXT NOT NULL,
  active_seconds  INTEGER NOT NULL DEFAULT 0,
  idle_seconds    INTEGER NOT NULL DEFAULT 0,
  keystrokes      INTEGER NOT NULL DEFAULT 0,
  mouse_moves     INTEGER NOT NULL DEFAULT 0,
  foreground_app  TEXT,
  created_at      TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_intervals_emp_time ON activity_intervals(employee_id, started_at);

-- Last heartbeat per employee, for online/offline/paused status.
CREATE TABLE IF NOT EXISTS agent_status (
  employee_id   INTEGER PRIMARY KEY REFERENCES employees(id) ON DELETE CASCADE,
  hostname      TEXT,
  agent_version TEXT,
  paused        INTEGER NOT NULL DEFAULT 0,
  last_seen     TEXT NOT NULL
);

-- Maps an application (process) name to a productivity class.
CREATE TABLE IF NOT EXISTS app_categories (
  app_name   TEXT PRIMARY KEY COLLATE NOCASE,
  category   TEXT NOT NULL DEFAULT 'neutral',
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS app_settings (
  key   TEXT PRIMARY KEY,
  value TEXT
);

-- Dashboard users: 'admin' (full) or 'manager' (read KPI + approve timesheets).
CREATE TABLE IF NOT EXISTS users (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  username      TEXT UNIQUE NOT NULL COLLATE NOCASE,
  password_hash TEXT NOT NULL,
  role          TEXT NOT NULL DEFAULT 'manager',
  created_at    TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS agent_alerts (
  id              INTEGER PRIMARY KEY AUTOINCREMENT,
  employee_id     INTEGER NOT NULL REFERENCES employees(id) ON DELETE CASCADE,
  type            TEXT NOT NULL,            -- 'offline' | 'online'
  offline_minutes INTEGER,
  at              TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_alerts_time ON agent_alerts(at DESC);

CREATE TABLE IF NOT EXISTS timesheets (
  id              INTEGER PRIMARY KEY AUTOINCREMENT,
  employee_id     INTEGER NOT NULL REFERENCES employees(id) ON DELETE CASCADE,
  period_start    TEXT NOT NULL,            -- local date YYYY-MM-DD
  period_end      TEXT NOT NULL,
  tracked_seconds INTEGER NOT NULL DEFAULT 0,
  note            TEXT,
  status          TEXT NOT NULL DEFAULT 'submitted', -- submitted|approved|rejected
  reviewer_note   TEXT,
  reviewed_at     TEXT,
  submitted_at    TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_timesheets_emp ON timesheets(employee_id, submitted_at DESC);
CREATE INDEX IF NOT EXISTS idx_timesheets_status ON timesheets(status, submitted_at DESC);

-- Shared office computers. The agent on such a PC uses the device token; the
-- employee is whoever checked in on the HRIS by scanning this computer's kiosk QR.
CREATE TABLE IF NOT EXISTS devices (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  code          TEXT UNIQUE NOT NULL,        -- public id carried in the kiosk QR (not a secret)
  label         TEXT NOT NULL,
  device_token  TEXT UNIQUE NOT NULL,        -- secret used by the agent
  kiosk_url     TEXT,                        -- HRIS kiosk QR page for this computer's branch
  hostname      TEXT,
  agent_version TEXT,
  paused        INTEGER NOT NULL DEFAULT 0,
  last_seen     TEXT,
  branch_code   TEXT,
  is_default    INTEGER NOT NULL DEFAULT 0,
  active        INTEGER NOT NULL DEFAULT 1,
  created_at    TEXT NOT NULL DEFAULT (datetime('now'))
);

-- Who used a shared computer when: opened by an HRIS check-in, closed by check-out
-- or by the next person checking in on the same computer. Times are ISO 8601 UTC.
CREATE TABLE IF NOT EXISTS device_sessions (
  id           INTEGER PRIMARY KEY AUTOINCREMENT,
  device_id    INTEGER NOT NULL REFERENCES devices(id) ON DELETE CASCADE,
  employee_id  INTEGER NOT NULL REFERENCES employees(id) ON DELETE CASCADE,
  started_at   TEXT NOT NULL,
  ended_at     TEXT,
  source       TEXT NOT NULL DEFAULT 'hris'
);
CREATE INDEX IF NOT EXISTS idx_device_sessions_dev ON device_sessions(device_id, started_at);
CREATE INDEX IF NOT EXISTS idx_device_sessions_emp ON device_sessions(employee_id, ended_at);

CREATE TABLE IF NOT EXISTS sessions (
  id          TEXT PRIMARY KEY,
  kind        TEXT NOT NULL DEFAULT 'dashboard',
  user_id     INTEGER REFERENCES users(id) ON DELETE CASCADE,
  employee_id INTEGER REFERENCES employees(id) ON DELETE CASCADE,
  role        TEXT NOT NULL,
  username    TEXT NOT NULL DEFAULT '',
  csrf_token  TEXT NOT NULL,
  expires_at  TEXT NOT NULL,
  created_at  TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_sessions_exp ON sessions(expires_at);
CREATE INDEX IF NOT EXISTS idx_sessions_user ON sessions(user_id);
CREATE INDEX IF NOT EXISTS idx_sessions_emp ON sessions(employee_id);

CREATE TABLE IF NOT EXISTS audit_logs (
  id             INTEGER PRIMARY KEY AUTOINCREMENT,
  actor          TEXT NOT NULL,
  actor_role     TEXT NOT NULL,
  action         TEXT NOT NULL,
  target_type    TEXT NOT NULL,
  target_id      TEXT,
  detail         TEXT,
  reference_code TEXT,
  created_at     TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_audit_time ON audit_logs(created_at DESC);
`);

// ---- Migrations for databases created by older versions ----
function hasColumn(table, col) {
  return db.prepare(`PRAGMA table_info(${table})`).all().some(c => c.name === col);
}
if (!hasColumn('employees', 'timezone'))
  db.exec("ALTER TABLE employees ADD COLUMN timezone TEXT NOT NULL DEFAULT 'Asia/Jakarta'");
if (!hasColumn('activity_intervals', 'client_id'))
  db.exec('ALTER TABLE activity_intervals ADD COLUMN client_id TEXT');
if (!hasColumn('activity_intervals', 'website_domain'))
  db.exec('ALTER TABLE activity_intervals ADD COLUMN website_domain TEXT');
if (!hasColumn('activity_intervals', 'app_breakdown'))
  db.exec('ALTER TABLE activity_intervals ADD COLUMN app_breakdown TEXT');
if (!hasColumn('agent_status', 'paused'))
  db.exec('ALTER TABLE agent_status ADD COLUMN paused INTEGER NOT NULL DEFAULT 0');
if (!hasColumn('employees', 'hris_user_id'))
  db.exec('ALTER TABLE employees ADD COLUMN hris_user_id INTEGER');
db.exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_employees_hris ON employees(hris_user_id) WHERE hris_user_id IS NOT NULL');
if (!hasColumn('devices', 'branch_code'))
  db.exec('ALTER TABLE devices ADD COLUMN branch_code TEXT');
if (!hasColumn('devices', 'is_default'))
  db.exec('ALTER TABLE devices ADD COLUMN is_default INTEGER NOT NULL DEFAULT 0');
db.exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_devices_branch_default ON devices(branch_code) WHERE branch_code IS NOT NULL AND is_default = 1');
// Remove duplicate intervals left by older agents, then enforce uniqueness so
// retries/replays can never double-count time.
db.exec(`
  DELETE FROM activity_intervals WHERE id NOT IN
    (SELECT MIN(id) FROM activity_intervals GROUP BY employee_id, started_at);
  CREATE UNIQUE INDEX IF NOT EXISTS uq_intervals_start ON activity_intervals(employee_id, started_at);
  CREATE UNIQUE INDEX IF NOT EXISTS uq_intervals_client ON activity_intervals(employee_id, client_id)
    WHERE client_id IS NOT NULL;
`);

// Default categories (process names as reported by the Windows agent). INSERT OR
// IGNORE never overrides an admin's choice, so new defaults also reach old DBs.
const APP_DEFAULTS = {
  productive: ['code', 'vs code', 'devenv', 'idea64', 'pycharm64', 'rider64', 'webstorm64',
    'datagrip64', 'sublime_text', 'notepad++', 'excel', 'winword', 'word', 'powerpnt',
    'powerpoint', 'outlook', 'onenote', 'visio', 'msaccess', 'slack', 'teams', 'ms-teams',
    'figma', 'notion', 'photoshop', 'illustrator', 'acad', 'postman', 'docker desktop',
    'dbeaver', 'pbidesktop', 'acrobat', 'acrord32', 'saplogon', 'terminal', 'windowsterminal',
    'github.com', 'figma.com', 'notion.so', 'docs.google.com', 'sheets.google.com',
    'drive.google.com', 'mail.google.com', 'slack.com', 'trello.com', 'hrd.hrgroup.id',
    'shopee.co.id', 'tokopedia.com'],
  neutral: ['chrome', 'google chrome', 'msedge', 'edge', 'firefox', 'brave', 'opera',
    'explorer', 'finder', 'zoom', 'notepad'],
  unproductive: ['youtube', 'steam', 'epicgameslauncher', 'discord', 'spotify', 'netflix',
    'game', 'whatsapp', 'instagram', 'tiktok', 'telegram', 'robloxplayerbeta', 'minecraft',
    'youtube.com', 'tiktok.com', 'instagram.com', 'facebook.com', 'netflix.com', 'x.com', 'twitter.com'],
};
{
  const ins = db.prepare('INSERT OR IGNORE INTO app_categories (app_name, category) VALUES (?, ?)');
  for (const [cat, names] of Object.entries(APP_DEFAULTS))
    for (const name of names) ins.run(name, cat);
}

export function newToken() {
  return randomBytes(24).toString('hex');
}

// ---- Employees ----
const EMP_PUBLIC_COLS = 'id, name, email, department, position, target_hours, timezone, active, hris_user_id, created_at';

export function createEmployee({ name, email, department, position, target_hours = 8, timezone = 'Asia/Jakarta' }) {
  const info = db.prepare(`
    INSERT INTO employees (name, email, department, position, agent_token, target_hours, timezone)
    VALUES (?, ?, ?, ?, ?, ?, ?)
  `).run(name, email || null, department || null, position || null, newToken(), target_hours, timezone);
  return getEmployee(Number(info.lastInsertRowid));
}

export function getEmployee(id) {
  return db.prepare('SELECT * FROM employees WHERE id = ?').get(id);
}

export function getEmployeeByToken(token) {
  if (!token) return undefined;
  return db.prepare('SELECT * FROM employees WHERE agent_token = ? AND active = 1').get(token);
}

// Agent tokens are credentials: only include them when the caller is an admin.
export function listEmployees({ includeToken = false } = {}) {
  const cols = includeToken ? '*' : EMP_PUBLIC_COLS;
  return db.prepare(`SELECT ${cols} FROM employees ORDER BY active DESC, name`).all();
}

export function setEmployeeActive(id, active) {
  const info = db.prepare('UPDATE employees SET active = ? WHERE id = ?').run(active ? 1 : 0, id);
  if (info.changes === 0) throw new Error('employee not found');
  if (!active) {
    endEmployeeDeviceSessions(id, new Date().toISOString());
    deleteSessionsByEmployee(id);
  }
  return getEmployee(id);
}

export function regenerateAgentToken(id) {
  const info = db.prepare('UPDATE employees SET agent_token = ? WHERE id = ?').run(newToken(), id);
  if (info.changes === 0) throw new Error('employee not found');
  deleteSessionsByEmployee(id);
  return getEmployee(id);
}

// ---- Agent reporting ----
export function recordHeartbeat(employeeId, { hostname, agent_version, paused } = {}) {
  db.prepare(`
    INSERT INTO agent_status (employee_id, hostname, agent_version, paused, last_seen)
    VALUES (?, ?, ?, ?, datetime('now'))
    ON CONFLICT(employee_id) DO UPDATE SET
      hostname = excluded.hostname, agent_version = excluded.agent_version,
      paused = excluded.paused, last_seen = excluded.last_seen
  `).run(employeeId, hostname ?? null, agent_version ?? null, paused ? 1 : 0);
}

// Expects an already-validated interval (see server.mjs). Returns
// { id, duplicate } — duplicates (same client_id or started_at) are ignored.
export function recordInterval(employeeId, iv) {
  const breakdownJson = Array.isArray(iv.app_breakdown) && iv.app_breakdown.length > 0
    ? JSON.stringify(iv.app_breakdown)
    : (typeof iv.app_breakdown === 'string' && iv.app_breakdown !== '' ? iv.app_breakdown : null);
  // One person cannot be active twice at the same moment: an interval that overlaps an
  // existing one for this employee is dropped, so re-sent or shifted copies cannot
  // inflate tracked time (and a shared-PC token cannot overwrite a colleague's real time).
  const overlap = db.prepare(`
    SELECT 1 FROM activity_intervals
    WHERE employee_id = ? AND started_at < ? AND ended_at > ? AND (client_id IS NULL OR client_id IS NOT ?)
    LIMIT 1
  `).get(employeeId, iv.ended_at, iv.started_at, iv.client_id ?? null);
  if (overlap) return { id: null, duplicate: true, overlap: true };
  const info = db.prepare(`
    INSERT INTO activity_intervals
      (employee_id, client_id, hostname, started_at, ended_at, active_seconds, idle_seconds,
       keystrokes, mouse_moves, foreground_app, website_domain, app_breakdown)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ON CONFLICT DO NOTHING
  `).run(employeeId, iv.client_id ?? null, iv.hostname ?? null, iv.started_at, iv.ended_at,
         iv.active_seconds, iv.idle_seconds, iv.keystrokes, iv.mouse_moves,
         iv.foreground_app ?? null, iv.website_domain ?? null, breakdownJson);
  return { id: Number(info.lastInsertRowid), duplicate: info.changes === 0 };
}

export function employeeDeviceSessions(employeeId, fromIso = null, toIso = null) {
  const parts = ['s.employee_id = ?'];
  const params = [employeeId];
  if (fromIso) { parts.push('(s.ended_at IS NULL OR s.ended_at >= ?)'); params.push(fromIso); }
  if (toIso) { parts.push('s.started_at <= ?'); params.push(toIso); }
  return db.prepare(`
    SELECT s.id, s.started_at, s.ended_at, s.source, d.code AS device_code, d.label AS device_label, d.branch_code
    FROM device_sessions s
    JOIN devices d ON d.id = s.device_id
    WHERE ${parts.join(' AND ')}
    ORDER BY s.started_at DESC
    LIMIT 100
  `).all(...params);
}

// Online/offline/paused state for every active employee that has an agent.
export function agentStates(thresholdMin) {
  return db.prepare(`
    SELECT s.employee_id AS id, s.hostname, s.paused,
           strftime('%Y-%m-%dT%H:%M:%SZ', s.last_seen) AS last_seen,
           CAST((julianday('now') - julianday(s.last_seen)) * 1440 AS INTEGER) AS offline_minutes,
           CASE WHEN (julianday('now') - julianday(s.last_seen)) * 1440 >= ? THEN 'offline'
                WHEN s.paused = 1 THEN 'paused' ELSE 'online' END AS state
    FROM agent_status s
    JOIN employees e ON e.id = s.employee_id AND e.active = 1
  `).all(thresholdMin);
}

export function offlineAgents(thresholdMin) {
  return db.prepare(`
    SELECT e.id, e.name, e.department, e.position, s.hostname,
           strftime('%Y-%m-%dT%H:%M:%SZ', s.last_seen) AS last_seen,
           CAST((julianday('now') - julianday(s.last_seen)) * 1440 AS INTEGER) AS offline_minutes
    FROM agent_status s
    JOIN employees e ON e.id = s.employee_id
    WHERE e.active = 1 AND (julianday('now') - julianday(s.last_seen)) * 1440 >= ?
    ORDER BY offline_minutes DESC
  `).all(thresholdMin);
}

export function logAlert(employeeId, type, offlineMinutes = null) {
  db.prepare(`INSERT INTO agent_alerts (employee_id, type, offline_minutes, at)
              VALUES (?, ?, ?, datetime('now'))`).run(employeeId, type, offlineMinutes);
}

// Last logged alert type per employee (so a restart doesn't re-alert).
export function lastAlertTypes() {
  const rows = db.prepare(`
    SELECT a.employee_id, a.type FROM agent_alerts a
    WHERE a.id = (SELECT MAX(id) FROM agent_alerts b WHERE b.employee_id = a.employee_id)
  `).all();
  return new Map(rows.map(r => [r.employee_id, r.type]));
}

export function recentAlerts(limit = 20) {
  return db.prepare(`
    SELECT a.id, a.type, a.offline_minutes, strftime('%Y-%m-%dT%H:%M:%SZ', a.at) AS at,
           e.name, e.department
    FROM agent_alerts a JOIN employees e ON e.id = a.employee_id
    ORDER BY a.at DESC, a.id DESC LIMIT ?
  `).all(limit);
}

// ---- App categories ----
const VALID_CATEGORIES = new Set(['productive', 'neutral', 'unproductive']);

export function listCategories() {
  return db.prepare('SELECT app_name, category FROM app_categories ORDER BY category, app_name').all();
}

export function setCategory(appName, category) {
  const name = String(appName ?? '').trim();
  if (!name || name.length > 128) throw new Error('app_name required (max 128 chars)');
  if (!VALID_CATEGORIES.has(category)) throw new Error('invalid category');
  db.prepare(`
    INSERT INTO app_categories (app_name, category, updated_at) VALUES (?, ?, datetime('now'))
    ON CONFLICT(app_name) DO UPDATE SET category = excluded.category, updated_at = excluded.updated_at
  `).run(name, category);
  return { app_name: name, category };
}

export function observedApps() {
  const cats = new Map();
  for (const c of listCategories()) cats.set(String(c.app_name || '').toLowerCase(), c);

  const byKey = new Map();
  const addItem = (rawName, kind, secs) => {
    const name = String(rawName ?? '').trim();
    if (!name) return;
    const key = name.toLowerCase();
    const cur = byKey.get(key) || {
      app_name: name,
      kind,
      category: cats.get(key)?.category || 'uncategorized',
      active_seconds: 0,
    };
    if (kind === 'website') cur.kind = 'website';
    cur.active_seconds += Number(secs || 0);
    byKey.set(key, cur);
  };

  const rows = db.prepare(`
    SELECT foreground_app, website_domain, app_breakdown, active_seconds
    FROM activity_intervals
    WHERE (foreground_app IS NOT NULL AND foreground_app <> '')
       OR (website_domain IS NOT NULL AND website_domain <> '')
       OR (app_breakdown IS NOT NULL AND app_breakdown <> '')
  `).all();

  for (const r of rows) {
    let usedBreakdown = false;
    if (r.app_breakdown) {
      try {
        const items = JSON.parse(r.app_breakdown);
        if (Array.isArray(items) && items.length > 0) {
          usedBreakdown = true;
          for (const it of items) {
            if (!it || typeof it !== 'object') continue;
            if (it.app_name) addItem(it.app_name, 'app', it.active_seconds);
            if (it.website_domain) addItem(it.website_domain, 'website', it.active_seconds);
          }
        }
      } catch {}
    }
    if (!usedBreakdown) {
      if (r.foreground_app) addItem(r.foreground_app, 'app', r.active_seconds);
      if (r.website_domain) addItem(r.website_domain, 'website', r.active_seconds);
    }
  }

  for (const c of listCategories()) {
    const key = String(c.app_name || '').toLowerCase();
    if (!byKey.has(key)) {
      const looksSite = key.includes('.');
      byKey.set(key, {
        app_name: c.app_name,
        kind: looksSite ? 'website' : 'app',
        category: c.category,
        active_seconds: 0,
      });
    }
  }

  return [...byKey.values()]
    .sort((a, b) => (b.active_seconds - a.active_seconds) || a.app_name.localeCompare(b.app_name))
    .slice(0, 200);
}

// ---- Settings ----
export function getSetting(key, fallback = null) {
  const row = db.prepare('SELECT value FROM app_settings WHERE key = ?').get(key);
  return row ? row.value : fallback;
}
export function setSetting(key, value) {
  db.prepare(`INSERT INTO app_settings (key, value) VALUES (?, ?)
              ON CONFLICT(key) DO UPDATE SET value = excluded.value`).run(key, String(value));
}
export function offlineThresholdMin() {
  const v = parseInt(getSetting('offline_threshold_min', '15'), 10);
  return Number.isFinite(v) && v > 0 ? v : 15;
}

// ---- Timesheets ----
export function trackedSeconds(employeeId, fromIso, toIso) {
  return db.prepare(`
    SELECT COALESCE(SUM(active_seconds + idle_seconds), 0) AS secs
    FROM activity_intervals WHERE employee_id = ? AND started_at >= ? AND started_at <= ?
  `).get(employeeId, fromIso, toIso).secs || 0;
}

export function hasOverlappingTimesheet(employeeId, start, end) {
  return !!db.prepare(`
    SELECT 1 FROM timesheets
    WHERE employee_id = ? AND status IN ('submitted', 'approved')
      AND NOT (period_end < ? OR period_start > ?)
    LIMIT 1
  `).get(employeeId, start, end);
}

export function createTimesheet(employeeId, { period_start, period_end, note, tracked_seconds }) {
  const info = db.prepare(`
    INSERT INTO timesheets (employee_id, period_start, period_end, tracked_seconds, note, status)
    VALUES (?, ?, ?, ?, ?, 'submitted')
  `).run(employeeId, period_start, period_end, tracked_seconds, note || null);
  return getTimesheet(Number(info.lastInsertRowid));
}

const TS_COLS = `t.id, t.employee_id, t.period_start, t.period_end, t.tracked_seconds, t.note,
  t.status, t.reviewer_note,
  strftime('%Y-%m-%dT%H:%M:%SZ', t.reviewed_at) AS reviewed_at,
  strftime('%Y-%m-%dT%H:%M:%SZ', t.submitted_at) AS submitted_at`;

export function getTimesheet(id) {
  return db.prepare(`SELECT ${TS_COLS}, e.name, e.department, e.position
    FROM timesheets t JOIN employees e ON e.id = t.employee_id WHERE t.id = ?`).get(id);
}

export function listTimesheetsByEmployee(employeeId) {
  return db.prepare(`SELECT ${TS_COLS} FROM timesheets t WHERE t.employee_id = ?
    ORDER BY t.submitted_at DESC, t.id DESC LIMIT 100`).all(employeeId);
}

export function listTimesheets(status) {
  const base = `SELECT ${TS_COLS}, e.name, e.department, e.position
    FROM timesheets t JOIN employees e ON e.id = t.employee_id`;
  return status
    ? db.prepare(base + ' WHERE t.status = ? ORDER BY t.submitted_at DESC, t.id DESC LIMIT 200').all(status)
    : db.prepare(base + ` ORDER BY (t.status = 'submitted') DESC, t.submitted_at DESC, t.id DESC LIMIT 200`).all();
}

export function reviewTimesheet(id, decision, reviewerNote) {
  if (!['approved', 'rejected'].includes(decision)) throw new Error('invalid decision');
  const info = db.prepare(`
    UPDATE timesheets SET status = ?, reviewer_note = ?, reviewed_at = datetime('now')
    WHERE id = ? AND status = 'submitted'
  `).run(decision, reviewerNote || null, id);
  if (info.changes === 0) throw new Error('timesheet not found or already reviewed');
  return getTimesheet(id);
}

export function pendingTimesheetCount() {
  return db.prepare(`SELECT COUNT(*) AS n FROM timesheets WHERE status = 'submitted'`).get().n;
}

// ---- Shared computers (devices) ----
// Unambiguous characters only: the code may be read off the screen.
const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
function newDeviceCode() {
  const bytes = randomBytes(8);
  let code = '';
  for (const b of bytes) code += CODE_ALPHABET[b % CODE_ALPHABET.length];
  return code;
}

const DEVICE_COLS = `d.id, d.code, d.label, d.kiosk_url, d.branch_code, d.is_default, d.hostname, d.agent_version, d.paused, d.active,
  strftime('%Y-%m-%dT%H:%M:%SZ', d.last_seen) AS last_seen,
  strftime('%Y-%m-%dT%H:%M:%SZ', d.created_at) AS created_at`;

export function branchCodeFromKioskUrl(kioskUrl) {
  if (!kioskUrl) return null;
  try {
    const pathname = new URL(kioskUrl).pathname.replace(/\/+$/, '');
    const m = /\/kiosk\/qr\/([A-Za-z0-9_-]{1,24})$/i.exec(pathname);
    return m ? m[1].toUpperCase() : null;
  } catch {
    return null;
  }
}

export function createDevice({ label, kiosk_url = null, branch_code = null, is_default = null }) {
  const bc = (branch_code ? String(branch_code).trim().toUpperCase() : null) || branchCodeFromKioskUrl(kiosk_url);
  const makeDefault = is_default === true || (is_default === null && bc !== null && !getDefaultDeviceByBranch(bc));
  for (let attempt = 0; attempt < 5; attempt++) {
    try {
      const info = db.prepare('INSERT INTO devices (code, label, device_token, kiosk_url, branch_code, is_default) VALUES (?, ?, ?, ?, ?, ?)')
        .run(newDeviceCode(), label, 'dev_' + newToken(), kiosk_url, bc, makeDefault ? 1 : 0);
      return getDevice(Number(info.lastInsertRowid), { includeToken: true });
    } catch (e) {
      if (!/UNIQUE/.test(String(e))) throw e;
    }
  }
  throw new Error('could not allocate a device code');
}

export function getDefaultDeviceByBranch(branchCode) {
  if (!branchCode) return undefined;
  return db.prepare('SELECT * FROM devices WHERE branch_code = ? AND is_default = 1 AND active = 1').get(String(branchCode).trim().toUpperCase());
}

export function listDevicesByBranch(branchCode, { includeToken = false } = {}) {
  const bc = String(branchCode).trim().toUpperCase();
  return db.prepare(`
    SELECT ${DEVICE_COLS}${includeToken ? ', d.device_token' : ''},
           s.employee_id AS current_employee_id, e.name AS current_employee_name,
           s.started_at AS current_since
    FROM devices d
    LEFT JOIN device_sessions s ON s.device_id = d.id AND s.ended_at IS NULL
    LEFT JOIN employees e ON e.id = s.employee_id
    WHERE d.branch_code = ?
    ORDER BY d.is_default DESC, d.active DESC, d.label
  `).all(bc);
}

export function syncHrisBranch({ code, name, active = true, kiosk_url = null }) {
  const bc = String(code || '').trim().toUpperCase();
  if (!bc) return null;
  let existing = db.prepare('SELECT * FROM devices WHERE branch_code = ? AND is_default = 1').get(bc);
  if (!existing) {
    // Adopt an unlinked branch device whose kiosk_url already targets this branch code.
    const candidates = db.prepare('SELECT * FROM devices WHERE branch_code IS NULL ORDER BY id').all();
    const match = candidates.find(d => branchCodeFromKioskUrl(d.kiosk_url) === bc);
    if (match) {
      db.prepare('UPDATE devices SET branch_code = ?, is_default = 1, kiosk_url = COALESCE(?, kiosk_url) WHERE id = ?')
        .run(bc, kiosk_url, match.id);
      existing = getDevice(match.id);
    }
  }
  if (!existing) {
    if (!active) return null;
    const label = name ? `PC ${name}` : `PC ${bc}`;
    return createDevice({ label: label.slice(0, 80), kiosk_url, branch_code: bc, is_default: true });
  }
  const nextActive = active ? 1 : 0;
  const nextKiosk = kiosk_url || existing.kiosk_url;
  db.prepare('UPDATE devices SET active = ?, kiosk_url = ? WHERE id = ?').run(nextActive, nextKiosk, existing.id);
  if (!nextActive) endDeviceSession(existing.id, new Date().toISOString());
  return getDevice(existing.id, { includeToken: true });
}

export function getDevice(id, { includeToken = false } = {}) {
  return db.prepare(`SELECT ${DEVICE_COLS}${includeToken ? ', d.device_token' : ''} FROM devices d WHERE d.id = ?`).get(id);
}

export function getDeviceByToken(token) {
  if (!token) return undefined;
  return db.prepare('SELECT * FROM devices WHERE device_token = ? AND active = 1').get(token);
}

export function getDeviceByCode(code) {
  if (!code) return undefined;
  return db.prepare('SELECT * FROM devices WHERE code = ? AND active = 1').get(String(code).toUpperCase());
}

export function listDevices({ includeToken = false } = {}) {
  return db.prepare(`
    SELECT ${DEVICE_COLS}${includeToken ? ', d.device_token' : ''},
           s.employee_id AS current_employee_id, e.name AS current_employee_name,
           s.started_at AS current_since
    FROM devices d
    LEFT JOIN device_sessions s ON s.device_id = d.id AND s.ended_at IS NULL
    LEFT JOIN employees e ON e.id = s.employee_id
    ORDER BY d.active DESC, d.label
  `).all();
}

export function updateDevice(id, { label, kiosk_url }) {
  const existing = db.prepare('SELECT id, branch_code, is_default FROM devices WHERE id = ?').get(id);
  if (!existing) throw new Error('device not found');
  const nextBranch = existing.branch_code || branchCodeFromKioskUrl(kiosk_url);
  const nextDefault = existing.is_default ? 1 : (nextBranch && !getDefaultDeviceByBranch(nextBranch) ? 1 : 0);
  db.prepare('UPDATE devices SET label = ?, kiosk_url = ?, branch_code = ?, is_default = ? WHERE id = ?')
    .run(label, kiosk_url, nextBranch, nextDefault, id);
  return getDevice(id, { includeToken: true });
}

export function setDeviceActive(id, active) {
  const info = db.prepare('UPDATE devices SET active = ? WHERE id = ?').run(active ? 1 : 0, id);
  if (info.changes === 0) throw new Error('device not found');
  if (!active) endDeviceSession(id, new Date().toISOString());
  return getDevice(id, { includeToken: true });
}

export function regenerateDeviceToken(id) {
  const info = db.prepare('UPDATE devices SET device_token = ? WHERE id = ?').run('dev_' + newToken(), id);
  if (info.changes === 0) throw new Error('device not found');
  return getDevice(id, { includeToken: true });
}

export function recordDeviceHeartbeat(deviceId, { hostname, agent_version, paused } = {}) {
  db.prepare(`UPDATE devices SET hostname = ?, agent_version = ?, paused = ?, last_seen = datetime('now')
              WHERE id = ?`).run(hostname ?? null, agent_version ?? null, paused ? 1 : 0, deviceId);
}

/** The employee currently checked in on a device, or undefined. */
export function currentDeviceSession(deviceId) {
  return db.prepare(`
    SELECT s.id, s.employee_id, s.started_at, e.name, e.active, e.target_hours
    FROM device_sessions s JOIN employees e ON e.id = s.employee_id
    WHERE s.device_id = ? AND s.ended_at IS NULL
    ORDER BY s.started_at DESC LIMIT 1
  `).get(deviceId);
}

/** The employee whose session on this device covers the instant `iso`, or undefined. */
export function deviceEmployeeAt(deviceId, iso) {
  const row = db.prepare(`
    SELECT s.employee_id FROM device_sessions s
    JOIN employees e ON e.id = s.employee_id AND e.active = 1
    WHERE s.device_id = ? AND s.started_at <= ? AND (s.ended_at IS NULL OR s.ended_at > ?)
    ORDER BY s.started_at DESC LIMIT 1
  `).get(deviceId, iso, iso);
  return row?.employee_id;
}

/**
 * Resolves the employee for a shared-PC interval, allowing up to 15s of PC-vs-server
 * clock skew at session start when no prior session covered `startedAt`.
 */
export function deviceEmployeeForInterval(deviceId, startedAt, endedAt) {
  const exact = deviceEmployeeAt(deviceId, startedAt);
  if (exact) return exact;
  const maxStart = new Date(Date.parse(startedAt) + 15000).toISOString();
  const row = db.prepare(`
    SELECT s.employee_id FROM device_sessions s
    JOIN employees e ON e.id = s.employee_id AND e.active = 1
    WHERE s.device_id = ? AND s.started_at > ? AND s.started_at <= ?
      AND (s.ended_at IS NULL OR s.ended_at > ?)
    ORDER BY s.started_at ASC LIMIT 1
  `).get(deviceId, startedAt, maxStart, startedAt);
  return row?.employee_id;
}

// Closing a session also clears the employee's "online" status that the shared
// computer was reporting for them, so checking out never raises an offline alert.
function clearDeviceAgentStatus(employeeId, hostname) {
  db.prepare('DELETE FROM agent_status WHERE employee_id = ? AND hostname IS ?').run(employeeId, hostname ?? null);
}

export function endDeviceSession(deviceId, atIso) {
  const open = db.prepare('SELECT id, employee_id FROM device_sessions WHERE device_id = ? AND ended_at IS NULL').all(deviceId);
  const host = db.prepare('SELECT hostname FROM devices WHERE id = ?').get(deviceId)?.hostname;
  for (const s of open) {
    db.prepare('UPDATE device_sessions SET ended_at = MAX(started_at, ?) WHERE id = ?').run(atIso, s.id);
    clearDeviceAgentStatus(s.employee_id, host);
  }
  return open.length;
}

export function endEmployeeDeviceSessions(employeeId, atIso) {
  const open = db.prepare(`SELECT s.id, s.device_id, d.hostname FROM device_sessions s
    JOIN devices d ON d.id = s.device_id WHERE s.employee_id = ? AND s.ended_at IS NULL`).all(employeeId);
  for (const s of open) {
    db.prepare('UPDATE device_sessions SET ended_at = MAX(started_at, ?) WHERE id = ?').run(atIso, s.id);
    clearDeviceAgentStatus(employeeId, s.hostname);
  }
  return open.length;
}

/** Check-in on a shared computer: the previous user of that computer and any other
 *  computer this employee was on are closed first. Idempotent for repeated events. */
export function startDeviceSession(deviceId, employeeId, atIso, source = 'hris') {
  db.exec('BEGIN IMMEDIATE');
  try {
    const current = currentDeviceSession(deviceId);
    if (current && current.employee_id === employeeId) {
      db.exec('COMMIT');
      return { changed: false };
    }
    endDeviceSession(deviceId, atIso);
    endEmployeeDeviceSessions(employeeId, atIso);
    db.prepare('INSERT INTO device_sessions (device_id, employee_id, started_at, source) VALUES (?, ?, ?, ?)')
      .run(deviceId, employeeId, atIso, source);
    db.exec('COMMIT');
    return { changed: true };
  } catch (e) {
    db.exec('ROLLBACK');
    throw e;
  }
}

/** The tracker employee linked to an HRIS user (by HRIS id, then e-mail), without creating one. */
export function findEmployeeForHrisUser({ id, email }) {
  let emp = db.prepare('SELECT * FROM employees WHERE hris_user_id = ?').get(id);
  if (!emp && email) {
    emp = db.prepare('SELECT * FROM employees WHERE lower(email) = lower(?)').get(email);
    if (emp && emp.hris_user_id == null) {
      db.prepare('UPDATE employees SET hris_user_id = ? WHERE id = ?').run(id, emp.id);
      emp = getEmployee(emp.id);
    }
  }
  return emp;
}

/** Finds the tracker employee for an HRIS user or creates one. */
export function employeeForHrisUser({ id, email, name }) {
  let emp = findEmployeeForHrisUser({ id, email });
  if (!emp) {
    const created = createEmployee({ name: name || email || `Karyawan HRIS ${id}`, email });
    db.prepare('UPDATE employees SET hris_user_id = ? WHERE id = ?').run(id, created.id);
    emp = getEmployee(created.id);
  }
  return emp;
}

export function getEmployeeByHrisUser(hrisUserId) {
  return db.prepare('SELECT * FROM employees WHERE hris_user_id = ?').get(hrisUserId);
}

/** Upserts an HRIS employee/manager record into Time Tracking without resetting agent_token. */
export function syncHrisUser({ id, name, email = null, department = null, position = null, active = true, target_hours = 8 }) {
  const existing = findEmployeeForHrisUser({ id, email });
  const nextActive = active ? 1 : 0;
  if (!existing) {
    if (!active) return null;
    const created = createEmployee({
      name: name || email || `Karyawan HRIS ${id}`,
      email,
      department,
      position,
      target_hours: Number(target_hours) > 0 ? Number(target_hours) : 8,
    });
    db.prepare('UPDATE employees SET hris_user_id = ? WHERE id = ?').run(id, created.id);
    return getEmployee(created.id);
  }
  let safeEmail = existing.email;
  if (email) {
    const clash = db.prepare('SELECT id FROM employees WHERE lower(email) = lower(?) AND id != ?').get(email, existing.id);
    if (!clash) safeEmail = email;
  }
  db.prepare(`
    UPDATE employees
    SET name = ?, email = ?, department = ?, position = ?, active = ?, hris_user_id = ?
    WHERE id = ?
  `).run(
    name || existing.name,
    safeEmail,
    department ?? existing.department,
    position ?? existing.position,
    nextActive,
    id,
    existing.id,
  );
  if (!nextActive) endEmployeeDeviceSessions(existing.id, new Date().toISOString());
  return getEmployee(existing.id);
}

// ---- Users (dashboard accounts) ----
export function createUser({ username, password_hash, role = 'manager' }) {
  if (!['admin', 'manager'].includes(role)) throw new Error('invalid role');
  const info = db.prepare('INSERT INTO users (username, password_hash, role) VALUES (?, ?, ?)')
    .run(username, password_hash, role);
  return db.prepare('SELECT id, username, role, created_at FROM users WHERE id = ?').get(Number(info.lastInsertRowid));
}
export function getUserByUsername(username) {
  if (!username) return undefined;
  return db.prepare('SELECT * FROM users WHERE username = ?').get(String(username).trim());
}
export function getUserById(id) {
  return db.prepare('SELECT * FROM users WHERE id = ?').get(id);
}
export function listUsers() {
  return db.prepare('SELECT id, username, role, created_at FROM users ORDER BY role, username').all();
}
export function deleteUser(id) {
  return db.prepare('DELETE FROM users WHERE id = ?').run(id).changes > 0;
}

// ---- Persistent Sessions ----
export function createSessionRecord({ id, kind = 'dashboard', userId = null, employeeId = null, role, username = '', csrfToken, expiresAt }) {
  db.prepare(`
    INSERT INTO sessions (id, kind, user_id, employee_id, role, username, csrf_token, expires_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
  `).run(id, kind, userId, employeeId, role, username, csrfToken, expiresAt);
}
export function getSessionRecord(id) {
  if (!id) return undefined;
  return db.prepare('SELECT * FROM sessions WHERE id = ?').get(id);
}
export function deleteSessionRecord(id) {
  if (id) db.prepare('DELETE FROM sessions WHERE id = ?').run(id);
}
export function deleteSessionsByUser(userId) {
  if (userId != null) db.prepare('DELETE FROM sessions WHERE user_id = ?').run(userId);
}
export function deleteSessionsByEmployee(employeeId) {
  if (employeeId != null) db.prepare('DELETE FROM sessions WHERE employee_id = ?').run(employeeId);
}
export function pruneExpiredSessions(nowIso) {
  db.prepare('DELETE FROM sessions WHERE expires_at < ?').run(nowIso);
}

// ---- Audit Logs (SEC-09) ----
export function writeAuditLog({ actor, actorRole, action, targetType, targetId = null, detail = null, referenceCode = null }) {
  db.prepare(`
    INSERT INTO audit_logs (actor, actor_role, action, target_type, target_id, detail, reference_code)
    VALUES (?, ?, ?, ?, ?, ?, ?)
  `).run(actor || 'system', actorRole || 'system', action, targetType, targetId == null ? null : String(targetId), detail, referenceCode);
}
export function listAuditLogs(limit = 50) {
  return db.prepare('SELECT * FROM audit_logs ORDER BY id DESC LIMIT ?').all(limit);
}

// ---- Paginated & Searchable Queries (SDLC Contracts) ----
function likePattern(q) {
  const s = String(q || '').trim().toLowerCase();
  if (!s) return null;
  return '%' + s.replace(/[\\%_]/g, '\\$&') + '%';
}

export function paginationMeta(total, page, limit) {
  const safeLimit = Math.max(1, Math.min(100, Number(limit) || 20));
  const totalPages = Math.max(1, Math.ceil(total / safeLimit));
  const safePage = Math.max(1, Math.min(totalPages, Number(page) || 1));
  return { page: safePage, limit: safeLimit, total, total_pages: totalPages };
}

export function queryEmployees({ includeToken = false, q = '', active = 'all', page = 1, limit = 20 } = {}) {
  const cols = includeToken ? '*' : EMP_PUBLIC_COLS;
  const where = [];
  const params = [];
  const pat = likePattern(q);
  if (pat) {
    where.push("(lower(name) LIKE ? ESCAPE '\\' OR lower(COALESCE(department,'')) LIKE ? ESCAPE '\\' OR lower(COALESCE(position,'')) LIKE ? ESCAPE '\\' OR lower(COALESCE(email,'')) LIKE ? ESCAPE '\\')");
    params.push(pat, pat, pat, pat);
  }
  if (active === '1' || active === 1 || active === true) where.push('active = 1');
  else if (active === '0' || active === 0 || active === false) where.push('active = 0');
  const whereSql = where.length ? `WHERE ${where.join(' AND ')}` : '';
  const total = db.prepare(`SELECT COUNT(*) AS n FROM employees ${whereSql}`).get(...params).n;
  const meta = paginationMeta(total, page, limit);
  const rows = db.prepare(`SELECT ${cols} FROM employees ${whereSql} ORDER BY active DESC, name LIMIT ? OFFSET ?`)
    .all(...params, meta.limit, (meta.page - 1) * meta.limit);
  return { rows, pagination: meta };
}

export function queryDevices({ includeToken = false, q = '', active = 'all', page = 1, limit = 20 } = {}) {
  const where = [];
  const params = [];
  const pat = likePattern(q);
  if (pat) {
    where.push("(lower(d.label) LIKE ? ESCAPE '\\' OR lower(d.code) LIKE ? ESCAPE '\\' OR lower(COALESCE(d.branch_code,'')) LIKE ? ESCAPE '\\' OR lower(COALESCE(e.name,'')) LIKE ? ESCAPE '\\')");
    params.push(pat, pat, pat, pat);
  }
  if (active === '1' || active === 1 || active === true) where.push('d.active = 1');
  else if (active === '0' || active === 0 || active === false) where.push('d.active = 0');
  const whereSql = where.length ? `WHERE ${where.join(' AND ')}` : '';
  const total = db.prepare(`
    SELECT COUNT(*) AS n FROM devices d
    LEFT JOIN device_sessions s ON s.device_id = d.id AND s.ended_at IS NULL
    LEFT JOIN employees e ON e.id = s.employee_id
    ${whereSql}
  `).get(...params).n;
  const meta = paginationMeta(total, page, limit);
  const rows = db.prepare(`
    SELECT ${DEVICE_COLS}${includeToken ? ', d.device_token' : ''},
           s.employee_id AS current_employee_id, e.name AS current_employee_name,
           s.started_at AS current_since
    FROM devices d
    LEFT JOIN device_sessions s ON s.device_id = d.id AND s.ended_at IS NULL
    LEFT JOIN employees e ON e.id = s.employee_id
    ${whereSql}
    ORDER BY d.active DESC, d.label
    LIMIT ? OFFSET ?
  `).all(...params, meta.limit, (meta.page - 1) * meta.limit);
  return { rows, pagination: meta };
}

export function queryTimesheets({ status = '', q = '', page = 1, limit = 20 } = {}) {
  const where = [];
  const params = [];
  if (status) { where.push('t.status = ?'); params.push(status); }
  const pat = likePattern(q);
  if (pat) {
    where.push("(lower(e.name) LIKE ? ESCAPE '\\' OR lower(COALESCE(e.department,'')) LIKE ? ESCAPE '\\' OR lower(COALESCE(t.note,'')) LIKE ? ESCAPE '\\')");
    params.push(pat, pat, pat);
  }
  const whereSql = where.length ? `WHERE ${where.join(' AND ')}` : '';
  const total = db.prepare(`
    SELECT COUNT(*) AS n FROM timesheets t JOIN employees e ON e.id = t.employee_id ${whereSql}
  `).get(...params).n;
  const meta = paginationMeta(total, page, limit);
  const rows = db.prepare(`
    SELECT ${TS_COLS}, e.name, e.department, e.position
    FROM timesheets t JOIN employees e ON e.id = t.employee_id
    ${whereSql}
    ORDER BY (t.status = 'submitted') DESC, t.submitted_at DESC, t.id DESC
    LIMIT ? OFFSET ?
  `).all(...params, meta.limit, (meta.page - 1) * meta.limit);
  return { rows, pagination: meta };
}

export function queryObservedApps({ q = '', category = '', page = 1, limit = 20 } = {}) {
  const all = observedApps();
  const qLow = String(q || '').trim().toLowerCase();
  const cat = String(category || '').trim().toLowerCase();
  const filtered = all.filter(row => {
    if (cat && cat !== 'all' && String(row.category || '').toLowerCase() !== cat) return false;
    if (qLow && !String(row.app_name || '').toLowerCase().includes(qLow)) return false;
    return true;
  });
  const meta = paginationMeta(filtered.length, page, limit);
  const rows = filtered.slice((meta.page - 1) * meta.limit, meta.page * meta.limit);
  return { rows, pagination: meta };
}
