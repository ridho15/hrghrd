import { esc } from './dom.js';

/**
 * Accessible confirmation modal with target description, Esc cancel,
 * Tab focus trap, body scroll lock, and loading lock on the confirming button.
 */
export function openConfirmModal({
  title,
  description,
  confirmLabel = 'Ya, lanjutkan',
  cancelLabel = 'Batal',
  danger = false,
  onConfirm,
}) {
  const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
  const prevOverflow = document.body.style.overflow;
  document.body.style.overflow = 'hidden';

  const backdrop = document.createElement('div');
  backdrop.className = 'modal-backdrop';
  backdrop.innerHTML = `
    <div class="modal-card" role="alertdialog" aria-modal="true" aria-labelledby="modal-title" aria-describedby="modal-desc">
      <h2 class="modal-title" id="modal-title">${esc(title)}</h2>
      <p class="modal-desc" id="modal-desc">${esc(description)}</p>
      <div class="modal-actions">
        <button type="button" class="btn btn-secondary" id="modal-cancel">${esc(cancelLabel)}</button>
        <button type="button" class="btn ${danger ? 'btn-danger' : 'btn-primary'}" id="modal-confirm">${esc(confirmLabel)}</button>
      </div>
    </div>`;
  document.body.appendChild(backdrop);

  const btnCancel = backdrop.querySelector('#modal-cancel');
  const btnConfirm = backdrop.querySelector('#modal-confirm');
  let busy = false;
  let closed = false;

  const focusables = () => [btnCancel, btnConfirm].filter(b => !b.disabled);

  const cleanup = () => {
    if (closed) return;
    closed = true;
    document.removeEventListener('keydown', onKeyDown, true);
    document.body.style.overflow = prevOverflow;
    backdrop.remove();
    if (opener && typeof opener.focus === 'function' && document.contains(opener)) opener.focus();
  };

  const onKeyDown = (e) => {
    if (e.key === 'Escape') {
      if (!busy) { e.preventDefault(); cleanup(); }
      return;
    }
    if (e.key === 'Tab') {
      const list = focusables();
      if (!list.length) return;
      const idx = list.indexOf(document.activeElement);
      if (e.shiftKey) {
        if (idx <= 0) { e.preventDefault(); list[list.length - 1].focus(); }
      } else {
        if (idx === -1 || idx >= list.length - 1) { e.preventDefault(); list[0].focus(); }
      }
    }
  };

  document.addEventListener('keydown', onKeyDown, true);
  backdrop.addEventListener('click', (e) => {
    if (e.target === backdrop && !busy) cleanup();
  });
  btnCancel.addEventListener('click', () => { if (!busy) cleanup(); });

  return new Promise((resolve) => {
    btnCancel.addEventListener('click', () => resolve(false), { once: true });
    backdrop.addEventListener('click', (e) => { if (e.target === backdrop && !busy) resolve(false); });
    const escResolve = (e) => { if (e.key === 'Escape' && !busy) resolve(false); };
    document.addEventListener('keydown', escResolve, { once: false });

    const finish = (val) => {
      document.removeEventListener('keydown', escResolve);
      cleanup();
      resolve(val);
    };

    btnConfirm.addEventListener('click', async () => {
      if (busy) return;
      if (typeof onConfirm !== 'function') return finish(true);
      busy = true;
      const oldText = btnConfirm.textContent;
      btnConfirm.textContent = 'Memproses…';
      btnConfirm.disabled = true;
      btnCancel.disabled = true;
      try {
        await onConfirm();
        finish(true);
      } catch (err) {
        busy = false;
        btnConfirm.textContent = oldText;
        btnConfirm.disabled = false;
        btnCancel.disabled = false;
        finish(false);
        throw err;
      }
    });

    btnCancel.focus();
  });
}
