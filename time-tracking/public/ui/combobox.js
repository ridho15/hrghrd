import { esc } from './dom.js';
import { debounce } from './pagination.js';

/**
 * Async searchable combobox replacing native <select> for employees.
 * Supports keyboard ArrowUp/ArrowDown/Enter/Escape, debounced search, loading & empty states.
 */
export function mountEmployeeCombobox(container, { fetchEmployees, onSelect, initialSelected = null } = {}) {
  container.innerHTML = `
    <div class="combobox">
      <div class="combobox-control">
        <input type="text" id="emp-search" role="combobox" autocomplete="off"
          aria-autocomplete="list" aria-expanded="false" aria-controls="emp-listbox"
          placeholder="Cari nama atau departemen…">
        <div class="combobox-actions">
          <button type="button" class="combobox-btn hidden" id="emp-clear" aria-label="Bersihkan pencarian" title="Bersihkan">×</button>
          <button type="button" class="combobox-btn" id="emp-toggle" aria-label="Tampilkan daftar karyawan" title="Buka daftar">▾</button>
        </div>
      </div>
      <ul id="emp-listbox" role="listbox" class="combobox-list hidden" aria-label="Daftar karyawan"></ul>
    </div>`;

  const input = container.querySelector('#emp-search');
  const listbox = container.querySelector('#emp-listbox');
  const clearBtn = container.querySelector('#emp-clear');
  const toggleBtn = container.querySelector('#emp-toggle');

  let selected = initialSelected;
  let items = [];
  let activeIndex = -1;
  let open = false;
  let reqSeq = 0;

  const formatLabel = (e) => e ? `${e.name}${e.department ? ` (${e.department})` : ''}` : '';

  const renderInputLabel = () => {
    input.value = formatLabel(selected);
    clearBtn.classList.toggle('hidden', !input.value);
  };

  const setOpen = (next) => {
    open = next;
    listbox.classList.toggle('hidden', !next);
    input.setAttribute('aria-expanded', next ? 'true' : 'false');
    if (!next) {
      activeIndex = -1;
      input.removeAttribute('aria-activedescendant');
    }
  };

  const renderOptions = (stateMsg = null) => {
    if (stateMsg) {
      listbox.innerHTML = `<li class="combobox-state" role="status">${esc(stateMsg)}</li>`;
      return;
    }
    if (!items.length) {
      listbox.innerHTML = '<li class="combobox-state" role="status">Karyawan tidak ditemukan. Coba kata kunci lain.</li>';
      return;
    }
    listbox.innerHTML = items.map((e, i) => `
      <li class="combobox-opt ${i === activeIndex ? 'is-focused' : ''}" id="emp-opt-${e.id}" role="option"
        aria-selected="${selected?.id === e.id ? 'true' : 'false'}" data-idx="${i}">
        <span>${esc(e.name)}</span>
        <span class="combobox-opt-sub">${esc(e.department || e.position || '')}</span>
      </li>`).join('');
    listbox.querySelectorAll('.combobox-opt').forEach(opt => {
      opt.addEventListener('mousedown', (ev) => {
        ev.preventDefault();
        choose(Number(opt.dataset.idx));
      });
    });
    if (activeIndex >= 0 && items[activeIndex]) {
      input.setAttribute('aria-activedescendant', `emp-opt-${items[activeIndex].id}`);
      const activeEl = listbox.querySelector(`#emp-opt-${items[activeIndex].id}`);
      activeEl?.scrollIntoView({ block: 'nearest' });
    }
  };

  const load = async (q) => {
    const seq = ++reqSeq;
    setOpen(true);
    renderOptions('Mencari karyawan…');
    try {
      const list = await fetchEmployees(q);
      if (seq !== reqSeq) return;
      items = list;
      activeIndex = items.findIndex(e => e.id === selected?.id);
      if (activeIndex < 0 && items.length) activeIndex = 0;
      renderOptions();
    } catch {
      if (seq !== reqSeq) return;
      renderOptions('Daftar karyawan gagal dimuat.');
    }
  };

  const debouncedLoad = debounce((q) => load(q), 350);

  const choose = (idx) => {
    const emp = items[idx];
    if (!emp) return;
    selected = emp;
    renderInputLabel();
    setOpen(false);
    onSelect?.(emp);
  };

  input.addEventListener('focus', () => {
    input.select();
    load('');
  });

  input.addEventListener('input', () => {
    const q = input.value;
    clearBtn.classList.toggle('hidden', !q);
    debouncedLoad(q);
  });

  input.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      if (!open) { load(input.value === formatLabel(selected) ? '' : input.value); return; }
      if (items.length) { activeIndex = (activeIndex + 1) % items.length; renderOptions(); }
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      if (!open) { load(''); return; }
      if (items.length) { activeIndex = (activeIndex - 1 + items.length) % items.length; renderOptions(); }
    } else if (e.key === 'Enter') {
      if (open && activeIndex >= 0 && items[activeIndex]) {
        e.preventDefault();
        choose(activeIndex);
      }
    } else if (e.key === 'Escape') {
      e.preventDefault();
      renderInputLabel();
      setOpen(false);
    }
  });

  clearBtn.addEventListener('click', () => {
    input.value = '';
    clearBtn.classList.add('hidden');
    input.focus();
    load('');
  });

  toggleBtn.addEventListener('click', () => {
    if (open) {
      renderInputLabel();
      setOpen(false);
    } else {
      input.focus();
    }
  });

  const onDocClick = (e) => {
    if (!container.contains(e.target) && open) {
      renderInputLabel();
      setOpen(false);
    }
  };
  document.addEventListener('click', onDocClick);

  renderInputLabel();

  return {
    setSelected(emp) {
      selected = emp || null;
      renderInputLabel();
    },
    getSelected() {
      return selected;
    },
    destroy() {
      document.removeEventListener('click', onDocClick);
    },
  };
}
