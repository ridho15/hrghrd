import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, mkdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { DatabaseSync } from 'node:sqlite';
import { chromium } from '../../node_modules/playwright/index.mjs';

const __dirname = dirname(fileURLToPath(import.meta.url));
const ROOT = join(__dirname, '..');
const TMP = mkdtempSync(join(tmpdir(), 'hrghrd-e2e-'));
const DB = join(TMP, 'e2e.db');
const port = 34500 + Math.floor(Math.random() * 1000);
const base = `http://127.0.0.1:${port}`;
const SHOTS_DIR = process.env.QA_SHOTS_DIR || '';
if (SHOTS_DIR) mkdirSync(SHOTS_DIR, { recursive: true });

function startServer(dbPath, p) {
  return new Promise((res, fail) => {
    const child = spawn(process.execPath, ['--no-warnings', 'src/server.mjs'], {
      cwd: ROOT,
      env: { ...process.env, ADMIN_PASSWORD: 'admin123', DB_PATH: dbPath, PORT: String(p) },
      stdio: ['ignore', 'pipe', 'pipe'],
    });
    const t = setTimeout(() => fail(new Error('E2E server timeout')), 10000);
    child.stdout.on('data', d => { if (d.toString().includes('server on')) { clearTimeout(t); res(child); } });
    child.on('exit', c => { clearTimeout(t); fail(new Error('E2E server exited ' + c)); });
  });
}

async function stopServer(c) {
  if (!c || c.exitCode !== null) return;
  c.kill();
  await new Promise(r => c.once('exit', r));
}

async function shot(page, name) {
  if (!SHOTS_DIR) return;
  await page.screenshot({ path: join(SHOTS_DIR, name), fullPage: false });
}

let srv, browser;
let adminSession = null;
let seededEmpCount = 0;
let seededSampleEmp = null;

async function apiSeed(method, path, body, session) {
  const res = await fetch(base + path, {
    method,
    headers: {
      'content-type': 'application/json',
      ...(session ? { cookie: session.cookie, 'x-csrf-token': session.csrf } : {}),
    },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  return { status: res.status, json: await res.json().catch(() => ({})), headers: res.headers };
}

test.before(async () => {
  srv = await startServer(DB, port);
  const loginRes = await apiSeed('POST', '/api/login', { password: 'admin123' });
  assert.equal(loginRes.status, 200);
  adminSession = {
    cookie: (loginRes.headers.get('set-cookie') || '').split(';')[0],
    csrf: loginRes.json.csrf_token,
  };

  // Manager for RBAC QA-06
  await apiSeed('POST', '/api/admin/users', { username: 'mgr.qa', password: 'PasswordKuat123!', role: 'manager' }, adminSession);

  // Seed 22 employees for multi-page KPI & employee tests + TZ edge + XSS payload
  const fixtures = [
    { name: 'Ayu Pratiwi', department: 'Engineering', position: 'Staff IT', timezone: 'Asia/Jakarta', target_hours: 8 },
    { name: 'Zulham Jayapura', department: 'Operasional Timur', position: 'Koordinator', timezone: 'Asia/Jayapura', target_hours: 8 },
    { name: 'Nol Data Karyawan', department: 'Umum', position: 'Admin', timezone: 'Asia/Jakarta', target_hours: 8 },
    { name: '<img src=x onerror=alert(1)> Budi', department: 'QA', position: 'Tester', timezone: 'Asia/Jakarta', target_hours: 8 },
  ];
  for (let i = 1; i <= 18; i++) {
    fixtures.push({
      name: `Karyawan Paginasi ${String(i).padStart(2, '0')}`,
      department: i % 2 === 0 ? 'Cabang Barat' : 'Cabang Timur',
      position: 'Kasir',
      timezone: 'Asia/Jakarta',
      target_hours: 8,
    });
  }
  const created = [];
  for (const f of fixtures) {
    const r = await apiSeed('POST', '/api/admin/employees', f, adminSession);
    assert.equal(r.status, 201);
    created.push(r.json.employee);
  }
  seededEmpCount = created.length;
  seededSampleEmp = created[0]; // Ayu Pratiwi

  // Seed activity today for Ayu & edge TZ interval 17:30Z yesterday (00:30 WIB today) + Code usage
  const now = new Date();
  const todayWib = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta' }).format(now);
  const [yy, mm, dd] = todayWib.split('-').map(Number);
  const s1 = new Date(Date.UTC(yy, mm - 1, dd, 0, 30) - 7 * 3600e3); // 00:30 WIB = 17:30Z prev day
  const safeStart = s1 > new Date(Date.now() - 20 * 60e3) ? new Date(Date.now() - 35 * 60e3) : s1;
  const e1 = new Date(safeStart.getTime() + 600e3);
  const rAct = await fetch(base + '/api/agent/activity', {
    method: 'POST',
    headers: { 'content-type': 'application/json', authorization: `Bearer ${seededSampleEmp.agent_token}` },
    body: JSON.stringify({
      started_at: safeStart.toISOString(),
      ended_at: e1.toISOString(),
      active_seconds: 540,
      idle_seconds: 60,
      keystrokes: 220,
      mouse_moves: 450,
      foreground_app: 'code',
    }),
  });
  assert.equal(rAct.status, 201);

  // Submit a timesheet for Ayu so Approval queue has pending=1
  const rTs = await fetch(base + '/api/agent/timesheets', {
    method: 'POST',
    headers: { 'content-type': 'application/json', authorization: `Bearer ${seededSampleEmp.agent_token}` },
    body: JSON.stringify({ period_start: todayWib, period_end: todayWib, note: 'Lembur rilis SDLC' }),
  });
  assert.equal(rTs.status, 201);

  // Seed a shared device
  await apiSeed('POST', '/api/admin/devices', { label: 'PC Kasir Utama', branch_code: 'JKT01' }, adminSession);

  browser = await chromium.launch({ headless: true });
});

test.after(async () => {
  await browser?.close();
  await stopServer(srv);
  try { rmSync(TMP, { recursive: true, force: true }); } catch {}
});

test('E2E: Dashboard login, HttpOnly cookie, Combobox (QA-02/11/16) & XSS immunity (QA-09)', async () => {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const page = await ctx.newPage();
  const pageErrors = [];
  const nativeDialogs = [];
  page.on('pageerror', e => pageErrors.push(e.message));
  page.on('dialog', d => { nativeDialogs.push(d.message()); d.dismiss().catch(() => {}); });

  await page.goto(base, { waitUntil: 'networkidle' });
  await page.fill('#password', 'admin123');
  await page.click('#login-form button[type="submit"]');
  await page.waitForSelector('#app:not(.hidden)');

  // Verify HttpOnly cookie + empty sessionStorage (SEC-04 / QA-11)
  const cookies = await ctx.cookies();
  const sid = cookies.find(c => c.name === 'hrg_sid');
  assert.ok(sid && sid.httpOnly && sid.sameSite === 'Lax', 'hrg_sid cookie must be HttpOnly + SameSite=Lax');
  const ssLen = await page.evaluate(() => window.sessionStorage.length);
  assert.equal(ssLen, 0, 'sessionStorage must stay empty');

  // Combobox search empty state then keyboard pick (QA-02)
  await page.click('#emp-search');
  await page.fill('#emp-search', 'zzznonexistent');
  await page.waitForFunction(() => document.querySelector('#emp-listbox .combobox-state')?.textContent?.includes('Karyawan tidak ditemukan'));

  await page.click('#emp-clear');
  await page.fill('#emp-search', 'Zulham');
  await page.waitForFunction(() => {
    const opts = document.querySelectorAll('#emp-listbox .combobox-opt');
    return opts.length === 1 && opts[0].textContent.includes('Zulham');
  });
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => document.querySelector('#page-sub')?.textContent?.includes('Zulham Jayapura'));

  // Select Ayu (which has 00:30 WIB interval today) and verify metrics & zero NaN/null (QA-16)
  await page.click('#emp-search');
  await page.fill('#emp-search', 'Ayu Pratiwi');
  await page.waitForSelector('#emp-listbox .combobox-opt');
  await page.click('#emp-listbox .combobox-opt');
  await page.waitForFunction(() => document.querySelector('#page-sub')?.textContent?.includes('Ayu Pratiwi'));
  const viewText = await page.textContent('#view');
  assert.doesNotMatch(viewText, /\b(NaN|undefined|Invalid Date|null)\b/);

  await shot(page, '01_tracker_combobox.png');
  assert.equal(nativeDialogs.length, 0, 'XSS or native dialogs must never fire');
  assert.equal(pageErrors.length, 0, `No JS runtime errors: ${pageErrors.join('; ')}`);
  await ctx.close();
});

test('E2E: Pagination, debounced search, URL sync & DB/CSV/HTML reconciliation (QA-01/14/15)', async () => {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const page = await ctx.newPage();
  await page.goto(base, { waitUntil: 'networkidle' });
  await page.fill('#password', 'admin123');
  await page.click('#login-form button[type="submit"]');
  await page.waitForSelector('#app:not(.hidden)');

  // Open Ringkasan KPI
  await page.click('.tabs-top [data-tab="summary"]');
  await page.waitForSelector('#sum-list-wrap .pager');
  const pagerText1 = await page.textContent('#sum-list-wrap .pager');
  assert.match(pagerText1, new RegExp(`Menampilkan 1–15 dari ${seededEmpCount}`));

  // Next page + verify URL sync
  await page.click('#sum-list-wrap .pager-next');
  await page.waitForFunction(() => new URLSearchParams(window.location.search).get('sumPage') === '2');
  const pagerText2 = await page.textContent('#sum-list-wrap .pager');
  assert.match(pagerText2, new RegExp(`Menampilkan 16–${seededEmpCount} dari ${seededEmpCount}`));

  // Debounced search -> reload persistence -> CSV/HTML consistency
  await page.fill('#sum-q', 'Ayu Pratiwi');
  await page.waitForFunction(() => new URLSearchParams(window.location.search).get('sumQ') === 'Ayu Pratiwi');
  await page.reload({ waitUntil: 'networkidle' });
  await page.waitForSelector('#sum-list-wrap .list');
  assert.match(await page.textContent('#sum-list-wrap'), /Ayu Pratiwi/);
  const scoreUi = Number(await page.textContent('#sum-list-wrap .score'));
  const toDateUi = await page.inputValue('#day');
  const fromDateUi = new Date(Date.parse(`${toDateUi}T00:00:00Z`) - 6 * 86400e3).toISOString().slice(0, 10);
  const uiApiRes = await page.evaluate(async ({ from, to }) => {
    const r = await fetch(`/api/admin/kpi?fromDate=${encodeURIComponent(from)}&toDate=${encodeURIComponent(to)}&q=Ayu%20Pratiwi`, { credentials: 'same-origin' });
    return { status: r.status, json: await r.json() };
  }, { from: fromDateUi, to: toDateUi });
  assert.equal(uiApiRes.status, 200);
  const ayuSummaryApi = uiApiRes.json.employees.find(e => e.employee.name === 'Ayu Pratiwi');
  assert.ok(ayuSummaryApi, 'Ayu Pratiwi must appear in summary API');
  assert.equal(scoreUi, Math.round(ayuSummaryApi.kpi.score), 'Summary UI score must match API score');

  // Reconcile against CSV and Print HTML report + SQLite direct count
  const db = new DatabaseSync(DB);
  const dbCount = db.prepare('SELECT COUNT(*) AS n FROM employees WHERE active = 1').get().n;
  db.close();
  assert.equal(dbCount, seededEmpCount);

  const rangeApiRes = await page.evaluate(async () => {
    const r = await fetch('/api/admin/kpi?fromDate=2026-01-01&toDate=2026-12-31&q=Ayu%20Pratiwi', { credentials: 'same-origin' });
    return { status: r.status, json: await r.json() };
  });
  assert.equal(rangeApiRes.status, 200);
  const ayuRangeApi = rangeApiRes.json.employees.find(e => e.employee.name === 'Ayu Pratiwi');
  assert.equal(ayuRangeApi.working_seconds, 600);
  assert.equal(ayuRangeApi.keystrokes, 220);
  assert.equal(ayuRangeApi.mouse_moves, 450);

  const csvRes = await page.evaluate(async () => {
    const r = await fetch('/api/admin/export/kpi.csv?fromDate=2026-01-01&toDate=2026-12-31', { credentials: 'same-origin' });
    return { status: r.status, text: await r.text() };
  });
  assert.equal(csvRes.status, 200);
  assert.ok(csvRes.text.includes("'=alert") || csvRes.text.includes('<img'), 'CSV loaded cleanly');
  const csvAyuLine = csvRes.text.split(/\r?\n/).find(l => l.startsWith('Ayu Pratiwi,'));
  assert.ok(csvAyuLine, 'CSV must contain Ayu Pratiwi row');
  const csvCols = csvAyuLine.split(',');
  assert.equal(csvCols[4], '00:10:00');
  assert.equal(Number(csvCols[10]), ayuRangeApi.keystrokes);
  assert.equal(Number(csvCols[11]), ayuRangeApi.mouse_moves);
  assert.equal(Number(csvCols[15]), ayuRangeApi.kpi.score);

  const repRes = await page.evaluate(async () => {
    const r = await fetch('/api/admin/report?fromDate=2026-01-01&toDate=2026-12-31', { credentials: 'same-origin' });
    return { status: r.status, text: await r.text() };
  });
  assert.equal(repRes.status, 200);
  const ayuRowMatch = repRes.text.match(/<tr>[\s\S]*?Ayu Pratiwi[\s\S]*?<\/tr>/);
  assert.ok(ayuRowMatch, 'HTML report must contain Ayu Pratiwi table row');
  assert.ok(ayuRowMatch[0].includes('0:10'), 'HTML report working time must match');
  assert.ok(ayuRowMatch[0].includes('220'), 'HTML report keystrokes must match');
  assert.ok(ayuRowMatch[0].includes('450'), 'HTML report mouse moves must match');
  assert.ok(ayuRowMatch[0].includes(`>${Math.round(ayuRangeApi.kpi.score)}<`), 'HTML report score must match API/CSV');
  assert.ok(scoreUi >= 0 && scoreUi <= 100);

  await shot(page, '02_summary_search_pagination.png');
  await ctx.close();
});

test('E2E: Confirm Modal A11y (Esc + Focus Trap), Approval & Audit Reconciliation (QA-04/05/13/14)', async () => {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const page = await ctx.newPage();
  await page.goto(base, { waitUntil: 'networkidle' });
  await page.fill('#password', 'admin123');
  await page.click('#login-form button[type="submit"]');
  await page.waitForSelector('#app:not(.hidden)');

  await page.click('.tabs-top [data-tab="approval"]');
  await page.waitForSelector('.ts-ok');

  // Verify badge count equals SQLite pending count
  const db = new DatabaseSync(DB);
  const dbPending = db.prepare("SELECT COUNT(*) AS n FROM timesheets WHERE status='submitted'").get().n;
  const badgeText = await page.textContent('.tabs-top .tab-count');
  assert.equal(Number(badgeText), dbPending);

  // Open ConfirmModal on Setujui
  await page.fill('.ts-rnote', 'Disetujui QA E2E');
  await page.click('.ts-ok');
  await page.waitForSelector('.modal-backdrop [role="alertdialog"]');
  const modalText = await page.textContent('.modal-card');
  assert.match(modalText, /Ayu Pratiwi/);
  await shot(page, '03_confirm_modal_a11y.png');

  // Body scroll lock & Tab focus trap
  assert.equal(await page.evaluate(() => document.body.style.overflow), 'hidden');
  await page.keyboard.press('Tab');
  assert.equal(await page.evaluate(() => document.activeElement?.id), 'modal-confirm');
  await page.keyboard.press('Tab');
  assert.equal(await page.evaluate(() => document.activeElement?.id), 'modal-cancel');

  // Escape cancels cleanly without mutation
  await page.keyboard.press('Escape');
  await page.waitForSelector('.modal-backdrop', { state: 'detached' });
  assert.equal(db.prepare("SELECT status FROM timesheets WHERE note='Lembur rilis SDLC'").get().status, 'submitted');

  // Reopen & Confirm approve
  await page.click('.ts-ok');
  await page.waitForSelector('#modal-confirm');
  await page.click('#modal-confirm');
  await page.waitForSelector('.modal-backdrop', { state: 'detached' });
  await page.waitForSelector('#alert-region .alert-ok');

  assert.equal(db.prepare("SELECT status FROM timesheets WHERE note='Lembur rilis SDLC'").get().status, 'approved');
  assert.ok(db.prepare("SELECT COUNT(*) AS n FROM audit_logs WHERE action='timesheet_approved'").get().n >= 1);
  db.close();
  await ctx.close();
});

test('E2E: Alert deduplication, Submit Lock, Friendly Errors & Session Expiry Recovery (QA-03/07/17)', async () => {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const page = await ctx.newPage();
  await page.goto(base, { waitUntil: 'networkidle' });
  await page.fill('#password', 'admin123');
  await page.click('#login-form button[type="submit"]');
  await page.waitForSelector('#app:not(.hidden)');

  await page.click('.tabs-top [data-tab="settings"]');
  await page.waitForSelector('#alert-form');

  // Rapidly submit SSRF local webhook 3 times -> deduplicated alert (1 box, no HTTP code)
  await page.fill('#wh', 'http://127.0.0.1:9000/hook');
  await page.click('#alert-save');
  await page.waitForSelector('#alert-region .alert-danger');
  await page.click('#alert-save');
  await page.waitForTimeout(100);
  await page.click('#alert-save');
  await page.waitForFunction(() => document.querySelectorAll('#alert-region .alert-danger').length === 1);
  await page.waitForSelector('#alert-save:not([disabled])');
  const countBadge = await page.textContent('#alert-region .alert-count');
  assert.ok(countBadge && countBadge.includes('×'), 'Repeated alert increments counter instead of stacking');
  const alertTxt = await page.textContent('#alert-region');
  assert.doesNotMatch(alertTxt, /\b(400|401|403|404|422|500|SQL|JSON)\b/);
  await shot(page, '04_settings_alert_dedup.png');

  // QA-07: Delete session in SQLite while on Summary with filter -> trigger action -> graceful expiry + filter preserved
  await page.click('.tabs-top [data-tab="summary"]');
  await page.fill('#sum-q', 'Zulham');
  await page.waitForFunction(() => new URLSearchParams(window.location.search).get('sumQ') === 'Zulham');

  const db = new DatabaseSync(DB);
  db.prepare('DELETE FROM sessions').run();
  db.close();

  await page.click('#csv-dl');
  await page.waitForSelector('#login:not(.hidden)');
  await page.waitForSelector('#alert-region .alert-warn');
  assert.match(await page.textContent('#alert-region'), /Sesi Anda sudah berakhir/);
  assert.match(page.url(), /sumQ=Zulham/);

  // Re-login restores Summary + Zulham filter automatically
  await page.fill('#password', 'admin123');
  await page.click('#login-form button[type="submit"]');
  await page.waitForSelector('#app:not(.hidden)');
  await page.waitForSelector('#sum-list-wrap');
  assert.equal(await page.inputValue('#sum-q'), 'Zulham');
  await ctx.close();
});

test('E2E: Manager RBAC (QA-06), Employee Portal /me.html (QA-10), & Mobile Responsive Layout', async () => {
  // Manager RBAC
  const mgrCtx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const mgrPage = await mgrCtx.newPage();
  await mgrPage.goto(base, { waitUntil: 'networkidle' });
  await mgrPage.fill('#username', 'mgr.qa');
  await mgrPage.fill('#password', 'PasswordKuat123!');
  await mgrPage.click('#login-form button[type="submit"]');
  await mgrPage.waitForSelector('#app:not(.hidden)');

  await mgrPage.click('.tabs-top [data-tab="settings"]');
  await mgrPage.waitForSelector('#cat-title');
  assert.equal(await mgrPage.locator('#emp-form').count(), 0, 'Manager must not see admin employee form');
  assert.equal(await mgrPage.locator('#dev-form').count(), 0, 'Manager must not see admin device form');
  assert.equal(await mgrPage.locator('#user-form').count(), 0, 'Manager must not see admin user form');
  await shot(mgrPage, '05_manager_rbac.png');

  // Direct API mutation from manager browser context returns 403 friendly error
  const blocked = await mgrPage.evaluate(async () => {
    const r = await fetch('/api/admin/settings', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ offline_threshold_min: 10 }),
    });
    return { status: r.status, body: await r.json() };
  });
  assert.equal(blocked.status, 403);
  assert.doesNotMatch(blocked.body.error, /403|admin only/i);
  await mgrCtx.close();

  // Portal /me.html
  const empCtx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const empPage = await empCtx.newPage();
  await empPage.goto(`${base}/me.html`, { waitUntil: 'networkidle' });
  await empPage.fill('#token', seededSampleEmp.agent_token);
  await empPage.click('#login-form button[type="submit"]');
  await empPage.waitForSelector('#app:not(.hidden)');
  await empPage.waitForSelector('#ts-section .list');
  assert.match(await empPage.textContent('#page-sub'), /Ayu Pratiwi/);
  const meCookies = await empCtx.cookies();
  assert.ok(meCookies.some(c => c.name === 'hrg_me_sid' && c.httpOnly));
  await shot(empPage, '06_portal_me.png');
  await empCtx.close();

  // Mobile layout check (390x844)
  const mobCtx = await browser.newContext({ viewport: { width: 390, height: 844 } });
  const mobPage = await mobCtx.newPage();
  await mobPage.goto(base, { waitUntil: 'networkidle' });
  await mobPage.fill('#password', 'admin123');
  await mobPage.click('#login-form button[type="submit"]');
  await mobPage.waitForSelector('#app:not(.hidden)');
  await mobPage.waitForSelector('.tabs-bottom:not(.hidden)');
  const overflow = await mobPage.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
  assert.equal(overflow, false, 'Mobile layout must have zero horizontal overflow');
  await shot(mobPage, '07_mobile_responsive.png');
  await mobCtx.close();
});
