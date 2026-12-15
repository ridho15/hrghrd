import { esc } from './dom.js';

export function debounce(fn, wait = 350) {
  let timer = null;
  return (...args) => {
    if (timer) clearTimeout(timer);
    timer = setTimeout(() => { timer = null; fn(...args); }, wait);
  };
}

/**
 * Renders server-side pagination footer + range label.
 */
export function renderPaginationHtml(pagination, key) {
  if (!pagination || pagination.total <= 0) return '';
  const { page, limit, total, total_pages } = pagination;
  const from = (page - 1) * limit + 1;
  const to = Math.min(total, page * limit);
  return `
    <nav class="pager" aria-label="Navigasi halaman">
      <span class="num">Menampilkan ${from}–${to} dari ${total}</span>
      ${total_pages > 1 ? `
        <div class="pager-btns">
          <button type="button" class="btn btn-secondary pager-prev" data-pager="${esc(key)}" data-page="${page - 1}" ${page <= 1 ? 'disabled' : ''}>Sebelumnya</button>
          <span class="num">Hal ${page} / ${total_pages}</span>
          <button type="button" class="btn btn-secondary pager-next" data-pager="${esc(key)}" data-page="${page + 1}" ${page >= total_pages ? 'disabled' : ''}>Berikutnya</button>
        </div>` : ''}
    </nav>`;
}

export function bindPagination(root, key, onPage) {
  root.querySelectorAll(`[data-pager="${key}"]`).forEach(btn => {
    btn.addEventListener('click', () => {
      const p = Number(btn.dataset.page);
      if (Number.isFinite(p) && p >= 1) onPage(p);
    });
  });
}

export function readUrlState() {
  const sp = new URLSearchParams(window.location.search);
  const intOr = (k, def = 1) => {
    const n = parseInt(sp.get(k) || '', 10);
    return Number.isFinite(n) && n >= 1 ? n : def;
  };
  return {
    tab: sp.get('tab') || 'tracker',
    emp: intOr('emp', 0) || null,
    day: sp.get('day') || null,
    sumQ: sp.get('sumQ') || '',
    sumSort: sp.get('sumSort') || 'score_asc',
    sumPage: intOr('sumPage', 1),
    tsStatus: sp.get('tsStatus') || '',
    tsQ: sp.get('tsQ') || '',
    tsPage: intOr('tsPage', 1),
    empQ: sp.get('empQ') || '',
    empPage: intOr('empPage', 1),
    devQ: sp.get('devQ') || '',
    devPage: intOr('devPage', 1),
    catQ: sp.get('catQ') || '',
    catFilter: sp.get('catFilter') || '',
    catPage: intOr('catPage', 1),
  };
}

export function syncUrlState(state) {
  const sp = new URLSearchParams();
  const put = (k, v, def) => {
    if (v != null && v !== '' && v !== def) sp.set(k, String(v));
  };
  put('tab', state.tab, 'tracker');
  put('emp', state.emp, null);
  put('day', state.day, null);
  put('sumQ', state.sumQ, '');
  put('sumSort', state.sumSort, 'score_asc');
  put('sumPage', state.sumPage, 1);
  put('tsStatus', state.tsStatus, '');
  put('tsQ', state.tsQ, '');
  put('tsPage', state.tsPage, 1);
  put('empQ', state.empQ, '');
  put('empPage', state.empPage, 1);
  put('devQ', state.devQ, '');
  put('devPage', state.devPage, 1);
  put('catQ', state.catQ, '');
  put('catFilter', state.catFilter, '');
  put('catPage', state.catPage, 1);
  const qs = sp.toString();
  const next = qs ? `${window.location.pathname}?${qs}` : window.location.pathname;
  if (window.location.pathname + window.location.search !== next) {
    window.history.replaceState(null, '', next);
  }
}
