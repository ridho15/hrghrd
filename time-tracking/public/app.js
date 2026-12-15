// Time Tracking dashboard (admin / manager).
// Vanilla ES modules, strict CSP (zero inline handlers), all dynamic text escaped via esc().
import { $, $$, esc } from './ui/dom.js';
import { pushAlert, clearAlerts, withSubmitLock } from './ui/alert.js';
import { openConfirmModal } from './ui/confirm.js';
import { mountEmployeeCombobox } from './ui/combobox.js';
import { debounce, renderPaginationHtml, bindPagination, readUrlState, syncUrlState } from './ui/pagination.js';

let LOGGED_IN = false;
let CSRF_TOKEN = null;
let DEFAULT_PW = false;
let ROLE = 'manager';
let USERNAME = '';
let EMPLOYEES = [];
let PENDING = 0;
let combobox = null;

const urlInit = readUrlState();
let TAB = ['tracker', 'summary', 'activity', 'approval', 'settings'].includes(urlInit.tab) ? urlInit.tab : 'tracker';
const STATE = {
  empId: urlInit.emp,
  day: urlInit.day,
  summaryRange: null,
  sumQ: urlInit.sumQ,
  sumSort: urlInit.sumSort,
  sumPage: urlInit.sumPage,
  tsStatus: urlInit.tsStatus,
  tsQ: urlInit.tsQ,
  tsPage: urlInit.tsPage,
  empQ: urlInit.empQ,
  empPage: urlInit.empPage,
  devQ: urlInit.devQ,
  devPage: urlInit.devPage,
  catQ: urlInit.catQ,
  catFilter: urlInit.catFilter,
  catPage: urlInit.catPage,
};

function pushStateToUrl() {
  syncUrlState({
    tab: TAB,
    emp: STATE.empId,
    day: STATE.day,
    sumQ: STATE.sumQ,
    sumSort: STATE.sumSort,
    sumPage: STATE.sumPage,
    tsStatus: STATE.tsStatus,
    tsQ: STATE.tsQ,
    tsPage: STATE.tsPage,
    empQ: STATE.empQ,
    empPage: STATE.empPage,
    devQ: STATE.devQ,
    devPage: STATE.devPage,
    catQ: STATE.catQ,
    catFilter: STATE.catFilter,
    catPage: STATE.catPage,
  });
}

// ---------- formatting ----------
const nf = (n) => new Intl.NumberFormat('id-ID').format(Math.round(n || 0));
const pct = (x) => `${Math.round(x || 0)}%`;
const hm = (sec) => { sec = Math.round(sec || 0); return `${Math.floor(sec / 3600)}:${String(Math.floor(sec % 3600 / 60)).padStart(2, '0')}`; };
const mins = (sec) => `${Math.round((sec || 0) / 60)} mnt`;
const durLabel = (m) => m >= 60 ? `${Math.floor(m / 60)} jam${m % 60 ? ` ${m % 60} mnt` : ''}` : `${m} mnt`;
const initials = (n) => String(n || '?').trim().split(/\s+/).slice(0, 2).map(w => w[0]).join('').toUpperCase();
const isLow = (score) => score < 50;

const APP_NAMES = {
  code: 'VS Code', excel: 'Excel', winword: 'Word', powerpnt: 'PowerPoint', outlook: 'Outlook',
  onenote: 'OneNote', msedge: 'Edge', chrome: 'Chrome', firefox: 'Firefox', 'ms-teams': 'Teams', teams: 'Teams',
  slack: 'Slack', figma: 'Figma', explorer: 'File Explorer', acrord32: 'Acrobat Reader', devenv: 'Visual Studio',
  whatsapp: 'WhatsApp', zoom: 'Zoom', notepad: 'Notepad', 'notepad++': 'Notepad++', windowsterminal: 'Terminal',
};
function appName(p) {
  if (!p) return 'Tidak tercatat';
  const known = APP_NAMES[p.toLowerCase()];
  if (known) return known;
  return p === p.toLowerCase() || p === p.toUpperCase() ? p.charAt(0).toUpperCase() + p.slice(1).toLowerCase() : p;
}
const periodLabel = (a, b) => {
  const f = (d, withYear) => dayLabel(d, withYear ? { day: 'numeric', month: 'short', year: 'numeric' } : { day: 'numeric', month: 'short' });
  return `${f(a, a.slice(0, 4) !== b.slice(0, 4))} sampai ${f(b, true)}`;
};

function safeTz(tz) { try { new Intl.DateTimeFormat('en', { timeZone: tz }); return tz; } catch { return 'UTC'; } }
const TZ_ABBR = { 'Asia/Jakarta': 'WIB', 'Asia/Makassar': 'WITA', 'Asia/Jayapura': 'WIT' };
const tzLabel = (tz) => TZ_ABBR[tz] ? `${TZ_ABBR[tz]} (${tz})` : tz;
const tzOf = (empId) => safeTz(EMPLOYEES.find(e => e.id === empId)?.timezone || 'UTC');
const hmTz = (iso, tz) => new Intl.DateTimeFormat('en-GB', { timeZone: tz, hour: '2-digit', minute: '2-digit', hour12: false }).format(new Date(iso));
const hourTz = (iso, tz) => Number(new Intl.DateTimeFormat('en-GB', { timeZone: tz, hour: '2-digit', hour12: false }).format(new Date(iso))) % 24;
const todayLocal = () => new Intl.DateTimeFormat('en-CA').format(new Date());
const addDays = (d, n) => { const [y, m, dd] = d.split('-').map(Number); return new Date(Date.UTC(y, m - 1, dd + n)).toISOString().slice(0, 10); };
const dayLabel = (d, opts = { weekday: 'long', day: 'numeric', month: 'short' }) =>
  new Date(d + 'T00:00:00Z').toLocaleDateString('id-ID', { ...opts, timeZone: 'UTC' });
const fmtWhen = (iso) => iso ? new Date(iso).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' }) : '';

const AGENT_STATUS = {
  online: ['Online', 'status-ok'], paused: ['Dijeda', 'status-warn'],
  offline: ['Offline', 'status-bad'], none: ['Agent belum terpasang', 'status-none'],
};
const TS_STATUS = { submitted: ['Menunggu', 'status-warn'], approved: ['Disetujui', 'status-ok'], rejected: ['Ditolak', 'status-bad'] };
const statusLabel = ([text, cls]) => `<span class="status ${cls}">${esc(text)}</span>`;

// ---------- API ----------
const NET_ERR = 'Tidak bisa terhubung saat ini. Periksa koneksi jaringan Anda, lalu klik Coba lagi.';

class ApiError extends Error {
  constructor(message, referenceCode = null) {
    super(message);
    this.referenceCode = referenceCode;
  }
}

async function api(path, opts = {}) {
  const res = await fetch(path, {
    ...opts,
    credentials: 'same-origin',
    headers: {
      'content-type': 'application/json',
      ...(CSRF_TOKEN ? { 'x-csrf-token': CSRF_TOKEN } : {}),
      ...(opts.headers || {}),
    },
  }).catch(() => { throw new ApiError(NET_ERR); });

  const data = await res.json().catch(() => ({}));
  if (res.status === 401 && !path.startsWith('/api/login')) {
    const wasLoggedIn = LOGGED_IN;
    logout(true);
    const msg = data.error || 'Sesi Anda sudah berakhir. Demi keamanan, silakan masuk kembali — pilihan filter Anda tetap tersimpan.';
    if (wasLoggedIn) pushAlert({ key: 'auth:expired:dashboard', kind: 'warn', title: 'Sesi Anda sudah berakhir', message: msg });
    throw new ApiError(msg);
  }
  if (!res.ok) throw new ApiError(data.error || 'Permintaan belum dapat diproses. Silakan coba lagi.', data.reference_code || null);
  return data;
}

async function apiRaw(path) {
  const res = await fetch(path, { credentials: 'same-origin' }).catch(() => { throw new ApiError(NET_ERR); });
  if (res.status === 401) {
    const wasLoggedIn = LOGGED_IN;
    logout(true);
    const msg = 'Sesi Anda sudah berakhir. Demi keamanan, silakan masuk kembali.';
    if (wasLoggedIn) pushAlert({ key: 'auth:expired:dashboard', kind: 'warn', title: 'Sesi Anda sudah berakhir', message: msg });
    throw new ApiError(msg);
  }
  if (!res.ok) {
    const data = await res.json().catch(() => ({}));
    throw new ApiError(data.error || 'Berkas gagal disiapkan. Silakan coba lagi.', data.reference_code || null);
  }
  return res;
}

function showAppError(key, err, title = 'Terjadi kendala') {
  pushAlert({ key, kind: 'danger', title, message: err.message, referenceCode: err.referenceCode || null });
}

// ---------- navigation ----------
const ICON = {
  tracker: '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 2.5M9.5 2h5"/>',
  summary: '<path d="M5 20V12M12 20V4M19 20v-6"/>',
  activity: '<path d="M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01"/>',
  approval: '<path d="M9 12l2 2 4-4"/><rect x="4" y="4" width="16" height="16" rx="3"/>',
  settings: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
};
const SCREENS = {
  tracker:  { nav: 'Tracker',    title: 'Tracker harian' },
  summary:  { nav: 'Ringkasan',  title: 'Ringkasan KPI' },
  activity: { nav: 'Rincian',    title: 'Rincian aktivitas' },
  approval: { nav: 'Approval',   title: 'Approval timesheet' },
  settings: { nav: 'Pengaturan', title: 'Pengaturan' },
};

function renderNav() {
  const html = `<ul>${Object.entries(SCREENS).map(([key, s]) => `
    <li><button type="button" class="tab" data-tab="${key}" ${key === TAB ? 'aria-current="page"' : ''}>
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICON[key]}</svg>
      <span>${s.nav}</span>
      ${key === 'approval' && PENDING > 0 ? `<span class="tab-count" aria-label="${PENDING} menunggu">${PENDING}</span>` : ''}
    </button></li>`).join('')}</ul>`;
  $$('[data-nav]').forEach(nav => {
    nav.innerHTML = html;
    $$('.tab', nav).forEach(btn => btn.addEventListener('click', () => go(btn.dataset.tab)));
  });
}

function go(tab) {
  TAB = tab;
  pushStateToUrl();
  renderNav();
  render();
  window.scrollTo({ top: 0 });
}

function showApp(show) {
  $('#app').classList.toggle('hidden', !show);
  $('#login').classList.toggle('hidden', show);
  $('#session').classList.toggle('hidden', !show);
  $$('[data-nav]').forEach(n => n.classList.toggle('hidden', !show));
  if (!show) {
    $('#page-title').textContent = 'Masuk';
    $('#page-sub').textContent = '';
    $('#page-actions').innerHTML = '';
    $('#notices').innerHTML = '';
  }
}

function logout(preserveFilters = false) {
  if (LOGGED_IN && !preserveFilters) {
    fetch('/api/logout', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { ...(CSRF_TOKEN ? { 'x-csrf-token': CSRF_TOKEN } : {}) },
    }).catch(() => {});
    clearAlerts();
  }
  LOGGED_IN = false;
  CSRF_TOKEN = null;
  DEFAULT_PW = false;
  PENDING = 0;
  EMPLOYEES = [];
  if (!preserveFilters) {
    TAB = 'tracker';
    STATE.empId = null;
    STATE.day = null;
    STATE.summaryRange = null;
    STATE.sumQ = ''; STATE.sumSort = 'score_asc'; STATE.sumPage = 1;
    STATE.tsStatus = ''; STATE.tsQ = ''; STATE.tsPage = 1;
    STATE.empQ = ''; STATE.empPage = 1;
    STATE.devQ = ''; STATE.devPage = 1;
    STATE.catQ = ''; STATE.catFilter = ''; STATE.catPage = 1;
    window.history.replaceState(null, '', window.location.pathname);
  }
  $('#view').innerHTML = '';
  showApp(false);
  $('#username').focus();
}
$('#logout-btn').addEventListener('click', () => logout(false));

// ---------- login ----------
const pwInput = $('#password');
const pwToggle = $('#toggle-pw');
if (pwToggle && pwInput) {
  pwToggle.addEventListener('click', () => {
    const show = pwInput.type === 'password';
    pwInput.type = show ? 'text' : 'password';
    pwToggle.textContent = show ? 'Sembunyi' : 'Lihat';
    pwToggle.setAttribute('aria-pressed', show ? 'true' : 'false');
    pwToggle.setAttribute('aria-label', show ? 'Sembunyikan password' : 'Tampilkan password');
  });
}

$('#login-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const err = $('#login-error');
  err.textContent = '';
  const btn = $('button[type=submit]', e.currentTarget);
  await withSubmitLock(btn, async () => {
    try {
      const { csrf_token, default_password } = await api('/api/login', {
        method: 'POST',
        body: JSON.stringify({ username: $('#username').value.trim() || undefined, password: $('#password').value }),
      });
      LOGGED_IN = true;
      CSRF_TOKEN = csrf_token;
      DEFAULT_PW = Boolean(default_password);
      $('#password').value = '';
      clearAlerts();
      showApp(true);
      await boot();
    } catch (ex) { err.textContent = ex.message; }
  });
});

// ---------- boot & employee combobox ----------
async function fetchActiveEmployees(q = '') {
  const params = new URLSearchParams({ active: '1', limit: '25', page: '1' });
  if (q && q.trim()) params.set('q', q.trim());
  const { employees } = await api(`/api/admin/employees?${params}`);
  return employees;
}

function ensureCombobox() {
  const wrap = $('#emp-combobox-wrap');
  if (!wrap) return;
  if (!EMPLOYEES.some(e => e.id === STATE.empId)) STATE.empId = EMPLOYEES[0]?.id ?? null;
  const selected = EMPLOYEES.find(e => e.id === STATE.empId) || null;
  if (!combobox) {
    combobox = mountEmployeeCombobox(wrap, {
      fetchEmployees: fetchActiveEmployees,
      initialSelected: selected,
      onSelect: (emp) => {
        if (!EMPLOYEES.some(x => x.id === emp.id)) EMPLOYEES.push(emp);
        STATE.empId = emp.id;
        pushStateToUrl();
        render();
      },
    });
  } else {
    combobox.setSelected(selected);
  }
}

async function reloadEmployees() {
  EMPLOYEES = await fetchActiveEmployees('');
  ensureCombobox();
}

async function boot() {
  const me = await api('/api/admin/me');
  LOGGED_IN = true;
  CSRF_TOKEN = me.csrf_token;
  DEFAULT_PW = Boolean(me.default_password);
  ROLE = me.role;
  USERNAME = me.username;
  const roleName = ROLE === 'admin' ? 'Admin' : 'Manajer';
  $('#session-user').textContent = USERNAME.toLowerCase() === roleName.toLowerCase() ? roleName : `${USERNAME} (${roleName})`;

  await reloadEmployees();
  if (STATE.empId && !EMPLOYEES.some(e => e.id === STATE.empId)) {
    try {
      const { employees: match } = await api(`/api/admin/employees?active=1&limit=100`);
      for (const e of match) if (!EMPLOYEES.some(x => x.id === e.id)) EMPLOYEES.push(e);
    } catch {}
    ensureCombobox();
  }

  STATE.day = STATE.day || todayLocal();
  $('#day').value = STATE.day;
  $('#day').max = todayLocal();
  $('#day').onchange = () => {
    STATE.day = $('#day').value || todayLocal();
    pushStateToUrl();
    render();
  };

  pushStateToUrl();
  showApp(true);
  renderNav();
  render();
  refreshNotices();
  refreshPending();
  if (!window.__pollTimer) window.__pollTimer = setInterval(() => { if (LOGGED_IN) { refreshNotices(); refreshPending(); } }, 60000);
}

async function refreshNotices() {
  const tab = TAB;
  const parts = [];
  if (tab === 'settings' && DEFAULT_PW)
    parts.push(`<div class="notice notice-warn" role="status"><p><b>Password admin masih bawaan.</b>
      Ganti lewat pengaturan kata sandi di server sebelum dashboard dipakai penuh.</p></div>`);
  if (tab === 'tracker' || tab === 'summary') {
    try {
      const { offline, threshold_min } = await api('/api/admin/alerts');
      if (offline.length) {
        const names = offline.slice(0, 3).map(o => `${esc(o.name)} (${durLabel(o.offline_minutes)})`).join(', ');
        const more = offline.length > 3 ? `, dan ${offline.length - 3} lainnya` : '';
        parts.unshift(`<div class="notice notice-danger" role="status"><p><b>${offline.length} agent offline</b>
          lebih dari ${Number(threshold_min)} menit: ${names}${more}.</p></div>`);
      }
    } catch {}
  }
  if (tab === TAB) $('#notices').innerHTML = parts.join('');
}

async function refreshPending() {
  try {
    const { pending } = await api('/api/admin/timesheets?status=submitted&limit=1');
    if (pending !== PENDING) { PENDING = pending; renderNav(); }
  } catch {}
}

// ---------- render dispatcher ----------
let renderSeq = 0;
const afterRender = {};
async function render() {
  const view = $('#view');
  const seq = ++renderSeq;
  const screen = SCREENS[TAB];
  $('#page-title').textContent = screen.title;
  $('#page-sub').textContent = '';
  $('#page-actions').innerHTML = '';
  $('#filters').classList.toggle('hidden', !(TAB === 'tracker' || TAB === 'activity'));
  $('#notices').innerHTML = '';
  refreshNotices();
  view.setAttribute('aria-busy', 'true');
  view.innerHTML = `<p class="state" role="status">Memuat ${esc(screen.title.charAt(0).toLowerCase() + screen.title.slice(1))}…</p>`;
  try {
    const html = await {
      tracker: renderTracker,
      summary: renderSummary,
      activity: renderActivity,
      approval: renderApproval,
      settings: renderSettings,
    }[TAB]();
    if (seq !== renderSeq) return;
    view.innerHTML = html;
    afterRender[TAB]?.(view);
  } catch (err) {
    if (seq !== renderSeq) return;
    view.innerHTML = `<div class="state" role="alert"><b>Data gagal dimuat.</b>${esc(err.message)}
      <br><button type="button" class="btn btn-secondary" id="retry">Coba lagi</button></div>`;
    $('#retry').addEventListener('click', render);
  } finally {
    if (seq === renderSeq) view.removeAttribute('aria-busy');
  }
}

const noEmployees = () => `<div class="state"><b>Belum ada karyawan aktif.</b>${ROLE === 'admin'
  ? 'Tambahkan karyawan di Pengaturan atau sinkronkan dari HRIS.'
  : 'Minta admin menambahkan karyawan di Pengaturan.'}</div>`;

// ---------- Tracker ----------
async function renderTracker() {
  if (!STATE.empId) return noEmployees();
  const tz = tzOf(STATE.empId);
  const { summary: s, timeline } = await api(`/api/admin/employees/${STATE.empId}/timeline?fromDate=${STATE.day}&toDate=${STATE.day}`);
  const targetH = s.employee.target_hours || 8;
  const toTarget = Math.min(100, s.working_seconds / (targetH * 3600) * 100);
  $('#page-sub').textContent = `${s.employee.name}, ${dayLabel(STATE.day)}`;
  return `
    <div class="tracker-grid">
      <div>
        <section class="panel focus" aria-labelledby="focus-label">
          <h2 class="focus-label" id="focus-label">Waktu kerja, ${esc(dayLabel(STATE.day))}</h2>
          <p class="focus-value num">${hm(s.working_seconds)}<small>jam</small></p>
          <div class="rule rule-focal" role="img" aria-label="${pct(toTarget)} dari target ${targetH} jam"><span style="width:${toTarget}%"></span></div>
          <p class="focus-meta"><span class="num">${pct(toTarget)} dari target ${targetH} jam</span><span>${esc(tzLabel(tz))}</span></p>
          <dl class="metrics">
            <div class="metric"><dt>Waktu aktif</dt><dd class="num">${pct(s.kpi.activityPct)}</dd><dd class="metric-note">sisanya idle</dd></div>
            <div class="metric"><dt>Skor KPI</dt><dd class="num ${isLow(s.kpi.score) ? 'is-low' : ''}">${Math.round(s.kpi.score)}</dd><dd class="metric-note">dari 100</dd></div>
            <div class="metric"><dt>Ketikan</dt><dd class="num">${nf(s.keystrokes)}</dd><dd class="metric-note">jumlah, bukan isi</dd></div>
            <div class="metric"><dt>Gerakan mouse</dt><dd class="num">${nf(s.mouse_moves)}</dd><dd class="metric-note">jumlah</dd></div>
          </dl>
        </section>
        ${productivityPanel(s)}
      </div>
      <section class="panel" aria-labelledby="ivl-title">
        <div class="panel-head"><h2 id="ivl-title">Aktivitas per 10 menit</h2><p>Garis menunjukkan porsi waktu aktif</p></div>
        ${intervalList(timeline, tz, s.employee.name)}
      </section>
    </div>`;
}

function productivityPanel(s) {
  const p = s.productivity || { productive: 0, neutral: 0, unproductive: 0 };
  const total = p.productive + p.neutral + p.unproductive;
  const w = (v) => total ? (v / total * 100).toFixed(1) : 0;
  const bar = total
    ? `<div class="split" role="img" aria-label="Produktif ${w(p.productive)}%, netral ${w(p.neutral)}%, non-produktif ${w(p.unproductive)}%">
        ${p.productive ? `<span class="s-prod" style="width:${w(p.productive)}%"></span>` : ''}
        ${p.neutral ? `<span class="s-neu" style="width:${w(p.neutral)}%"></span>` : ''}
        ${p.unproductive ? `<span class="s-unp" style="width:${w(p.unproductive)}%"></span>` : ''}
      </div>`
    : '<div class="split" aria-hidden="true"><span class="split-empty"></span></div>';
  return `<section class="panel" aria-labelledby="prod-title">
    <div class="panel-head"><h2 id="prod-title">Pemakaian aplikasi</h2><p class="num">${total ? `${pct(s.kpi.productivePct)} produktif` : 'Belum ada data'}</p></div>
    ${bar}
    <ul class="legend">
      <li><i style="background:var(--brand-bar)"></i>Produktif<span class="v num">${mins(p.productive)}</span></li>
      <li><i style="background:var(--neutral-bar)"></i>Netral<span class="v num">${mins(p.neutral)}</span></li>
      <li><i style="background:var(--danger-bar)"></i>Non-produktif<span class="v num">${mins(p.unproductive)}</span></li>
    </ul>
  </section>`;
}

function intervalList(timeline, tz, name) {
  if (!timeline.length)
    return `<div class="state"><b>Belum ada aktivitas pada tanggal ini.</b>
      Agent mengirim data tiap 10 menit selama komputer ${esc(name)} menyala dan pelacakan tidak dijeda.</div>`;
  const byHour = new Map();
  for (const iv of timeline) {
    const h = hourTz(iv.started_at, tz);
    if (!byHour.has(h)) byHour.set(h, []);
    byHour.get(h).push(iv);
  }
  const pad = (n) => String(n).padStart(2, '0');
  return [...byHour.entries()].sort((a, b) => a[0] - b[0]).map(([h, ivs]) => {
    const active = ivs.reduce((a, i) => a + i.active_seconds, 0);
    return `<div class="hour"><h3><span class="num">${pad(h)}.00–${pad((h + 1) % 24)}.00</span><span class="num">${mins(active)} aktif</span></h3>
      <ol>${ivs.map(iv => {
        const w = iv.active_seconds + iv.idle_seconds;
        const share = w ? iv.active_seconds / w * 100 : 0;
        return `<li class="ivl">
          <span class="ivl-time num">${hmTz(iv.started_at, tz)}–${hmTz(iv.ended_at, tz)}</span>
          <span class="ivl-app">${esc(appName(iv.foreground_app))}
            <span class="rule" role="img" aria-label="${pct(share)} aktif"><span style="width:${share}%"></span></span></span>
          <span class="ivl-min num">${mins(iv.active_seconds)}</span>
        </li>`;
      }).join('')}</ol></div>`;
  }).join('');
}

// ---------- Summary (server pagination + search + sort) ----------
function summaryRowsHtml(employees, pagination) {
  if (!employees.length) {
    return STATE.sumQ
      ? `<div class="state"><b>Tidak ada data yang cocok.</b>Coba ubah kata kunci atau bersihkan pencarian.</div>`
      : noEmployees();
  }
  const rows = employees.map(e => `
    <li>
      <div class="row">
        <span class="avatar" aria-hidden="true">${esc(initials(e.employee.name))}</span>
        <div class="row-main">
          <p class="row-title">${esc(e.employee.name)}</p>
          <p class="row-sub">${esc(e.employee.position || e.employee.department || '')}</p>
        </div>
        <div class="row-side">
          <p class="score num ${isLow(e.kpi.score) ? 'is-low' : ''}">${Math.round(e.kpi.score)}</p>
          <p class="score-label">skor KPI</p>
        </div>
      </div>
      <div class="row-meta">
        ${statusLabel(AGENT_STATUS[e.agent?.state] || AGENT_STATUS.none)}
        <span>Waktu kerja <b class="num">${hm(e.working_seconds)} jam</b></span>
        <span>Aktif <b class="num">${pct(e.kpi.activityPct)}</b></span>
        <span>Produktif <b class="num">${pct(e.kpi.productivePct)}</b></span>
        <span>Hari kerja <b class="num">${e.days}</b></span>
      </div>
    </li>`).join('');
  return `<ul class="list">${rows}</ul>${renderPaginationHtml(pagination, 'sum')}`;
}

async function fetchSummaryData() {
  const toDate = STATE.day || todayLocal();
  const fromDate = addDays(toDate, -6);
  STATE.summaryRange = { fromDate, toDate };
  const sp = new URLSearchParams({ fromDate, toDate, page: String(STATE.sumPage), limit: '15', sort: STATE.sumSort });
  if (STATE.sumQ) sp.set('q', STATE.sumQ);
  return api(`/api/admin/kpi?${sp}`);
}

async function renderSummary() {
  const data = await fetchSummaryData();
  const { fromDate, toDate } = STATE.summaryRange;
  const short = { day: 'numeric', month: 'short' };
  $('#page-sub').textContent = `${dayLabel(fromDate, short)} sampai ${dayLabel(toDate, short)}`;
  $('#page-actions').innerHTML = `<button type="button" class="btn btn-secondary" id="csv-dl">Unduh CSV</button>
    <button type="button" class="btn btn-secondary" id="pdf-dl">Cetak PDF</button>`;
  return `
    <div class="search-bar">
      <label class="field"><span>Cari karyawan</span>
        <input type="text" id="sum-q" value="${esc(STATE.sumQ)}" maxlength="80" placeholder="Nama, departemen, atau jabatan…">
      </label>
      <label class="field" style="flex:0 0 auto"><span>Urutan</span>
        <select id="sum-sort">
          <option value="score_asc" ${STATE.sumSort === 'score_asc' ? 'selected' : ''}>Skor terendah di atas</option>
          <option value="score_desc" ${STATE.sumSort === 'score_desc' ? 'selected' : ''}>Skor tertinggi di atas</option>
          <option value="name_asc" ${STATE.sumSort === 'name_asc' ? 'selected' : ''}>Nama (A–Z)</option>
        </select>
      </label>
    </div>
    <div id="sum-list-wrap">${summaryRowsHtml(data.employees, data.pagination)}</div>`;
}

afterRender.summary = (view) => {
  const { fromDate, toDate } = STATE.summaryRange;
  const qs = `fromDate=${fromDate}&toDate=${toDate}`;
  const reloadList = async () => {
    const wrap = $('#sum-list-wrap', view);
    if (!wrap) return;
    wrap.setAttribute('aria-busy', 'true');
    try {
      const data = await fetchSummaryData();
      STATE.sumPage = data.pagination.page;
      pushStateToUrl();
      wrap.innerHTML = summaryRowsHtml(data.employees, data.pagination);
      bindPagination(wrap, 'sum', (p) => { STATE.sumPage = p; reloadList(); });
    } catch (e) {
      showAppError('err:summary:load', e, 'Ringkasan gagal dimuat');
    } finally {
      wrap.removeAttribute('aria-busy');
    }
  };
  bindPagination(view, 'sum', (p) => { STATE.sumPage = p; reloadList(); });

  const debSearch = debounce(() => { STATE.sumPage = 1; reloadList(); }, 350);
  $('#sum-q', view)?.addEventListener('input', (ev) => { STATE.sumQ = ev.currentTarget.value.trim(); debSearch(); });
  $('#sum-sort', view)?.addEventListener('change', (ev) => { STATE.sumSort = ev.currentTarget.value; STATE.sumPage = 1; reloadList(); });

  $('#csv-dl').addEventListener('click', async (ev) => {
    await withSubmitLock(ev.currentTarget, async () => {
      try {
        const blob = await (await apiRaw(`/api/admin/export/kpi.csv?${qs}`)).blob();
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = `kpi_${fromDate}_${toDate}.csv`;
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
      } catch (e) { showAppError('err:csv:dl', e, 'Unduh CSV gagal'); }
    });
  });

  $('#pdf-dl').addEventListener('click', async (ev) => {
    const w = window.open('', '_blank');
    if (!w) {
      pushAlert({ key: 'warn:popup:pdf', kind: 'warn', title: 'Jendela cetak diblokir', message: 'Jendela cetak diblokir browser Anda. Izinkan jendela baru untuk situs ini lalu coba Cetak PDF lagi.' });
      return;
    }
    await withSubmitLock(ev.currentTarget, async () => {
      try {
        const html = await (await apiRaw(`/api/admin/report?${qs}`)).text();
        w.document.open(); w.document.write(html); w.document.close();
        setTimeout(() => { w.focus(); w.print(); }, 300);
      } catch (e) { w.close(); showAppError('err:pdf:dl', e, 'Laporan gagal dibuat'); }
    });
  });
};

// ---------- Activity detail ----------
async function renderActivity() {
  if (!STATE.empId) return noEmployees();
  const tz = tzOf(STATE.empId);
  const emp = EMPLOYEES.find(e => e.id === STATE.empId);
  const { timeline } = await api(`/api/admin/employees/${STATE.empId}/timeline?fromDate=${STATE.day}&toDate=${STATE.day}`);
  $('#page-sub').textContent = `${emp?.name || ''}, ${dayLabel(STATE.day)}, ${tzLabel(tz)}`;
  if (!timeline.length)
    return `<div class="state"><b>Tidak ada interval tercatat pada tanggal ini.</b>Pilih tanggal lain, atau pastikan agent di komputer ${esc(emp?.name || 'karyawan')} berjalan.</div>`;
  return `<div class="table-wrap"><table>
    <caption class="sr-only">Interval 10 menit</caption>
    <thead><tr><th scope="col">Waktu</th><th scope="col">Aplikasi</th><th scope="col" class="r">Aktif</th>
      <th scope="col" class="r">Idle</th><th scope="col" class="r">Ketikan</th><th scope="col" class="r">Gerakan mouse</th></tr></thead>
    <tbody>${timeline.map(iv => `<tr>
      <td class="num">${hmTz(iv.started_at, tz)}–${hmTz(iv.ended_at, tz)}</td>
      <td>${esc(appName(iv.foreground_app))}</td>
      <td class="r num">${mins(iv.active_seconds)}</td>
      <td class="r num">${mins(iv.idle_seconds)}</td>
      <td class="r num">${nf(iv.keystrokes)}</td>
      <td class="r num">${nf(iv.mouse_moves)}</td></tr>`).join('')}</tbody>
  </table></div>`;
}

// ---------- Approval (server pagination + search + filter + confirm modal) ----------
function approvalRowsHtml(timesheets, pagination) {
  if (!timesheets.length) {
    return (STATE.tsQ || STATE.tsStatus)
      ? `<div class="state"><b>Belum ada timesheet yang sesuai filter saat ini.</b>Coba ubah status atau kata kunci pencarian.</div>`
      : `<div class="state"><b>Belum ada timesheet.</b>Karyawan mengirim timesheet dari halaman Data Saya (/me.html) dengan token mereka.</div>`;
  }
  const list = `<ul class="list">${timesheets.map(t => `
    <li>
      <div class="row">
        <div class="row-main">
          <p class="row-title">${esc(t.name)}</p>
          <p class="row-sub">${esc(t.department || '')}</p>
        </div>
        ${statusLabel(TS_STATUS[t.status] || [t.status, 'status-none'])}
      </div>
      <div class="row-meta">
        <span>Periode <b class="num">${esc(periodLabel(t.period_start, t.period_end))}</b></span>
        <span>Tercatat <b class="num">${hm(t.tracked_seconds)} jam</b></span>
      </div>
      ${t.note ? `<p class="note"><span class="sr-only">Catatan karyawan: </span>${esc(t.note)}</p>` : ''}
      ${t.reviewer_note ? `<p class="note">Catatan peninjau: ${esc(t.reviewer_note)}</p>` : ''}
      ${t.status === 'submitted' ? `
        <div class="form-grid" style="margin-top:12px">
          <label class="field"><span>Catatan peninjau <span class="help">(opsional)</span></span>
            <input type="text" class="ts-rnote" data-id="${t.id}" maxlength="500"></label>
        </div>
        <div class="row-actions">
          <button type="button" class="btn btn-primary ts-ok" data-id="${t.id}" data-name="${esc(t.name)}" data-period="${esc(periodLabel(t.period_start, t.period_end))}" data-hours="${hm(t.tracked_seconds)} jam">Setujui</button>
          <button type="button" class="btn btn-danger ts-no" data-id="${t.id}" data-name="${esc(t.name)}" data-period="${esc(periodLabel(t.period_start, t.period_end))}" data-hours="${hm(t.tracked_seconds)} jam">Tolak</button>
        </div>` : `<p class="row-sub" style="margin-top:8px">Diputuskan ${esc(fmtWhen(t.reviewed_at))}</p>`}
    </li>`).join('')}</ul>`;
  return list + renderPaginationHtml(pagination, 'ts');
}

async function fetchApprovalData() {
  const sp = new URLSearchParams({ page: String(STATE.tsPage), limit: '15' });
  if (STATE.tsStatus) sp.set('status', STATE.tsStatus);
  if (STATE.tsQ) sp.set('q', STATE.tsQ);
  return api(`/api/admin/timesheets?${sp}`);
}

async function renderApproval() {
  const data = await fetchApprovalData();
  if (data.pending !== PENDING) { PENDING = data.pending; renderNav(); }
  $('#page-sub').textContent = data.pending ? `${data.pending} menunggu keputusan` : 'Tidak ada yang menunggu';
  return `
    <div class="search-bar">
      <label class="field"><span>Cari nama karyawan</span>
        <input type="text" id="ts-q" value="${esc(STATE.tsQ)}" maxlength="80" placeholder="Nama karyawan atau departemen…">
      </label>
      <label class="field" style="flex:0 0 auto"><span>Status</span>
        <select id="ts-status">
          <option value="" ${STATE.tsStatus === '' ? 'selected' : ''}>Semua status</option>
          <option value="submitted" ${STATE.tsStatus === 'submitted' ? 'selected' : ''}>Menunggu</option>
          <option value="approved" ${STATE.tsStatus === 'approved' ? 'selected' : ''}>Disetujui</option>
          <option value="rejected" ${STATE.tsStatus === 'rejected' ? 'selected' : ''}>Ditolak</option>
        </select>
      </label>
    </div>
    <div id="ts-list-wrap">${approvalRowsHtml(data.timesheets, data.pagination)}</div>`;
}

afterRender.approval = (view) => {
  const bindActions = (root) => {
    const askReview = (btn, decision) => {
      const id = btn.dataset.id;
      const name = btn.dataset.name;
      const period = btn.dataset.period;
      const hours = btn.dataset.hours;
      const note = $(`.ts-rnote[data-id="${id}"]`, root)?.value || '';
      const approve = decision === 'approved';
      openConfirmModal({
        title: `${approve ? 'Setujui' : 'Tolak'} timesheet ${name}?`,
        description: approve
          ? `Timesheet "${name}" untuk periode ${period} (${hours}) akan ditandai Disetujui.`
          : `Timesheet "${name}" untuk periode ${period} akan ditandai Ditolak beserta catatan Anda untuk karyawan.`,
        confirmLabel: approve ? 'Ya, setujui' : 'Ya, tolak',
        danger: !approve,
        onConfirm: async () => {
          try {
            await api(`/api/admin/timesheets/${id}/review`, { method: 'POST', body: JSON.stringify({ decision, note }) });
            pushAlert({ key: `ok:ts:review:${id}`, kind: 'ok', message: `Timesheet milik ${name} telah ${approve ? 'disetujui' : 'ditolak'}.` });
            await reloadList();
          } catch (e) {
            showAppError(`err:ts:review:${id}`, e, 'Gagal menyimpan keputusan');
            throw e;
          }
        },
      }).catch(() => {});
    };

    $$('.ts-ok', root).forEach(b => b.addEventListener('click', () => askReview(b, 'approved')));
    $$('.ts-no', root).forEach(b => b.addEventListener('click', () => askReview(b, 'rejected')));
    bindPagination(root, 'ts', (p) => { STATE.tsPage = p; reloadList(); });
  };

  const reloadList = async () => {
    const wrap = $('#ts-list-wrap', view);
    if (!wrap) return;
    wrap.setAttribute('aria-busy', 'true');
    try {
      const data = await fetchApprovalData();
      STATE.tsPage = data.pagination.page;
      if (data.pending !== PENDING) { PENDING = data.pending; renderNav(); }
      $('#page-sub').textContent = data.pending ? `${data.pending} menunggu keputusan` : 'Tidak ada yang menunggu';
      pushStateToUrl();
      wrap.innerHTML = approvalRowsHtml(data.timesheets, data.pagination);
      bindActions(wrap);
    } catch (e) {
      showAppError('err:ts:load', e, 'Approval gagal dimuat');
    } finally {
      wrap.removeAttribute('aria-busy');
    }
  };

  bindActions(view);
  const debSearch = debounce(() => { STATE.tsPage = 1; reloadList(); }, 350);
  $('#ts-q', view)?.addEventListener('input', (ev) => { STATE.tsQ = ev.currentTarget.value.trim(); debSearch(); });
  $('#ts-status', view)?.addEventListener('change', (ev) => { STATE.tsStatus = ev.currentTarget.value; STATE.tsPage = 1; reloadList(); });
};

// ---------- Settings ----------
const CAT_LABEL = { productive: 'Produktif', neutral: 'Netral', unproductive: 'Non-produktif' };
const catOptionsHtml = (sel) => Object.entries(CAT_LABEL)
  .map(([v, l]) => `<option value="${v}" ${v === sel ? 'selected' : ''}>${l}</option>`).join('');

function categoriesListHtml(observed, pagination, isAdmin) {
  if (!observed.length) {
    return (STATE.catQ || STATE.catFilter)
      ? `<div class="state"><b>Tidak ada aplikasi yang cocok.</b>Ubah kata kunci atau filter kategori.</div>`
      : `<div class="state"><b>Belum ada aplikasi terdeteksi.</b>Daftar ini terisi setelah agent mengirim data pertama.</div>`;
  }
  const dis = isAdmin ? '' : 'disabled';
  const rows = `<ul class="list">${observed.map(a => `
    <li><label class="row">
      <span class="row-main"><span class="row-title">${esc(appName(a.app_name))}</span><span class="row-sub num">Proses ${esc(a.app_name)}, ${mins(a.active_seconds)} aktif</span></span>
      <select class="cat-select" data-app="${esc(a.app_name)}" style="width:150px" ${dis}>${catOptionsHtml(a.category in CAT_LABEL ? a.category : 'neutral')}</select>
    </label></li>`).join('')}</ul>`;
  return rows + renderPaginationHtml(pagination, 'cat');
}

async function fetchCategoriesData() {
  const sp = new URLSearchParams({ page: String(STATE.catPage), limit: '15' });
  if (STATE.catQ) sp.set('q', STATE.catQ);
  if (STATE.catFilter) sp.set('category', STATE.catFilter);
  return api(`/api/admin/categories?${sp}`);
}

async function fetchEmployeesPageData() {
  const sp = new URLSearchParams({ page: String(STATE.empPage), limit: '10' });
  if (STATE.empQ) sp.set('q', STATE.empQ);
  return api(`/api/admin/employees?${sp}`);
}

async function fetchDevicesPageData() {
  const sp = new URLSearchParams({ page: String(STATE.devPage), limit: '10' });
  if (STATE.devQ) sp.set('q', STATE.devQ);
  return api(`/api/admin/devices?${sp}`);
}

async function renderSettings() {
  const isAdmin = ROLE === 'admin';
  const [catResp, alerts, usersResp, empResp, devResp] = await Promise.all([
    fetchCategoriesData(),
    api('/api/admin/alerts'),
    isAdmin ? api('/api/admin/users') : Promise.resolve({ users: [] }),
    isAdmin ? fetchEmployeesPageData() : Promise.resolve({ employees: [], pagination: null }),
    fetchDevicesPageData(),
  ]);
  $('#page-sub').textContent = isAdmin ? 'Masuk sebagai admin' : 'Masuk sebagai manajer: hanya bisa melihat';
  const dis = isAdmin ? '' : 'disabled';

  return `
    <div class="notice notice-info"><p>Agent selalu terlihat di tray, meminta persetujuan saat pertama jalan, dan hanya mencatat jumlah ketikan, gerakan mouse, serta nama aplikasi. Isi ketikan dan screenshot tidak pernah direkam.</p></div>
    ${isAdmin ? employeesSection(empResp) : ''}
    ${devicesSection(devResp, isAdmin)}
    ${isAdmin ? usersSection(usersResp.users) : ''}

    <section class="section" aria-labelledby="cat-title">
      <h2 class="section-title" id="cat-title">Kategori aplikasi</h2>
      <p class="section-desc">Menentukan porsi produktif (30%) di skor KPI. Bawaan: browser (Chrome/Edge) bernilai Netral karena hanya nama proses yang dicatat, sedangkan chat/sosmed (WhatsApp/Telegram) bernilai Non-produktif — ubah sesuai kebutuhan tim.${isAdmin ? '' : ' Hanya admin yang bisa mengubah.'}</p>
      <div class="search-bar">
        <label class="field"><span>Cari nama aplikasi</span>
          <input type="text" id="cat-q" value="${esc(STATE.catQ)}" maxlength="80" placeholder="mis. Chrome, VS Code, Excel…">
        </label>
        <label class="field" style="flex:0 0 auto"><span>Kategori</span>
          <select id="cat-filter">
            <option value="" ${STATE.catFilter === '' ? 'selected' : ''}>Semua kategori</option>
            <option value="productive" ${STATE.catFilter === 'productive' ? 'selected' : ''}>Produktif</option>
            <option value="neutral" ${STATE.catFilter === 'neutral' ? 'selected' : ''}>Netral</option>
            <option value="unproductive" ${STATE.catFilter === 'unproductive' ? 'selected' : ''}>Non-produktif</option>
            <option value="uncategorized" ${STATE.catFilter === 'uncategorized' ? 'selected' : ''}>Belum diatur</option>
          </select>
        </label>
      </div>
      <div id="cat-list-wrap">${categoriesListHtml(catResp.observed, catResp.pagination, isAdmin)}</div>
    </section>

    <section class="section" aria-labelledby="alert-title">
      <h2 class="section-title" id="alert-title">Alert agent offline</h2>
      <p class="section-desc">Agent dianggap offline bila tidak melapor melebihi batas ini.${isAdmin ? '' : ' Hanya admin yang bisa mengubah.'}</p>
      <form class="panel" id="alert-form">
        <div class="form-grid cols-2">
          <label class="field"><span>Batas offline (menit)</span>
            <input type="number" id="thr" min="1" max="1440" required value="${Number(alerts.threshold_min)}" ${dis}></label>
          <label class="field"><span>Webhook Slack/Teams <span class="help">(${alerts.webhook_configured ? 'aktif, isi untuk mengganti' : 'opsional'})</span></span>
            <input type="url" id="wh" placeholder="https://hooks.slack.com/services/..." ${dis}></label>
        </div>
        ${isAdmin ? `<div class="form-actions">
          <button type="submit" class="btn btn-primary" id="alert-save">Simpan</button>
          ${alerts.webhook_configured ? '<button type="button" class="btn btn-danger" id="wh-clear">Hapus webhook</button>' : ''}
        </div>` : ''}
        <p class="form-msg" id="alert-msg" role="status"></p>
      </form>
    </section>

    <section class="section" aria-labelledby="hist-title">
      <h2 class="section-title" id="hist-title">Riwayat alert</h2>
      <p class="section-desc">Perubahan status agent, terbaru di atas.</p>
      ${alertFeed(alerts.recent)}
    </section>

    <section class="section" aria-labelledby="kpi-title">
      <h2 class="section-title" id="kpi-title">Cara skor KPI dihitung</h2>
      <div class="panel"><p class="num">Skor = 50% jam aktif terhadap target, 20% porsi waktu aktif, 30% porsi aplikasi produktif.</p>
        <p class="section-desc" style="margin:6px 0 0">Target dihitung dari hari kerja Senin sampai Jumat di zona waktu karyawan, ditambah hari libur yang ada aktivitasnya. Hari ini baru dihitung setelah ada aktivitas.</p></div>
    </section>`;
}

afterRender.settings = (view) => {
  const isAdmin = ROLE === 'admin';
  const bindCategories = (root) => {
    $$('.cat-select', root).forEach(sel => sel.addEventListener('change', async () => {
      sel.disabled = true;
      try {
        await api('/api/admin/categories', { method: 'POST', body: JSON.stringify({ app_name: sel.dataset.app, category: sel.value }) });
        pushAlert({ key: `ok:cat:${sel.dataset.app}`, kind: 'ok', message: `Kategori ${appName(sel.dataset.app)} diperbarui menjadi ${CAT_LABEL[sel.value] || sel.value}.` });
      } catch (e) {
        showAppError(`err:cat:${sel.dataset.app}`, e, 'Kategori gagal diubah');
      } finally {
        sel.disabled = false;
        sel.focus();
      }
    }));
    bindPagination(root, 'cat', (p) => { STATE.catPage = p; reloadCategories(); });
  };

  const reloadCategories = async () => {
    const wrap = $('#cat-list-wrap', view);
    if (!wrap) return;
    wrap.setAttribute('aria-busy', 'true');
    try {
      const data = await fetchCategoriesData();
      STATE.catPage = data.pagination.page;
      pushStateToUrl();
      wrap.innerHTML = categoriesListHtml(data.observed, data.pagination, isAdmin);
      bindCategories(wrap);
    } catch (e) {
      showAppError('err:cat:load', e, 'Daftar kategori gagal dimuat');
    } finally {
      wrap.removeAttribute('aria-busy');
    }
  };

  bindCategories(view);
  const debCat = debounce(() => { STATE.catPage = 1; reloadCategories(); }, 350);
  $('#cat-q', view)?.addEventListener('input', (ev) => { STATE.catQ = ev.currentTarget.value.trim(); debCat(); });
  $('#cat-filter', view)?.addEventListener('change', (ev) => { STATE.catFilter = ev.currentTarget.value; STATE.catPage = 1; reloadCategories(); });

  const msg = $('#alert-msg', view);
  const saveSettings = async (payload, okText, triggerBtn) => {
    await withSubmitLock(triggerBtn, async () => {
      try {
        await api('/api/admin/settings', { method: 'POST', body: JSON.stringify(payload) });
        pushAlert({ key: 'ok:settings:save', kind: 'ok', message: okText });
        refreshNotices();
        await render();
        const m = $('#alert-msg'); if (m) { m.textContent = okText; m.className = 'form-msg is-ok'; }
      } catch (e) {
        msg.textContent = e.message;
        msg.className = 'form-msg is-error';
        showAppError('err:settings:save', e, 'Pengaturan gagal disimpan');
      }
    });
  };

  $('#alert-form', view).addEventListener('submit', (e) => {
    e.preventDefault();
    if (!isAdmin) return;
    const payload = { offline_threshold_min: Number($('#thr', view).value) };
    const wh = $('#wh', view).value.trim();
    if (wh) payload.alert_webhook_url = wh;
    saveSettings(payload, 'Pengaturan notifikasi offline berhasil diperbarui.', $('#alert-save', view));
  });

  $('#wh-clear', view)?.addEventListener('click', () => {
    openConfirmModal({
      title: 'Hapus tautan notifikasi?',
      description: 'Notifikasi otomatis agent offline ke Slack/Teams akan berhenti dikirim sampai tautan baru diisi kembali.',
      confirmLabel: 'Ya, hapus',
      danger: true,
      onConfirm: async () => {
        await api('/api/admin/settings', { method: 'POST', body: JSON.stringify({ alert_webhook_url: '' }) });
        pushAlert({ key: 'ok:settings:wh_clear', kind: 'ok', message: 'Tautan notifikasi webhook berhasil dihapus.' });
        refreshNotices();
        await render();
      },
    }).catch((e) => showAppError('err:settings:wh_clear', e, 'Gagal menghapus webhook'));
  });

  if (isAdmin) { wireEmployees(view); wireDevices(view); wireUsers(view); }
  else { wireDevicePagination(view); }
};

// ---- Employees (admin, paginated + searchable) ----
const TZ_OPTIONS = ['Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura', 'UTC'];

function employeesListHtml(employees, pagination) {
  if (!employees.length) {
    return STATE.empQ
      ? `<div class="state"><b>Karyawan tidak ditemukan.</b>Coba kata kunci lain atau bersihkan pencarian.</div>`
      : `<div class="state"><b>Belum ada karyawan.</b>Isi formulir di bawah untuk menambahkan karyawan pertama.</div>`;
  }
  const rows = `<ul class="list">${employees.map(e => `
    <li>
      <div class="row">
        <div class="row-main">
          <p class="row-title">${esc(e.name)}</p>
          <p class="row-sub">${esc([e.department, e.position, tzLabel(e.timezone)].filter(Boolean).join(' · '))}</p>
        </div>
        ${e.active ? '' : statusLabel(['Nonaktif', 'status-none'])}
      </div>
      <div class="row-actions">
        ${e.active ? `<button type="button" class="btn btn-secondary em-copy" data-token="${esc(e.agent_token)}" data-name="${esc(e.name)}" aria-label="Salin token ${esc(e.name)}">Salin token</button>
        <button type="button" class="btn btn-secondary em-regen" data-id="${e.id}" data-name="${esc(e.name)}" aria-label="Buat token baru untuk ${esc(e.name)}">Token baru</button>` : ''}
        <button type="button" class="btn ${e.active ? 'btn-danger' : 'btn-secondary'} em-toggle" data-id="${e.id}" data-name="${esc(e.name)}" data-active="${e.active ? 1 : 0}"
          aria-label="${e.active ? 'Nonaktifkan' : 'Aktifkan'} ${esc(e.name)}">${e.active ? 'Nonaktifkan' : 'Aktifkan'}</button>
      </div>
    </li>`).join('')}</ul>`;
  return rows + renderPaginationHtml(pagination, 'emp');
}

function employeesSection({ employees, pagination }) {
  return `
    <section class="section" aria-labelledby="emp-title">
      <h2 class="section-title" id="emp-title">Kelola karyawan</h2>
      <p class="section-desc">Setiap karyawan punya token sendiri. Salin token, lalu tempel saat memasang agent di komputernya.</p>
      <div class="search-bar">
        <label class="field"><span>Cari karyawan</span>
          <input type="text" id="emp-q" value="${esc(STATE.empQ)}" maxlength="80" placeholder="Nama, email, departemen, atau jabatan…">
        </label>
      </div>
      <div id="emp-list-wrap">${employeesListHtml(employees, pagination)}</div>
      <form class="panel" id="emp-form" style="margin-top:12px" aria-labelledby="emp-form-title">
        <h3 class="section-title" id="emp-form-title">Tambah karyawan</h3>
        <div class="form-grid cols-2" style="margin-top:12px">
          <label class="field"><span>Nama lengkap</span><input type="text" id="e-name" maxlength="100" required></label>
          <label class="field"><span>Departemen <span class="help">(opsional)</span></span><input type="text" id="e-dept" maxlength="100"></label>
          <label class="field"><span>Jabatan <span class="help">(opsional)</span></span><input type="text" id="e-pos" maxlength="100"></label>
          <label class="field"><span>Email <span class="help">(opsional)</span></span><input type="email" id="e-email" maxlength="120" placeholder="nama@perusahaan.co.id"></label>
          <label class="field"><span>Zona waktu</span><select id="e-tz">${TZ_OPTIONS.map(t => `<option value="${t}">${esc(tzLabel(t))}</option>`).join('')}</select></label>
          <label class="field"><span>Target jam per hari</span><input type="number" id="e-target" value="8" min="1" max="24" required></label>
        </div>
        <div class="form-actions"><button type="submit" class="btn btn-primary" id="emp-submit">Tambah karyawan</button></div>
        <p class="form-msg" id="e-msg" role="status"></p>
        <div id="e-new"></div>
      </form>
    </section>`;
}

async function copyToken(token, btn, ownerName = '') {
  try {
    await navigator.clipboard.writeText(token);
    const old = btn.textContent; btn.textContent = 'Tersalin';
    pushAlert({ key: 'ok:clipboard', kind: 'info', message: `${ownerName ? `Token ${ownerName} tersalin` : 'Tersalin'} ke clipboard.` });
    setTimeout(() => { btn.textContent = old; }, 1500);
  } catch {
    showManualCopyBox(ownerName || 'Token', token);
  }
}

function showManualCopyBox(label, token) {
  pushAlert({
    key: `info:copy:${label}`,
    kind: 'info',
    title: `Salin manual token untuk ${label}`,
    message: `Perangkat memblokir salin otomatis. Salin token ini: ${token}`,
    autoCloseMs: 0,
  });
}

function showNewToken(employee, verb) {
  const box = $('#e-new');
  if (!box) return;
  box.innerHTML = `<div class="notice notice-info" role="status" style="margin:12px 0 0">
    <p><b>${esc(employee.name)}</b> ${esc(verb)}. Token agent:</p>
    <p class="num" style="word-break:break-all;margin:6px 0 10px"><code>${esc(employee.agent_token)}</code></p>
    <button type="button" class="btn btn-secondary" id="e-copy-new">Salin token</button></div>`;
  $('#e-copy-new').addEventListener('click', (ev) => copyToken(employee.agent_token, ev.currentTarget, employee.name));
  $('#e-copy-new').focus();
}

function wireEmployees(view) {
  const bindList = (root) => {
    $$('.em-copy', root).forEach(b => b.addEventListener('click', () => copyToken(b.dataset.token, b, b.dataset.name)));
    $$('.em-toggle', root).forEach(b => b.addEventListener('click', async () => {
      const activate = b.dataset.active !== '1';
      const empName = b.dataset.name;
      if (activate) {
        await withSubmitLock(b, async () => {
          try {
            await api(`/api/admin/employees/${b.dataset.id}/active`, { method: 'POST', body: JSON.stringify({ active: true }) });
            await reloadEmployees();
            pushAlert({ key: `ok:emp:act:${b.dataset.id}`, kind: 'ok', message: `Status pelacakan untuk ${empName} berhasil diaktifkan.` });
            await reloadList();
          } catch (e) { showAppError(`err:emp:act:${b.dataset.id}`, e); }
        });
        return;
      }
      openConfirmModal({
        title: `Nonaktifkan ${empName}?`,
        description: `Pelacakan untuk "${empName}" akan dihentikan dan data baru dari agent pribadinya tidak diterima lagi. Riwayat lama tetap aman.`,
        confirmLabel: 'Ya, nonaktifkan',
        danger: true,
        onConfirm: async () => {
          await api(`/api/admin/employees/${b.dataset.id}/active`, { method: 'POST', body: JSON.stringify({ active: false }) });
          await reloadEmployees();
          pushAlert({ key: `ok:emp:deact:${b.dataset.id}`, kind: 'ok', message: `Status pelacakan untuk ${empName} dinonaktifkan.` });
          await reloadList();
        },
      }).catch((e) => showAppError(`err:emp:deact:${b.dataset.id}`, e));
    }));

    $$('.em-regen', root).forEach(b => b.addEventListener('click', () => {
      const empName = b.dataset.name;
      openConfirmModal({
        title: `Ganti token ${empName}?`,
        description: `Token lama untuk "${empName}" langsung berhenti bekerja. Aplikasi agent di komputernya perlu diisi token baru.`,
        confirmLabel: 'Ya, ganti token',
        danger: true,
        onConfirm: async () => {
          const { employee } = await api(`/api/admin/employees/${b.dataset.id}/regenerate-token`, { method: 'POST' });
          pushAlert({ key: `ok:emp:regen:${employee.id}`, kind: 'ok', message: `${employee.name} berhasil diperbarui. Token siap disalin.` });
          await reloadList();
          showNewToken(employee, 'mendapat token baru');
        },
      }).catch((e) => showAppError(`err:emp:regen:${b.dataset.id}`, e));
    }));

    bindPagination(root, 'emp', (p) => { STATE.empPage = p; reloadList(); });
  };

  const reloadList = async () => {
    const wrap = $('#emp-list-wrap', view);
    if (!wrap) return;
    wrap.setAttribute('aria-busy', 'true');
    try {
      const data = await fetchEmployeesPageData();
      STATE.empPage = data.pagination.page;
      pushStateToUrl();
      wrap.innerHTML = employeesListHtml(data.employees, data.pagination);
      bindList(wrap);
    } catch (e) {
      showAppError('err:emp:load', e, 'Daftar karyawan gagal dimuat');
    } finally {
      wrap.removeAttribute('aria-busy');
    }
  };

  bindList(view);
  const debSearch = debounce(() => { STATE.empPage = 1; reloadList(); }, 350);
  $('#emp-q', view)?.addEventListener('input', (ev) => { STATE.empQ = ev.currentTarget.value.trim(); debSearch(); });

  $('#emp-form', view).addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const v = (id) => $(id, view).value.trim();
    const msg = $('#e-msg', view);
    const body = {
      name: v('#e-name'), department: v('#e-dept'), position: v('#e-pos'),
      email: v('#e-email') || undefined, timezone: v('#e-tz'), target_hours: Number(v('#e-target')) || 8,
    };
    if (!body.name) {
      msg.textContent = 'Nama lengkap karyawan wajib diisi.';
      msg.className = 'form-msg is-error';
      $('#e-name', view).focus();
      return;
    }
    await withSubmitLock($('#emp-submit', view), async () => {
      try {
        const { employee } = await api('/api/admin/employees', { method: 'POST', body: JSON.stringify(body) });
        await reloadEmployees();
        if (!STATE.empId) STATE.empId = employee.id;
        $('#emp-form', view).reset();
        pushAlert({ key: `ok:emp:create:${employee.id}`, kind: 'ok', message: `${employee.name} berhasil ditambahkan. Token siap disalin.` });
        await reloadList();
        showNewToken(employee, 'ditambahkan');
      } catch (e) {
        msg.textContent = e.message;
        msg.className = 'form-msg is-error';
        showAppError('err:emp:create', e, 'Gagal menambah karyawan');
      }
    });
  });
}

// ---- Shared computers (paginated + searchable) ----
function devicesListHtml(devices, pagination, isAdmin) {
  if (!devices.length) {
    return STATE.devQ
      ? `<div class="state"><b>Komputer bersama tidak ditemukan.</b>Ubah kata kunci pencarian.</div>`
      : `<div class="state"><b>Belum ada komputer bersama.</b>${isAdmin ? 'Tambahkan komputer kantor yang dipakai bergantian.' : 'Admin bisa menambahkannya.'}</div>`;
  }
  const rows = `<ul class="list">${devices.map(d => {
    const who = d.current_employee_name
      ? `Dipakai <b>${esc(d.current_employee_name)}</b> sejak ${esc(fmtWhen(d.current_since))}`
      : 'Belum ada yang absen di komputer ini';
    const seen = d.last_seen ? `agent terakhir lapor ${esc(fmtWhen(d.last_seen))}` : 'agent belum pernah lapor';
    return `
    <li>
      <div class="row">
        <div class="row-main">
          <p class="row-title">${esc(d.label)} <span class="row-sub num">Kode ${esc(d.code)}</span></p>
          <p class="row-sub">${who}, ${seen}</p>
          ${d.kiosk_open_url ? '' : '<p class="row-sub">Alamat kiosk HRIS belum diisi.</p>'}
        </div>
        ${d.active ? '' : statusLabel(['Nonaktif', 'status-none'])}
      </div>
      ${isAdmin ? `<div class="row-actions">
        ${d.active ? `<button type="button" class="btn btn-secondary dv-copy" data-token="${esc(d.device_token)}" data-label="${esc(d.label)}" aria-label="Salin token komputer ${esc(d.label)}">Salin token</button>
        ${d.kiosk_open_url ? `<a class="btn btn-secondary" href="${esc(d.kiosk_open_url)}" target="_blank" rel="noopener">Buka QR absen</a>` : ''}
        ${d.current_employee_name ? `<button type="button" class="btn btn-secondary dv-release" data-id="${d.id}" data-label="${esc(d.label)}" aria-label="Akhiri pemakaian ${esc(d.label)}">Akhiri pemakaian</button>` : ''}
        <button type="button" class="btn btn-secondary dv-regen" data-id="${d.id}" data-label="${esc(d.label)}" aria-label="Buat token baru untuk ${esc(d.label)}">Token baru</button>` : ''}
        <button type="button" class="btn ${d.active ? 'btn-danger' : 'btn-secondary'} dv-toggle" data-id="${d.id}" data-label="${esc(d.label)}" data-active="${d.active ? 1 : 0}"
          aria-label="${d.active ? 'Nonaktifkan' : 'Aktifkan'} ${esc(d.label)}">${d.active ? 'Nonaktifkan' : 'Aktifkan'}</button>
      </div>` : ''}
    </li>`;
  }).join('')}</ul>`;
  return rows + renderPaginationHtml(pagination, 'dev');
}

function devicesSection({ devices, hris_integration: linked, pagination }, isAdmin) {
  return `
    <section class="section" aria-labelledby="dev-title">
      <h2 class="section-title" id="dev-title">Komputer bersama</h2>
      <p class="section-desc">Untuk komputer yang dipakai bergantian. Karyawan absen dengan memindai QR yang tampil di komputer itu, lalu aktivitasnya tercatat atas namanya sampai absen pulang atau orang lain absen di komputer yang sama.</p>
      ${linked ? '' : '<div class="notice notice-warn"><p>Sambungan ke HRIS belum aktif. Hubungi pengelola server jika integrasi QR HRIS diperlukan.</p></div>'}
      <div class="search-bar">
        <label class="field"><span>Cari komputer bersama</span>
          <input type="text" id="dev-q" value="${esc(STATE.devQ)}" maxlength="80" placeholder="Nama komputer, kode, cabang, atau pemakai…">
        </label>
      </div>
      <div id="dev-list-wrap">${devicesListHtml(devices, pagination, isAdmin)}</div>
      ${isAdmin ? `<form class="panel" id="dev-form" style="margin-top:12px" aria-labelledby="dev-form-title">
        <h3 class="section-title" id="dev-form-title">Tambah komputer</h3>
        <div class="form-grid cols-2" style="margin-top:12px">
          <label class="field"><span>Nama komputer</span><input type="text" id="d-label" maxlength="80" required placeholder="mis. Kasir 1"></label>
          <label class="field"><span>Alamat kiosk QR HRIS</span><input type="url" id="d-kiosk" maxlength="300" placeholder="https://hris.perusahaan.co.id/kiosk/qr/JKT01">
            <span class="help">Halaman QR absen cabang tempat komputer ini berada.</span></label>
        </div>
        <div class="form-actions"><button type="submit" class="btn btn-primary" id="dev-submit">Tambah komputer</button></div>
        <p class="form-msg" id="d-msg" role="status"></p>
        <div id="d-new"></div>
      </form>` : ''}
    </section>`;
}

function showDeviceToken(device, verb) {
  const box = $('#d-new');
  if (!box) return;
  box.innerHTML = `<div class="notice notice-info" role="status" style="margin:12px 0 0">
    <p><b>${esc(device.label)}</b> ${esc(verb)}. Isi token ini saat memasang HRG Tracker di komputer tersebut:</p>
    <p class="num" style="word-break:break-all;margin:6px 0 10px"><code>${esc(device.device_token)}</code></p>
    <button type="button" class="btn btn-secondary" id="d-copy-new">Salin token</button></div>`;
  $('#d-copy-new').addEventListener('click', (ev) => copyToken(device.device_token, ev.currentTarget, device.label));
  $('#d-copy-new').focus();
}

function wireDevicePagination(view) {
  const isAdmin = ROLE === 'admin';
  const reloadList = async () => {
    const wrap = $('#dev-list-wrap', view);
    if (!wrap) return;
    wrap.setAttribute('aria-busy', 'true');
    try {
      const data = await fetchDevicesPageData();
      STATE.devPage = data.pagination.page;
      pushStateToUrl();
      wrap.innerHTML = devicesListHtml(data.devices, data.pagination, isAdmin);
      bindPagination(wrap, 'dev', (p) => { STATE.devPage = p; reloadList(); });
      if (isAdmin) bindDeviceRowActions(wrap, reloadList);
    } catch (e) {
      showAppError('err:dev:load', e, 'Daftar komputer gagal dimuat');
    } finally {
      wrap.removeAttribute('aria-busy');
    }
  };
  bindPagination(view, 'dev', (p) => { STATE.devPage = p; reloadList(); });
  const debSearch = debounce(() => { STATE.devPage = 1; reloadList(); }, 350);
  $('#dev-q', view)?.addEventListener('input', (ev) => { STATE.devQ = ev.currentTarget.value.trim(); debSearch(); });
  return reloadList;
}

function bindDeviceRowActions(root, reloadList) {
  const post = (url, body = {}) => api(url, { method: 'POST', body: JSON.stringify(body) });
  $$('.dv-copy', root).forEach(b => b.addEventListener('click', () => copyToken(b.dataset.token, b, b.dataset.label)));

  $$('.dv-release', root).forEach(b => b.addEventListener('click', () => {
    const lbl = b.dataset.label;
    openConfirmModal({
      title: `Akhiri pemakaian ${lbl}?`,
      description: `Pencatatan karyawan pada komputer "${lbl}" dihentikan sekarang sampai ada karyawan lain yang absen masuk di komputer ini.`,
      confirmLabel: 'Ya, akhiri sesi',
      danger: true,
      onConfirm: async () => {
        await post(`/api/admin/devices/${b.dataset.id}/release`);
        pushAlert({ key: `ok:dev:rel:${b.dataset.id}`, kind: 'ok', message: `Sesi pemakaian ${lbl} sudah diakhiri.` });
        await reloadList();
      },
    }).catch((e) => showAppError(`err:dev:rel:${b.dataset.id}`, e));
  }));

  $$('.dv-regen', root).forEach(b => b.addEventListener('click', () => {
    const lbl = b.dataset.label;
    openConfirmModal({
      title: `Ganti token komputer ${lbl}?`,
      description: `Token lama pada "${lbl}" langsung tidak berlaku. HrgTracker.exe di komputer tersebut wajib diisi token baru.`,
      confirmLabel: 'Ya, ganti token',
      danger: true,
      onConfirm: async () => {
        const { device } = await post(`/api/admin/devices/${b.dataset.id}/regenerate-token`);
        pushAlert({ key: `ok:dev:regen:${device.id}`, kind: 'ok', message: `Komputer bersama ${device.label} mendapat token baru.` });
        await reloadList();
        showDeviceToken(device, 'mendapat token baru');
      },
    }).catch((e) => showAppError(`err:dev:regen:${b.dataset.id}`, e));
  }));

  $$('.dv-toggle', root).forEach(b => b.addEventListener('click', async () => {
    const activate = b.dataset.active !== '1';
    const lbl = b.dataset.label;
    if (activate) {
      await withSubmitLock(b, async () => {
        try {
          await post(`/api/admin/devices/${b.dataset.id}/active`, { active: true });
          pushAlert({ key: `ok:dev:act:${b.dataset.id}`, kind: 'ok', message: `Komputer bersama ${lbl} diaktifkan kembali.` });
          await reloadList();
        } catch (e) { showAppError(`err:dev:act:${b.dataset.id}`, e); }
      });
      return;
    }
    openConfirmModal({
      title: `Nonaktifkan ${lbl}?`,
      description: `Komputer "${lbl}" tidak akan menerima laporan aktivitas baru dan sesi pemakai saat ini diakhiri.`,
      confirmLabel: 'Ya, nonaktifkan',
      danger: true,
      onConfirm: async () => {
        await post(`/api/admin/devices/${b.dataset.id}/active`, { active: false });
        pushAlert({ key: `ok:dev:deact:${b.dataset.id}`, kind: 'ok', message: `Komputer bersama ${lbl} dinonaktifkan.` });
        await reloadList();
      },
    }).catch((e) => showAppError(`err:dev:deact:${b.dataset.id}`, e));
  }));
}

function wireDevices(view) {
  const reloadList = wireDevicePagination(view);
  bindDeviceRowActions(view, reloadList);
  $('#dev-form', view)?.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const msg = $('#d-msg', view);
    const label = $('#d-label', view).value.trim();
    if (!label) { msg.textContent = 'Nama komputer bersama wajib diisi.'; msg.className = 'form-msg is-error'; $('#d-label', view).focus(); return; }
    await withSubmitLock($('#dev-submit', view), async () => {
      try {
        const { device } = await api('/api/admin/devices', { method: 'POST', body: JSON.stringify({ label, kiosk_url: $('#d-kiosk', view).value.trim() }) });
        $('#dev-form', view).reset();
        pushAlert({ key: `ok:dev:create:${device.id}`, kind: 'ok', message: `Komputer bersama ${device.label} berhasil disimpan.` });
        await reloadList();
        showDeviceToken(device, 'ditambahkan');
      } catch (e) {
        msg.textContent = e.message;
        msg.className = 'form-msg is-error';
        showAppError('err:dev:create', e, 'Gagal menambah komputer');
      }
    });
  });
}

// ---- Dashboard users (admin) ----
function usersSection(users) {
  const rows = users.length ? `<ul class="list">${users.map(u => `
    <li><div class="row">
      <div class="row-main"><p class="row-title">${esc(u.username)}</p><p class="row-sub">${u.role === 'admin' ? 'Admin' : 'Manajer'}</p></div>
      <button type="button" class="btn btn-danger user-del" data-id="${u.id}" data-username="${esc(u.username)}" aria-label="Hapus pengguna ${esc(u.username)}">Hapus</button>
    </div></li>`).join('')}</ul>`
    : `<div class="state"><b>Belum ada pengguna lain.</b>Tambahkan manajer agar mereka bisa melihat KPI dan menyetujui timesheet.</div>`;
  return `
    <section class="section" aria-labelledby="usr-title">
      <h2 class="section-title" id="usr-title">Pengguna dashboard</h2>
      <p class="section-desc">Admin bisa mengubah semua pengaturan. Manajer melihat KPI dan memutuskan timesheet.</p>
      ${rows}
      <form class="panel" id="user-form" style="margin-top:12px" aria-labelledby="usr-form-title">
        <h3 class="section-title" id="usr-form-title">Tambah pengguna</h3>
        <div class="form-grid cols-2" style="margin-top:12px">
          <label class="field"><span>Username</span><input type="text" id="u-name" maxlength="32" autocomplete="off" required>
            <span class="help">3 sampai 32 karakter: huruf, angka, titik, garis bawah, atau tanda minus.</span></label>
          <label class="field"><span>Password</span><input type="password" id="u-pass" maxlength="128" autocomplete="new-password" required>
            <span class="help">Minimal 8 karakter.</span></label>
          <label class="field"><span>Peran</span><select id="u-role"><option value="manager">Manajer</option><option value="admin">Admin</option></select></label>
        </div>
        <div class="form-actions"><button type="submit" class="btn btn-primary" id="usr-submit">Tambah pengguna</button></div>
        <p class="form-msg" id="u-msg" role="status"></p>
      </form>
    </section>`;
}

function wireUsers(view) {
  $('#user-form', view).addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const msg = $('#u-msg', view);
    await withSubmitLock($('#usr-submit', view), async () => {
      try {
        const username = $('#u-name', view).value.trim();
        await api('/api/admin/users', { method: 'POST', body: JSON.stringify({
          username, password: $('#u-pass', view).value, role: $('#u-role', view).value,
        }) });
        pushAlert({ key: `ok:user:create:${username}`, kind: 'ok', message: `Pengguna dashboard ${username} berhasil ditambahkan.` });
        await render();
        const m = $('#u-msg'); if (m) { m.textContent = 'Pengguna ditambahkan.'; m.className = 'form-msg is-ok'; }
      } catch (e) {
        msg.textContent = e.message;
        msg.className = 'form-msg is-error';
        showAppError('err:user:create', e, 'Gagal menambah pengguna');
      }
    });
  });

  $$('.user-del', view).forEach(b => b.addEventListener('click', () => {
    const uname = b.dataset.username;
    openConfirmModal({
      title: `Hapus pengguna ${uname}?`,
      description: `Akun dashboard "${uname}" dihapus permanen dan langsung keluar dari semua sesi aktif.`,
      confirmLabel: 'Ya, hapus',
      danger: true,
      onConfirm: async () => {
        await api(`/api/admin/users/${b.dataset.id}`, { method: 'DELETE' });
        pushAlert({ key: `ok:user:del:${b.dataset.id}`, kind: 'ok', message: `Pengguna ${uname} berhasil dihapus.` });
        await render();
      },
    }).catch((e) => showAppError(`err:user:del:${b.dataset.id}`, e, 'Gagal menghapus pengguna'));
  }));
}

function alertFeed(rows) {
  if (!rows || !rows.length) return `<div class="state"><b>Belum ada riwayat alert.</b>Riwayat muncul saat agent pertama kali berganti status.</div>`;
  return `<ul class="list">${rows.map(r => {
    const off = r.type === 'offline';
    return `<li><div class="row">
      <div class="row-main"><p class="row-title">${esc(r.name)}</p>
        <p class="row-sub">${esc(fmtWhen(r.at))}${off && r.offline_minutes != null ? `, ${durLabel(r.offline_minutes)} tanpa laporan` : ''}</p></div>
      ${statusLabel(off ? ['Offline', 'status-bad'] : ['Kembali online', 'status-ok'])}
    </div></li>`;
  }).join('')}</ul>`;
}

// ---------- start ----------
renderNav();
boot().catch(() => { LOGGED_IN = false; showApp(false); });
