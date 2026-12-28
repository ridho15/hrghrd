// Shared office computers: the employee is whoever checked in on the HRIS by
// scanning that computer's kiosk QR. Zero dependencies: node --test.
import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createHash, createHmac } from 'node:crypto';
const canon = (ts, method, pathQ, raw = '') => `${ts}\n${method}\n${pathQ}\n${createHash('sha256').update(raw).digest('hex')}`;
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const TMP = mkdtempSync(join(tmpdir(), 'hrghrd-shared-'));
const SECRET = 'test-hris-secret';
const port = 5000 + Math.floor(Math.random() * 800);
let srv, admin, pc, other;

function startServer() {
  return new Promise((ok, fail) => {
    const child = spawn(process.execPath, ['--no-warnings', 'src/server.mjs'], {
      cwd: ROOT,
      env: { ...process.env, DB_PATH: join(TMP, 't.db'), PORT: String(port), HRIS_WEBHOOK_SECRET: SECRET, ADMIN_PASSWORD: 'admin123' },
      stdio: ['ignore', 'pipe', 'pipe'],
    });
    const t = setTimeout(() => fail(new Error('server did not start')), 10000);
    child.stdout.on('data', d => { if (String(d).includes('server on')) { clearTimeout(t); ok(child); } });
    child.on('exit', c => { clearTimeout(t); fail(new Error('server exited ' + c)); });
  });
}

async function call(method, path, { token, body, headers = {}, raw } = {}) {
  const authHeaders = typeof token === 'object' && token
    ? { cookie: token.cookie, 'x-csrf-token': token.csrf }
    : (token ? { authorization: `Bearer ${token}` } : {});
  const res = await fetch(`http://127.0.0.1:${port}${path}`, {
    method,
    headers: { 'content-type': 'application/json', ...authHeaders, ...headers },
    body: raw !== undefined ? raw : body === undefined ? undefined : JSON.stringify(body),
  });
  const text = await res.text();
  let json; try { json = JSON.parse(text); } catch {}
  return { status: res.status, json, headers: res.headers };
}

async function loginSession(body) {
  const r = await call('POST', '/api/login', { body });
  const rawCookie = r.headers.get('set-cookie') || '';
  return { cookie: rawCookie.split(';')[0], csrf: r.json.csrf_token };
}

function hris(event, { secret = SECRET, ts = Math.floor(Date.now() / 1000), ...payload } = {}) {
  const raw = JSON.stringify({ event, ...payload });
  const sig = createHmac('sha256', secret).update(canon(ts, 'POST', '/api/integration/hris/attendance', raw)).digest('hex');
  return call('POST', '/api/integration/hris/attendance', {
    raw, headers: { 'x-hrg-timestamp': String(ts), 'x-hrg-signature': sig },
  });
}

const minutesAgo = (m) => new Date(Date.now() - m * 60000).toISOString();
const interval = (startMin, endMin, extra = {}) => ({
  started_at: minutesAgo(startMin), ended_at: minutesAgo(endMin),
  active_seconds: (startMin - endMin) * 60, idle_seconds: 0, keystrokes: 10, mouse_moves: 20,
  foreground_app: 'excel', hostname: 'KASIR-01', ...extra,
});

const vanessa = { id: 101, email: 'vanessa@hrg.test', name: 'Vanessa' };
const fikri = { id: 102, email: 'fikri@hrg.test', name: 'Fikri' };

before(async () => {
  srv = await startServer();
  admin = await loginSession({ password: 'admin123' });
  pc = (await call('POST', '/api/admin/devices', { token: admin,
    body: { label: 'Kasir 1', kiosk_url: 'https://hris.example.test/kiosk/qr/JKT' } })).json.device;
  other = (await call('POST', '/api/admin/devices', { token: admin, body: { label: 'Gudang' } })).json.device;
});
after(async () => {
  await new Promise(r => { srv.on('exit', r); srv.kill('SIGTERM'); });
  rmSync(TMP, { recursive: true, force: true });
});

test('admin creates a shared computer with a public code, a secret token and a kiosk link', async () => {
  assert.match(pc.code, /^[A-Z2-9]{8}$/);
  assert.match(pc.device_token, /^dev_[0-9a-f]{48}$/);
  assert.equal(pc.kiosk_open_url, `https://hris.example.test/kiosk/qr/JKT?device=${pc.code}`);
  const list = await call('GET', '/api/admin/devices', { token: admin });
  assert.equal(list.json.hris_integration, true);
  assert.equal(list.json.devices.length, 2);
});

test('nobody checked in: heartbeat says so and activity is not stored', async () => {
  const hb = await call('POST', '/api/agent/heartbeat', { token: pc.device_token, body: { hostname: 'KASIR-01' } });
  assert.equal(hb.status, 200);
  assert.equal(hb.json.mode, 'device');
  assert.equal(hb.json.employee, null);
  assert.equal(hb.json.kiosk_url, pc.kiosk_open_url);
  const r = await call('POST', '/api/agent/activity', { token: pc.device_token, body: interval(200, 190) });
  assert.equal(r.status, 200);
  assert.equal(r.json.dropped, 'no_session');
});

test('webhook rejects bad signatures, stale timestamps and unknown events', async () => {
  assert.equal((await hris('check_in', { secret: 'wrong', user: vanessa, device_code: pc.code })).status, 401);
  assert.equal((await hris('check_in', { ts: Math.floor(Date.now() / 1000) - 3600, user: vanessa, device_code: pc.code })).status, 401);
  assert.equal((await hris('lunch', { user: vanessa })).status, 400);
  const unsigned = await call('POST', '/api/integration/hris/attendance', { body: { event: 'check_in', user: vanessa } });
  assert.equal(unsigned.status, 401);
});

test('check-in by scanning this computer QR makes it Vanessa, then Fikri takes over', async () => {
  const a = await hris('check_in', { user: vanessa, device_code: pc.code, at: minutesAgo(120) });
  assert.equal(a.status, 200);
  assert.equal(a.json.changed, true);
  const again = await hris('check_in', { user: vanessa, device_code: pc.code, at: minutesAgo(119) });
  assert.equal(again.json.changed, false, 'repeated event is idempotent');

  let hb = await call('POST', '/api/agent/heartbeat', { token: pc.device_token, body: { hostname: 'KASIR-01' } });
  assert.equal(hb.json.employee, 'Vanessa');

  const v1 = await call('POST', '/api/agent/activity', { token: pc.device_token, body: interval(100, 90) });
  assert.equal(v1.status, 201);

  await hris('check_in', { user: fikri, device_code: pc.code, at: minutesAgo(60) });
  hb = await call('POST', '/api/agent/heartbeat', { token: pc.device_token, body: { hostname: 'KASIR-01' } });
  assert.equal(hb.json.employee, 'Fikri');

  // Delivered late from the offline queue: still attributed by when it happened.
  const lateVanessa = await call('POST', '/api/agent/activity', { token: pc.device_token, body: interval(80, 70) });
  const fikriNow = await call('POST', '/api/agent/activity', { token: pc.device_token, body: interval(30, 20) });
  assert.equal(lateVanessa.status, 201);
  assert.equal(fikriNow.status, 201);

  const emps = (await call('GET', '/api/admin/employees', { token: admin })).json.employees;
  const v = emps.find(e => e.hris_user_id === vanessa.id);
  const f = emps.find(e => e.hris_user_id === fikri.id);
  assert.ok(v && f, 'employees are created from HRIS users');
  const tl = async (id) => (await call('GET', `/api/admin/employees/${id}/timeline?from=${minutesAgo(300)}&to=${minutesAgo(0)}`, { token: admin })).json.timeline;
  assert.equal((await tl(v.id)).length, 2);
  assert.equal((await tl(f.id)).length, 1);

  const list = (await call('GET', '/api/admin/devices', { token: admin })).json.devices;
  assert.equal(list.find(d => d.id === pc.id).current_employee_name, 'Fikri');
});

test('check-in on another computer moves the person; check-out ends tracking', async () => {
  await hris('check_in', { user: fikri, device_code: other.code, at: minutesAgo(10) });
  let hb = await call('POST', '/api/agent/heartbeat', { token: pc.device_token, body: { hostname: 'KASIR-01' } });
  assert.equal(hb.json.employee, null, 'Fikri left Kasir 1');

  const out = await hris('check_out', { user: fikri, at: minutesAgo(5) });
  assert.equal(out.json.ended, 1);
  hb = await call('POST', '/api/agent/heartbeat', { token: other.device_token, body: { hostname: 'GUDANG' } });
  assert.equal(hb.json.employee, null);
  const after = await call('POST', '/api/agent/activity', { token: other.device_token, body: interval(4, 1, { hostname: 'GUDANG' }) });
  assert.equal(after.json.dropped, 'no_session');
});

test('existing employee is linked by e-mail; QR without a computer code is ignored', async () => {
  const made = (await call('POST', '/api/admin/employees', { token: admin, body: { name: 'Sari', email: 'Sari@HRG.test' } })).json.employee;
  const ignored = await hris('check_in', { user: { id: 103, email: 'sari@hrg.test', name: 'Sari' } });
  assert.equal(ignored.json.ignored, 'no_device');
  const unknown = await hris('check_in', { user: { id: 103, email: 'sari@hrg.test' }, device_code: 'ZZZZZZZZ' });
  assert.equal(unknown.json.ignored, 'unknown_device');
  const ok = await hris('check_in', { user: { id: 103, email: 'sari@hrg.test' }, device_code: pc.code });
  assert.equal(ok.json.employee_id, made.id);
});

test('device tokens cannot read personal data; managers cannot manage computers', async () => {
  assert.equal((await call('GET', '/api/agent/me', { token: pc.device_token })).status, 403);
  assert.equal((await call('POST', '/api/admin/users', { token: admin,
    body: { username: 'mgr1', password: 'Password123!', role: 'manager' } })).status, 201);
  const mgr = await loginSession({ username: 'mgr1', password: 'Password123!' });
  const list = await call('GET', '/api/admin/devices', { token: mgr });
  assert.equal(list.status, 200);
  assert.equal(list.json.devices[0].device_token, undefined, 'managers never see device tokens');
  assert.equal((await call('POST', '/api/admin/devices', { token: mgr, body: { label: 'X' } })).status, 403);
});

test('admin can release a computer and rotate its token', async () => {
  await hris('check_in', { user: vanessa, device_code: pc.code });
  const rel = await call('POST', `/api/admin/devices/${pc.id}/release`, { token: admin, body: {} });
  assert.equal(rel.json.device.id, pc.id);
  const hb = await call('POST', '/api/agent/heartbeat', { token: pc.device_token, body: {} });
  assert.equal(hb.json.employee, null);
  const rot = await call('POST', `/api/admin/devices/${pc.id}/regenerate-token`, { token: admin, body: {} });
  assert.notEqual(rot.json.device.device_token, pc.device_token);
  assert.equal((await call('POST', '/api/agent/heartbeat', { token: pc.device_token, body: {} })).status, 401);
});

function kpiPull(query, { secret = SECRET, ts = Math.floor(Date.now() / 1000) } = {}) {
  const pathQ = `/api/integration/hris/kpi${query}`;
  const sig = createHmac('sha256', secret).update(canon(ts, 'GET', pathQ)).digest('hex');
  return call('GET', pathQ, { headers: { 'x-hrg-timestamp': String(ts), 'x-hrg-signature': sig } });
}

test('HRIS pulls per-employee KPI with a signed GET, keyed by HRIS user id', async () => {
  const today = new Date().toISOString().slice(0, 10);
  const from = new Date(Date.now() - 7 * 86400000).toISOString().slice(0, 10);
  const q = `?fromDate=${from}&toDate=${today}`;
  assert.equal((await call('GET', `/api/integration/hris/kpi${q}`)).status, 401, 'unsigned');
  assert.equal((await kpiPull(q, { secret: 'wrong' })).status, 401);
  assert.equal((await kpiPull(`?fromDate=${from}&toDate=${today}&x=1`.replace('&x=1', ''), { ts: 1 })).status, 401, 'stale');
  assert.equal((await kpiPull('')).status, 400, 'range required');
  const r = await kpiPull(q);
  assert.equal(r.status, 200);
  const v = r.json.employees.find(e => e.hris_user_id === vanessa.id);
  assert.ok(v, 'Vanessa is linked to her HRIS id');
  assert.ok(v.active_seconds >= 1200);
  assert.equal(typeof v.score, 'number');
  assert.ok(v.keystrokes >= 20, 'KPI payload includes keystrokes');
  assert.ok(v.mouse_moves >= 40, 'KPI payload includes mouse_moves');
  assert.ok(Array.isArray(v.top_apps) && v.top_apps[0].app_name === 'excel', 'KPI payload includes top_apps');
  assert.equal(r.json.range.fromDate, from);
});

test('clock skew up to 15s at check-in is tolerated and heartbeat includes target_hours', async () => {
  const emp = (await call('POST', '/api/admin/employees', {
    token: admin, body: { name: 'Rina Target', email: 'rina.target@hrg.test', target_hours: 6 },
  })).json.employee;
  const hbPersonal = await call('POST', '/api/agent/heartbeat', { token: emp.agent_token, body: {} });
  assert.equal(hbPersonal.status, 200);
  assert.equal(hbPersonal.json.target_hours, 6);

  const dev2 = (await call('POST', '/api/admin/devices', { token: admin, body: { label: 'Kasir Skew' } })).json.device;
  await hris('check_in', { user: { id: 109, email: 'rina.target@hrg.test', name: 'Rina Target' }, device_code: dev2.code, at: minutesAgo(10) });

  const hbDev = await call('POST', '/api/agent/heartbeat', { token: dev2.device_token, body: {} });
  assert.equal(hbDev.json.target_hours, 6);

  const skewStart = new Date(Date.now() - 10 * 60000 - 5000).toISOString(); // 5s early PC clock
  const skewAct = await call('POST', '/api/agent/activity', {
    token: dev2.device_token,
    body: { started_at: skewStart, ended_at: minutesAgo(5), active_seconds: 295, idle_seconds: 0, keystrokes: 5, mouse_moves: 5, foreground_app: 'excel' },
  });
  assert.equal(skewAct.status, 201);

  const tooEarlyStart = new Date(Date.now() - 10 * 60000 - 120000).toISOString(); // 2m before check-in -> rejected
  const dropped = await call('POST', '/api/agent/activity', {
    token: dev2.device_token,
    body: { started_at: tooEarlyStart, ended_at: minutesAgo(9), active_seconds: 60, idle_seconds: 0, keystrokes: 1, mouse_moves: 1, foreground_app: 'excel' },
  });
  assert.equal(dropped.json.dropped, 'no_session');
});

test('HRIS sync auto-provisions branch default PC and users, with branch check-in fallback', async () => {
  const signed = (method, path, bodyObj) => {
    const ts = Math.floor(Date.now() / 1000);
    const raw = bodyObj === undefined ? undefined : JSON.stringify(bodyObj);
    const sig = createHmac('sha256', SECRET).update(canon(ts, method, path, raw ?? '')).digest('hex');
    return call(method, path, {
      ...(raw !== undefined ? { raw } : {}),
      headers: { 'x-hrg-timestamp': String(ts), 'x-hrg-signature': sig },
    });
  };

  // Initial sync creates branch default PC + synced employee
  const s1 = await signed('POST', '/api/integration/hris/sync', {
    branches: [{ code: 'BDG99', name: 'Cabang Bandung', active: true, kiosk_url: 'http://localhost:8017/kiosk/qr/BDG99' }],
    users: [{ id: 501, name: 'Tari Operasional', email: 'tari@hrg.test', department: 'Cabang Bandung', position: 'Kasir', active: true }],
  });
  assert.equal(s1.status, 200);
  assert.equal(s1.json.branches_synced, 1);
  assert.equal(s1.json.users_synced, 1);

  const empBefore = await signed('GET', '/api/integration/hris/employees/501');
  assert.equal(empBefore.status, 200);
  assert.equal(empBefore.json.employee.name, 'Tari Operasional');
  assert.ok(empBefore.json.employee.agent_token);

  // Re-sync updates employee metadata without rotating personal agent_token
  const s2 = await signed('POST', '/api/integration/hris/sync', {
    branches: [{ code: 'BDG99', name: 'Cabang Bandung', active: true, kiosk_url: 'http://localhost:8017/kiosk/qr/BDG99' }],
    users: [{ id: 501, name: 'Tari Senior', email: 'tari@hrg.test', department: 'Cabang Bandung', position: 'Supervisor', active: true }],
  });
  assert.equal(s2.status, 200);
  const empAfter = await signed('GET', '/api/integration/hris/employees/501');
  assert.equal(empAfter.json.employee.name, 'Tari Senior');
  assert.equal(empAfter.json.employee.agent_token, empBefore.json.employee.agent_token);

  // Branch devices list includes the auto-created default PC, and HRIS can add a 2nd PC
  const devs1 = await signed('GET', '/api/integration/hris/branches/BDG99/devices');
  assert.equal(devs1.status, 200);
  assert.equal(devs1.json.devices.length, 1);
  assert.equal(devs1.json.devices[0].is_default, 1);
  const defaultDev = devs1.json.devices[0];

  const added = await signed('POST', '/api/integration/hris/branches/BDG99/devices', {
    label: 'Kasir 2 Bandung', kiosk_url: 'http://localhost:8017/kiosk/qr/BDG99',
  });
  assert.equal(added.status, 201);
  assert.equal(added.json.device.is_default, 0);

  // Check-in without device_code falls back to branch default shared computer
  const fb = await hris('check_in', {
    user: { id: 501, email: 'tari@hrg.test', name: 'Tari Senior' },
    branch_code: 'BDG99',
    at: minutesAgo(3),
  });
  assert.equal(fb.status, 200);
  assert.equal(fb.json.device_code, defaultDev.code);
  assert.equal(fb.json.fallback, true);

  // Heartbeat on default branch PC reports Tari Senior is active
  const hb = await call('POST', '/api/agent/heartbeat', { token: defaultDev.device_token, body: {} });
  assert.equal(hb.status, 200);
  assert.equal(hb.json.employee, 'Tari Senior');

  // Token regeneration works via HRIS integration endpoint
  const rot = await signed('POST', '/api/integration/hris/employees/501/token', {});
  assert.equal(rot.status, 200);
  assert.notEqual(rot.json.employee.agent_token, empBefore.json.employee.agent_token);
});

test('HRIS employee detail, timeline, website tracking, and category sync respect HMAC auth and productivity rules', async () => {
  const signed = (method, path, bodyObj) => {
    const ts = Math.floor(Date.now() / 1000);
    const raw = bodyObj === undefined ? undefined : JSON.stringify(bodyObj);
    const sig = createHmac('sha256', SECRET).update(canon(ts, method, path, raw ?? '')).digest('hex');
    return call(method, path, {
      ...(raw !== undefined ? { raw } : {}),
      headers: { 'x-hrg-timestamp': String(ts), 'x-hrg-signature': sig },
    });
  };

  // Unauthorized / bad signature rejected (SEC-01)
  const badCat = await call('GET', '/api/integration/hris/categories', {
    headers: { 'x-hrg-timestamp': String(Math.floor(Date.now() / 1000)), 'x-hrg-signature': '0'.repeat(64) },
  });
  assert.equal(badCat.status, 401);

  const empRes = await signed('GET', '/api/integration/hris/employees/501');
  const tok501 = empRes.json.employee.agent_token;

  // Send interval with website_domain and app_breakdown (browser chrome -> github.com productive + youtube.com unproductive)
  const ivRes = await call('POST', '/api/agent/activity', {
    token: tok501,
    body: {
      client_id: 'web-breakdown-test-001',
      hostname: 'WIN-TARI',
      started_at: minutesAgo(30),
      ended_at: minutesAgo(20),
      active_seconds: 600,
      idle_seconds: 0,
      keystrokes: 320,
      mouse_moves: 450,
      foreground_app: 'chrome',
      website_domain: 'github.com',
      app_breakdown: [
        { app_name: 'chrome', website_domain: 'github.com', active_seconds: 450 },
        { app_name: 'chrome', website_domain: 'youtube.com', active_seconds: 150 },
      ],
    },
  });
  assert.equal(ivRes.status, 201);

  const today = new Date().toISOString().slice(0, 10);
  const yesterday = new Date(Date.now() - 86400000).toISOString().slice(0, 10);
  const detail = await signed('GET', `/api/integration/hris/kpi/employee?hris_user_id=501&fromDate=${yesterday}&toDate=${today}`);
  assert.equal(detail.status, 200);
  assert.equal(detail.json.found, true);
  assert.equal(detail.json.summary.active_seconds, 600);
  assert.equal(detail.json.summary.productivity.productive, 450);
  assert.equal(detail.json.summary.productivity.unproductive, 150);
  assert.equal(detail.json.summary.top_websites[0].domain, 'github.com');
  assert.equal(detail.json.summary.top_websites[0].active_seconds, 450);
  assert.equal(detail.json.timeline.length, 1);
  assert.equal(detail.json.timeline[0].website_domain, 'github.com');

  // Re-categorize custom website via HRIS integration endpoint and verify summary reflects change
  const upd = await signed('POST', '/api/integration/hris/categories', { app_name: 'youtube.com', category: 'productive' });
  assert.equal(upd.status, 200);
  assert.equal(upd.json.category, 'productive');

  const catsList = await signed('GET', '/api/integration/hris/categories?q=youtube.com');
  assert.equal(catsList.status, 200);
  assert.equal(catsList.json.rows[0].kind, 'website');
  assert.equal(catsList.json.rows[0].category, 'productive');

  const detailAfter = await signed('GET', `/api/integration/hris/kpi/employee?hris_user_id=501&fromDate=${yesterday}&toDate=${today}`);
  assert.equal(detailAfter.json.summary.productivity.productive, 600);
  assert.equal(detailAfter.json.summary.productivity.unproductive, 0);
});

test('admin-added shared PC infers branch_code from kiosk_url and supports shift-change fallback', async () => {
  const sunriseRes = await call('POST', '/api/admin/devices', {
    token: admin,
    body: { label: 'PC Kasir Sunrise Padel', kiosk_url: 'https://hrd.hrgroup.id/kiosk/qr/SUNRISE' },
  });
  assert.equal(sunriseRes.status, 201);
  const sunrisePc = sunriseRes.json.device;
  assert.equal(sunrisePc.branch_code, 'SUNRISE');
  assert.equal(sunrisePc.is_default, 1);

  const pagi = { id: 601, email: 'pagi@sunrise.test', name: 'Staf Pagi' };
  const siang = { id: 602, email: 'siang@sunrise.test', name: 'Staf Siang' };

  const ciPagi = await hris('check_in', { user: pagi, branch_code: 'SUNRISE', at: minutesAgo(120) });
  assert.equal(ciPagi.json.device_code, sunrisePc.code);
  assert.equal((await call('POST', '/api/agent/heartbeat', { token: sunrisePc.device_token, body: {} })).json.employee, 'Staf Pagi');

  // Pergantian shift siang: absen masuk (baik lewat QR atau fallback cabang) langsung memindahkan PC ke Staf Siang
  const ciSiang = await hris('check_in', { user: siang, branch_code: 'SUNRISE', at: minutesAgo(2) });
  assert.equal(ciSiang.json.device_code, sunrisePc.code);
  assert.equal(ciSiang.json.changed, true);
  assert.equal((await call('POST', '/api/agent/heartbeat', { token: sunrisePc.device_token, body: {} })).json.employee, 'Staf Siang');
});

test('marking non-PC employee inactive via HRIS sync closes stray shared-PC session and ignores non-PC check-in', async () => {
  const sunriseRes = await call('POST', '/api/admin/devices', {
    token: admin,
    body: { label: 'PC Kasir 2 Sunrise', kiosk_url: 'https://hrd.hrgroup.id/kiosk/qr/SR2' },
  });
  const pc2 = sunriseRes.json.device;
  const ob = { id: 701, email: 'ob.sr2@sunrise.test', name: 'Andi OB' };
  const kasir = { id: 702, email: 'kasir.sr2@sunrise.test', name: 'Sari Kasir' };

  const signedSync = (users) => {
    const ts = Math.floor(Date.now() / 1000);
    const raw = JSON.stringify({ branches: [], users });
    const sig = createHmac('sha256', SECRET).update(canon(ts, 'POST', '/api/integration/hris/sync', raw)).digest('hex');
    return call('POST', '/api/integration/hris/sync', {
      raw,
      headers: { 'x-hrg-timestamp': String(ts), 'x-hrg-signature': sig },
    });
  };

  // Sebelumnya OB sempat tercatat di PC bersama
  await hris('check_in', { user: ob, device_code: pc2.code, at: minutesAgo(30) });
  assert.equal((await call('POST', '/api/agent/heartbeat', { token: pc2.device_token, body: {} })).json.employee, 'Andi OB');

  // Admin menandai jabatan OB = Non-PC -> sync mengirim active: false -> sesi OB di PC langsung tertutup
  const syncRes = await signedSync([{ id: ob.id, name: ob.name, email: ob.email, position: 'OB', active: false }]);
  assert.equal(syncRes.status, 200);
  assert.equal((await call('POST', '/api/agent/heartbeat', { token: pc2.device_token, body: {} })).json.employee, null);

  // Kasir check-in di PC2
  await hris('check_in', { user: kasir, device_code: pc2.code, at: minutesAgo(5) });
  assert.equal((await call('POST', '/api/agent/heartbeat', { token: pc2.device_token, body: {} })).json.employee, 'Sari Kasir');

  // Bila OB check-in lagi, diabaikan (employee_inactive) dan sesi Sari Kasir tetap utuh
  const obRetry = await hris('check_in', { user: ob, device_code: pc2.code, at: minutesAgo(1) });
  assert.equal(obRetry.json.ignored, 'employee_inactive');
  assert.equal((await call('POST', '/api/agent/heartbeat', { token: pc2.device_token, body: {} })).json.employee, 'Sari Kasir');
});
