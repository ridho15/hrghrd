document.querySelectorAll('[data-open-attendance]').forEach(button => {
  button.addEventListener('click', () => {
    const panel = document.getElementById(`attendance-${button.dataset.openAttendance}`);
    panel.hidden = !panel.hidden;
    if (!panel.hidden) panel.scrollIntoView({behavior: 'smooth', block: 'center'});
  });
});

document.querySelectorAll('.attendance-form').forEach(form => {
  const status = form.querySelector('.form-status');
  form.addEventListener('submit', event => {
    event.preventDefault();
    const selfieBlock = form.querySelector('[data-selfie-required="true"]');
    if (selfieBlock && !form.elements.selfie?.value) {
      status.textContent = 'Ambil selfie dulu dengan tombol "Buka kamera" lalu "Jepret".';
      selfieBlock.querySelector('[data-selfie-open]')?.focus();
      return;
    }
    if (!navigator.geolocation) { status.textContent = 'Lokasi tidak didukung. Gunakan pengajuan pengecualian.'; return; }
    const button = form.querySelector('button:not([type])');
    button.disabled = true; status.textContent = 'Mengambil lokasi...';
    navigator.geolocation.getCurrentPosition(position => {
      form.elements.latitude.value = position.coords.latitude;
      form.elements.longitude.value = position.coords.longitude;
      form.elements.accuracy.value = position.coords.accuracy;
      status.textContent = 'Mengirim...'; form.submit();
    }, () => { button.disabled = false; status.textContent = 'Lokasi gagal diambil. Aktifkan izin lokasi atau ajukan pengecualian.'; },
    {enableHighAccuracy: true, timeout: 12000, maximumAge: 0});
  });
  const scan = form.querySelector('[data-scan-qr]');
  if (scan) scan.addEventListener('click', async () => {
    const fallbackDetails = form.querySelector('details');
    const badgeSuccess = form.querySelector('.qr-detected-badge');
    const badgeMismatch = form.querySelector('.qr-mismatch-badge');
    const codeEl = form.querySelector('.qr-detected-code');
    const mismatchMsg = form.querySelector('.qr-mismatch-message');
    const submitBtn = form.querySelector('button[type="submit"], button:not([type])');
    const isRoaming = form.dataset.allowRoaming === 'true';
    const targetBranchCode = (form.dataset.shiftBranchCode || '').toUpperCase().trim();
    const targetBranchName = form.dataset.shiftBranchName || targetBranchCode;

    if (!('BarcodeDetector' in window) || !navigator.mediaDevices?.getUserMedia) {
      status.textContent = 'Pemindai tidak didukung di browser ini. Silakan masukkan kode manual.';
      if (fallbackDetails) fallbackDetails.open = true;
      return;
    }
    let stream;
    try {
      stream = await navigator.mediaDevices.getUserMedia({video: {facingMode: 'environment'}});
      const video = form.querySelector('video'); video.hidden = false; video.srcObject = stream; await video.play();
      status.textContent = 'Mengarahkan kamera ke QR Code...';
      const detector = new BarcodeDetector({formats: ['qr_code']});
      const until = Date.now() + 20000;
      while (Date.now() < until) {
        const codes = await detector.detect(video);
        if (codes.length) {
          const raw = codes[0].rawValue.trim().toUpperCase();
          let scannedBranch = null;
          let token = null;

          // Bagian ketiga opsional: kode komputer bersama ("DEV-XXXX") untuk Time Tracking.
          let deviceSuffix = '';
          if (raw.includes(':')) {
            const parts = raw.split(':');
            scannedBranch = parts[0].trim();
            token = parts[1].trim();
            const device = (parts[2] || '').trim().toUpperCase();
            if (/^DEV-[A-Z0-9]{4,16}$/.test(device)) deviceSuffix = `:${device}`;
          } else {
            token = raw;
          }

          if (/^[0-9]{8}$/.test(token) || /^[A-F0-9]{8}$/.test(token)) {
            // Jika payload QR memiliki identitas cabang, periksa kecocokannya dengan cabang shift (kecuali karyawan roaming)
            if (!isRoaming && scannedBranch && targetBranchCode && scannedBranch !== targetBranchCode) {
              // Mismatch!
              form.elements.qr_code.value = '';
              if (submitBtn) submitBtn.disabled = true;
              if (badgeSuccess) badgeSuccess.classList.add('hidden');
              if (badgeMismatch) {
                if (mismatchMsg) {
                  mismatchMsg.textContent = `QR Cabang "${scannedBranch}" tidak sesuai dengan shift Anda di "${targetBranchName}". Pindai QR Kiosk cabang yang benar.`;
                }
                badgeMismatch.classList.remove('hidden');
              }
              status.textContent = `Peringatan: QR cabang "${scannedBranch}" tidak sesuai dengan shift "${targetBranchName}".`;
              break;
            }

            // Match atau roaming! Simpan token/payload utuh agar backend mengenali cabang
            const qrInput = form.elements.qr_code;
            qrInput.value = scannedBranch ? `${scannedBranch}:${token}${deviceSuffix}` : token;
            if (qrInput.value !== token) {
              // Payload hasil pindai berisi cabang (dan kode komputer); batas 8 angka hanya untuk ketik manual.
              qrInput.removeAttribute('pattern');
              qrInput.removeAttribute('maxlength');
            }
            if (submitBtn) submitBtn.disabled = false;
            if (badgeMismatch) badgeMismatch.classList.add('hidden');
            if (badgeSuccess) {
              if (codeEl) codeEl.textContent = (scannedBranch ? `${scannedBranch}:` : '') + token;
              badgeSuccess.classList.remove('hidden');
            }
            status.textContent = (isRoaming && scannedBranch ? `[Multi-Cabang] QR Cabang "${scannedBranch}" terverifikasi: ` : 'Kode QR cabang terverifikasi: ') + token;
            break;
          }
        }
        await new Promise(resolve => setTimeout(resolve, 250));
      }
      if (!form.elements.qr_code.value && (!badgeMismatch || badgeMismatch.classList.contains('hidden'))) {
        status.textContent = 'QR belum terbaca. Silakan coba lagi atau gunakan kode manual.';
        if (fallbackDetails) fallbackDetails.open = true;
      }
      video.hidden = true;
    } catch {
      status.textContent = 'Izin kamera ditolak. Silakan masukkan kode manual.';
      if (fallbackDetails) fallbackDetails.open = true;
    }
    finally { stream?.getTracks().forEach(track => track.stop()); }
  });
});

const qrDisplay = document.querySelector('[data-qr-url]');
if (qrDisplay) {
  const codeNode = qrDisplay.querySelector('.qr-code');
  const timerNode = qrDisplay.querySelector('.qr-timer');
  let expiry = 0;
  async function refresh() {
    try {
      const response = await fetch(qrDisplay.dataset.qrUrl, {credentials: 'same-origin', cache: 'no-store'});
      if (!response.ok) throw new Error();
      const value = await response.json();
      if (codeNode.textContent !== value.code) {
        const {default: QRCode} = await import('qrcode');
        await QRCode.toCanvas(qrDisplay.querySelector('canvas'), value.qr_payload || value.code, {width: 256, margin: 2, color: {dark: '#102434', light: '#ffffff'}});
        codeNode.textContent = value.code;
      }
      expiry = value.expires_at;
    } catch {
      codeNode.textContent = 'Koneksi terputus';
      setTimeout(refresh, 3000);
    }
  }

  refresh();
  setInterval(() => {
    if (!expiry) {
      timerNode.textContent = '';
      return;
    }
    const remaining = Math.max(0, expiry - Math.floor(Date.now() / 1000));
    const countdownText = remaining >= 60
      ? `${Math.floor(remaining / 60)} menit ${remaining % 60} detik`
      : `${remaining} detik`;
    timerNode.textContent = `Berganti dalam ${countdownText}`;
    if (Date.now() / 1000 >= expiry) refresh();
  }, 1000);
}

const leaveType = document.getElementById('leave-type');
if (leaveType) {
  const file = document.querySelector('input[name="certificate"]');
  const update = () => { file.required = leaveType.value === 'sick'; };
  leaveType.addEventListener('change', update); update();
}

// Mobile sidebar drawer toggle
const openSidebarBtn = document.getElementById('open-mobile-sidebar');
const closeSidebarBtn = document.getElementById('close-mobile-sidebar');
const mobileBackdrop = document.getElementById('mobile-sidebar-backdrop');
const appSidebar = document.getElementById('app-sidebar');

if (openSidebarBtn && appSidebar) {
  openSidebarBtn.setAttribute('aria-expanded', 'false');
  const toggleSidebar = (show) => {
    appSidebar.classList.toggle('-translate-x-full', !show);
    mobileBackdrop?.classList.toggle('hidden', !show);
    openSidebarBtn.setAttribute('aria-expanded', show ? 'true' : 'false');
    if (show) closeSidebarBtn?.focus();
    else openSidebarBtn.focus();
  };

  openSidebarBtn.addEventListener('click', () => toggleSidebar(true));
  closeSidebarBtn?.addEventListener('click', () => toggleSidebar(false));
  mobileBackdrop?.addEventListener('click', () => toggleSidebar(false));
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && !appSidebar.classList.contains('-translate-x-full') && window.innerWidth < 1024) toggleSidebar(false);
  });
}

// Show / Hide Password Toggle Handler
document.addEventListener('click', (e) => {
  const toggleBtn = e.target.closest('[data-toggle-password]');
  if (!toggleBtn) return;
  const wrapper = toggleBtn.closest('.password-input-wrapper');
  const input = wrapper ? wrapper.querySelector('input') : toggleBtn.parentElement.querySelector('input');
  if (!input) return;
  const isPassword = input.type === 'password';
  input.type = isPassword ? 'text' : 'password';
  toggleBtn.setAttribute('aria-label', isPassword ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi');
  toggleBtn.querySelector('.eye-icon-show')?.classList.toggle('hidden', isPassword);
  toggleBtn.querySelector('.eye-icon-hide')?.classList.toggle('hidden', !isPassword);
});

// Generic Detail Modal Dialog Handler
document.addEventListener('click', (e) => {
  const openBtn = e.target.closest('[data-open-modal]');
  if (openBtn) {
    const modalId = openBtn.dataset.openModal;
    const modal = document.getElementById(modalId);
    if (modal) {
      modal.classList.remove('hidden');
      document.body.classList.add('overflow-hidden');
    }
  }
  const closeBtn = e.target.closest('[data-close-modal]');
  if (closeBtn) {
    const modal = closeBtn.closest('[data-modal-container]');
    if (modal) {
      modal.classList.add('hidden');
      document.body.classList.remove('overflow-hidden');
    }
  }
});

// Floating Toast Notification System
function setupToastItem(toast) {
  if (!toast || toast.dataset.toastInitialized) return;
  toast.dataset.toastInitialized = 'true';

  const duration = parseInt(toast.dataset.duration || '5000', 10);
  const progressBar = toast.querySelector('.toast-progress');
  if (progressBar) {
    progressBar.style.animationDuration = `${duration}ms`;
    progressBar.classList.add('animate-toast-progress');
  }

  let startTime = Date.now();
  let remaining = duration;
  let timerId = null;

  function dismiss() {
    toast.classList.add('translate-x-full', 'opacity-0');
    setTimeout(() => {
      if (toast.parentElement) toast.remove();
    }, 320);
  }

  function startTimer() {
    startTime = Date.now();
    timerId = setTimeout(dismiss, remaining);
  }

  function pauseTimer() {
    clearTimeout(timerId);
    remaining -= (Date.now() - startTime);
  }

  toast.addEventListener('mouseenter', () => {
    pauseTimer();
    if (progressBar) progressBar.style.animationPlayState = 'paused';
  });

  toast.addEventListener('mouseleave', () => {
    if (remaining > 0) {
      startTimer();
      if (progressBar) progressBar.style.animationPlayState = 'running';
    } else {
      dismiss();
    }
  });

  const closeBtn = toast.querySelector('[data-toast-close]');
  if (closeBtn) {
    closeBtn.addEventListener('click', () => {
      clearTimeout(timerId);
      dismiss();
    });
  }

  startTimer();
}

function initToastNotifications() {
  document.querySelectorAll('#toast-container .toast-item').forEach(toast => {
    setupToastItem(toast);
  });
}

window.showToast = function(arg = {}, legacyType = 'success') {
  const opts = typeof arg === 'string'
    ? { message: arg, type: legacyType }
    : (arg && typeof arg === 'object' ? arg : {});
  const { type = 'success', title = '', message = '', duration = 5000 } = opts;

  let container = document.getElementById('toast-container');
  if (!container) {
    container = document.createElement('div');
    container.id = 'toast-container';
    container.className = 'fixed top-5 right-5 z-50 flex flex-col gap-3 max-w-sm sm:max-w-md w-full pointer-events-none px-4 sm:px-0';
    container.setAttribute('aria-live', 'polite');
    document.body.appendChild(container);
  }

  const isSuccess = type === 'success';
  const isError = type === 'error';
  const borderColor = isSuccess ? 'border-emerald-200/90' : (isError ? 'border-rose-200/90' : 'border-slate-200');
  const shadowColor = isSuccess ? 'shadow-emerald-950/10' : (isError ? 'shadow-rose-950/10' : 'shadow-slate-900/10');
  const iconBg = isSuccess ? 'bg-emerald-500' : (isError ? 'bg-rose-500' : 'bg-slate-700');
  const titleColor = isSuccess ? 'text-emerald-800' : (isError ? 'text-rose-800' : 'text-slate-800');
  const progressBg = isSuccess ? 'bg-emerald-600' : (isError ? 'bg-rose-600' : 'bg-slate-400');

  const iconSvg = isSuccess
    ? '<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"></path></svg>'
    : (isError
      ? '<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>'
      : '<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>');

  const titleText = String(title || (isSuccess ? 'Operasi Berhasil' : (isError ? 'Permintaan Tidak Dapat Diproses' : 'Pemberitahuan')));
  const msgText = String(message || '');
  const dedupKey = `${type}|${titleText}|${msgText}`;

  const existing = Array.from(container.querySelectorAll('.toast-item')).find(el => el.dataset.toastKey === dedupKey);
  if (existing) {
    const nextCount = (parseInt(existing.dataset.toastCount || '1', 10) || 1) + 1;
    existing.dataset.toastCount = String(nextCount);
    let badge = existing.querySelector('[data-toast-count-badge]');
    if (!badge) {
      badge = document.createElement('span');
      badge.setAttribute('data-toast-count-badge', '');
      badge.className = 'ml-1.5 inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-extrabold bg-slate-100 text-slate-700 border border-slate-200';
      existing.querySelector('h4')?.appendChild(badge);
    }
    badge.textContent = `${nextCount}×`;
    return existing;
  }

  const toast = document.createElement('div');
  toast.className = `toast-item pointer-events-auto relative overflow-hidden rounded-2xl bg-white/95 backdrop-blur-md border ${borderColor} p-4 shadow-xl ${shadowColor} flex items-start justify-between gap-3 transform transition-all duration-300 translate-x-0 opacity-100`;
  toast.setAttribute('role', isError ? 'alert' : 'status');
  toast.setAttribute('data-toast-type', String(type));
  toast.setAttribute('data-duration', String(duration));
  toast.dataset.toastKey = dedupKey;
  toast.dataset.toastCount = '1';

  const bodyWrap = document.createElement('div');
  bodyWrap.className = 'flex items-start gap-3';

  const iconWrap = document.createElement('span');
  iconWrap.className = `w-8 h-8 rounded-xl ${iconBg} text-white flex items-center justify-center shrink-0 shadow-xs`;
  iconWrap.innerHTML = iconSvg;

  const textWrap = document.createElement('div');
  textWrap.className = 'space-y-0.5';

  const titleEl = document.createElement('h4');
  titleEl.className = `text-xs font-bold ${titleColor} uppercase tracking-wider m-0`;
  titleEl.textContent = titleText;

  const msgEl = document.createElement('p');
  msgEl.className = 'text-xs font-medium text-slate-700 m-0 leading-relaxed';
  msgEl.textContent = msgText;

  textWrap.appendChild(titleEl);
  textWrap.appendChild(msgEl);
  bodyWrap.appendChild(iconWrap);
  bodyWrap.appendChild(textWrap);

  const closeBtn = document.createElement('button');
  closeBtn.type = 'button';
  closeBtn.setAttribute('data-toast-close', '');
  closeBtn.className = 'p-1 text-slate-400 hover:text-slate-700 rounded-lg hover:bg-slate-100 transition-colors cursor-pointer shrink-0';
  closeBtn.setAttribute('aria-label', 'Tutup notifikasi');
  closeBtn.innerHTML = '<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>';

  const progressEl = document.createElement('div');
  progressEl.className = `toast-progress absolute bottom-0 left-0 h-1 ${progressBg} w-full transition-all duration-100`;

  toast.appendChild(bodyWrap);
  toast.appendChild(closeBtn);
  toast.appendChild(progressEl);

  container.appendChild(toast);
  setupToastItem(toast);
  return toast;
};

// Keyboard Shortcuts Engine (/, Escape, ?)
function initKeyboardShortcuts() {
  document.addEventListener('keydown', (e) => {
    const isTyping = ['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName) || e.target.isContentEditable;

    // Pintasan: "/" untuk fokus input pencarian tabel
    if (e.key === '/' && !isTyping) {
      const searchInput = document.querySelector('input[data-table-search], input[type="search"][name="search"]');
      if (searchInput) {
        e.preventDefault();
        searchInput.focus();
        searchInput.select();
      }
      return;
    }

    // Pintasan: "?" (Shift + /) untuk buka/tutup modal cheat sheet keyboard shortcuts
    if (e.key === '?' && !isTyping) {
      e.preventDefault();
      const shortcutModal = document.getElementById('modal-keyboard-shortcuts');
      if (shortcutModal) {
        const isHidden = shortcutModal.classList.contains('hidden');
        if (isHidden) {
          shortcutModal.classList.remove('hidden');
          document.body.classList.add('overflow-hidden');
        } else {
          shortcutModal.classList.add('hidden');
          document.body.classList.remove('overflow-hidden');
        }
      }
      return;
    }

    // Pintasan: "Escape" untuk tutup dropdown, tutup confirm-modal, tutup modal umum, atau blur input
    if (e.key === 'Escape') {
      // 1. Tutup searchable select jika terbuka
      const openSelects = document.querySelectorAll('[data-searchable-select] [data-select-dropdown]:not(.hidden)');
      if (openSelects.length > 0) {
        openSelects.forEach(d => {
          d.classList.add('hidden');
          d.closest('[data-searchable-select]')?.querySelector('.chevron-icon')?.classList.remove('rotate-180');
          d.closest('[data-searchable-select]')?.querySelector('[data-select-trigger]')?.setAttribute('aria-expanded', 'false');
        });
        return;
      }

      // 2. Tutup confirm modal jika terbuka
      const confirmModal = document.querySelector('[data-confirm-modal]:not(.hidden)');
      if (confirmModal) {
        if (typeof confirmModal.__closeConfirmModal === 'function') {
          confirmModal.__closeConfirmModal();
        } else {
          confirmModal.classList.add('hidden');
          document.body.classList.remove('overflow-hidden');
        }
        return;
      }

      // 3. Tutup modal umum
      const openModals = document.querySelectorAll('[data-modal-container]:not(.hidden)');
      if (openModals.length > 0) {
        openModals.forEach(modal => {
          modal.classList.add('hidden');
        });
        document.body.classList.remove('overflow-hidden');
        return;
      }

      if (document.activeElement && ['INPUT', 'TEXTAREA'].includes(document.activeElement.tagName)) {
        document.activeElement.blur();
      }
    }
  });
}

// Global Confirm Modal Engine
function initConfirmModal() {
  const modal = document.getElementById('global-confirm-modal');
  if (!modal) return;

  const titleEl = modal.querySelector('[data-confirm-title]');
  const messageEl = modal.querySelector('[data-confirm-message]');
  const cancelBtn = modal.querySelector('button[data-close-confirm]');
  const submitBtn = modal.querySelector('[data-confirm-submit]');
  const btnTextEl = modal.querySelector('[data-confirm-btn-text]');
  const iconDanger = modal.querySelector('[data-icon-danger]');
  const iconPrimary = modal.querySelector('[data-icon-primary]');
  const iconWarning = modal.querySelector('[data-icon-warning]');

  let pendingAction = null;
  let isSubmitting = false;
  let lastFocusedEl = null;

  function closeModal() {
    modal.classList.add('hidden');
    document.body.classList.remove('overflow-hidden');
    pendingAction = null;
    isSubmitting = false;
    if (submitBtn) {
      submitBtn.disabled = false;
      submitBtn.classList.remove('opacity-50', 'cursor-not-allowed');
    }
    if (lastFocusedEl && typeof lastFocusedEl.focus === 'function') {
      lastFocusedEl.focus();
    }
    lastFocusedEl = null;
  }

  modal.__closeConfirmModal = closeModal;

  modal.addEventListener('keydown', (e) => {
    if (e.key !== 'Tab' || modal.classList.contains('hidden')) return;
    const focusables = [cancelBtn, submitBtn].filter(el => el && !el.disabled);
    if (!focusables.length) return;
    const first = focusables[0];
    const last = focusables[focusables.length - 1];
    if (e.shiftKey && document.activeElement === first) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && document.activeElement === last) {
      e.preventDefault();
      first.focus();
    }
  });

  modal.querySelectorAll('[data-close-confirm]').forEach(btn => {
    btn.addEventListener('click', closeModal);
  });

  document.addEventListener('click', (e) => {
    const trigger = e.target.closest('[data-confirm], [data-confirm-action], [data-confirm-modal]:not(#global-confirm-modal)');
    if (!trigger || trigger.id === 'global-confirm-modal' || trigger.closest('#global-confirm-modal')) return;
    e.preventDefault();

    const title = trigger.dataset.confirmTitle || 'Konfirmasi Tindakan';
    const message = trigger.dataset.confirm || trigger.dataset.confirmMessage || 'Apakah Anda yakin ingin melanjutkan tindakan ini?';
    const btnText = trigger.dataset.confirmBtn || trigger.dataset.confirmButtonText || 'Ya, Lanjutkan';
    
    // Resolve variant
    let variant = trigger.dataset.confirmVariant;
    if (!variant) {
      if (trigger.dataset.confirmButtonClass?.includes('amber') || trigger.dataset.confirmButtonClass?.includes('warning')) {
        variant = 'warning';
      } else if (trigger.dataset.confirmButtonClass?.includes('emerald') || trigger.dataset.confirmButtonClass?.includes('teal') || trigger.dataset.confirmButtonClass?.includes('primary')) {
        variant = 'primary';
      } else {
        variant = 'danger';
      }
    }

    if (titleEl) titleEl.textContent = title;
    if (messageEl) messageEl.textContent = message;
    if (btnTextEl) btnTextEl.textContent = btnText;

    // Set icon variant
    if (iconDanger) iconDanger.classList.toggle('hidden', variant !== 'danger');
    if (iconPrimary) iconPrimary.classList.toggle('hidden', variant !== 'primary');
    if (iconWarning) iconWarning.classList.toggle('hidden', variant !== 'warning');

    // Set submit button visual variant
    if (submitBtn) {
      submitBtn.disabled = false;
      submitBtn.classList.remove('opacity-50', 'cursor-not-allowed');
      if (variant === 'primary') {
        submitBtn.className = 'h-10 px-5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold uppercase tracking-wider transition-colors cursor-pointer shadow-xs inline-flex items-center gap-1.5';
      } else if (variant === 'warning') {
        submitBtn.className = 'h-10 px-5 rounded-xl bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold uppercase tracking-wider transition-colors cursor-pointer shadow-xs inline-flex items-center gap-1.5';
      } else {
        submitBtn.className = 'h-10 px-5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold uppercase tracking-wider transition-colors cursor-pointer shadow-xs inline-flex items-center gap-1.5';
      }
    }

    const parentForm = trigger.closest('form');
    if (parentForm) {
      pendingAction = () => {
        if (trigger.getAttribute('formaction')) {
          parentForm.action = trigger.getAttribute('formaction');
        } else if (trigger.dataset.confirmAction) {
          parentForm.action = trigger.dataset.confirmAction;
        }
        parentForm.submit();
      };
    } else if (trigger.dataset.confirmAction) {
      pendingAction = () => {
        let actionForm = document.getElementById('global-confirm-dynamic-form');
        if (!actionForm) {
          actionForm = document.createElement('form');
          actionForm.id = 'global-confirm-dynamic-form';
          actionForm.method = 'POST';
          actionForm.className = 'hidden';
          const tokenInput = document.createElement('input');
          tokenInput.type = 'hidden';
          tokenInput.name = '_token';
          tokenInput.value = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || document.querySelector('input[name="_token"]')?.value || '';
          actionForm.appendChild(tokenInput);
          document.body.appendChild(actionForm);
        }

        // Handle HTTP method override jika bukan POST murni
        let methodInput = actionForm.querySelector('input[name="_method"]');
        const customMethod = trigger.dataset.confirmMethod?.toUpperCase();
        if (customMethod && customMethod !== 'POST' && customMethod !== 'GET') {
          if (!methodInput) {
            methodInput = document.createElement('input');
            methodInput.type = 'hidden';
            methodInput.name = '_method';
            actionForm.appendChild(methodInput);
          }
          methodInput.value = customMethod;
        } else if (methodInput) {
          methodInput.remove();
        }

        actionForm.action = trigger.dataset.confirmAction;
        actionForm.submit();
      };
    } else if (trigger.tagName === 'A' && trigger.href) {
      pendingAction = () => {
        window.location.href = trigger.href;
      };
    }

    lastFocusedEl = trigger;
    modal.classList.remove('hidden');
    document.body.classList.add('overflow-hidden');
    setTimeout(() => cancelBtn?.focus(), 0);
  });

  submitBtn?.addEventListener('click', () => {
    if (isSubmitting) return; // Debounce guard against double submission
    if (typeof pendingAction === 'function') {
      isSubmitting = true;
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.classList.add('opacity-50', 'cursor-not-allowed');
      }
      const action = pendingAction;
      action();
      closeModal();
    } else {
      closeModal();
    }
  });
}

// Async & Searchable Select Combobox Engine
function initSearchableSelects() {
  document.querySelectorAll('[data-searchable-select]').forEach(wrapper => {
    if (wrapper.dataset.selectInitialized) return;
    wrapper.dataset.selectInitialized = 'true';

    const trigger = wrapper.querySelector('[data-select-trigger]');
    const dropdown = wrapper.querySelector('[data-select-dropdown]');
    const searchInput = wrapper.querySelector('[data-select-search-input]');
    const hiddenInput = wrapper.querySelector('[data-select-hidden-input]');
    const labelEl = wrapper.querySelector('[data-select-label]');
    const clearBtn = wrapper.querySelector('[data-select-clear]');
    const optionsList = wrapper.querySelector('[data-select-options-list]');
    const loadingEl = wrapper.querySelector('[data-select-loading]');
    const noResultsEl = wrapper.querySelector('[data-select-no-results]');
    const chevronIcon = trigger?.querySelector('.chevron-icon');

    if (!trigger || !dropdown || !optionsList) return;

    const asyncUrl = wrapper.dataset.asyncUrl || '';
    const placeholderText = wrapper.dataset.placeholder || 'Pilih opsi...';
    const clearValue = wrapper.dataset.clearValue ?? '';
    const submitOnChange = wrapper.dataset.submitOnChange === 'true';
    const navigatePrefix = wrapper.dataset.navigatePrefix || '';

    const initialOptionsHtml = optionsList.innerHTML;
    let debounceTimer = null;
    let activeAbort = null;
    let showingAsync = false;

    function syncClearVisibility(val) {
      if (!clearBtn) return;
      const hasVal = val !== null && val !== undefined && String(val) !== '' && String(val) !== String(clearValue);
      clearBtn.classList.toggle('hidden', !hasVal);
      clearBtn.classList.toggle('inline-flex', hasVal);
    }

    function bindOptionTabIndexes() {
      optionsList.querySelectorAll('[data-select-option]').forEach(opt => {
        opt.setAttribute('tabindex', '0');
      });
    }

    function openDropdown() {
      document.querySelectorAll('[data-searchable-select] [data-select-dropdown]:not(.hidden)').forEach(d => {
        if (d !== dropdown) {
          d.classList.add('hidden');
          d.closest('[data-searchable-select]')?.querySelector('.chevron-icon')?.classList.remove('rotate-180');
          d.closest('[data-searchable-select]')?.querySelector('[data-select-trigger]')?.setAttribute('aria-expanded', 'false');
        }
      });

      dropdown.classList.remove('hidden');
      trigger.setAttribute('aria-expanded', 'true');
      chevronIcon?.classList.add('rotate-180');
      if (searchInput) {
        searchInput.value = '';
        restoreInitialOptions();
        setTimeout(() => searchInput.focus(), 50);
      }
    }

    function closeDropdown() {
      dropdown.classList.add('hidden');
      trigger.setAttribute('aria-expanded', 'false');
      chevronIcon?.classList.remove('rotate-180');
      if (activeAbort) {
        activeAbort.abort();
        activeAbort = null;
      }
      if (loadingEl) loadingEl.classList.add('hidden');
    }

    function toggleDropdown() {
      if (dropdown.classList.contains('hidden')) {
        openDropdown();
      } else {
        closeDropdown();
      }
    }

    function restoreInitialOptions() {
      if (showingAsync) {
        optionsList.innerHTML = initialOptionsHtml;
        showingAsync = false;
        bindOptionTabIndexes();
      }
      if (loadingEl) loadingEl.classList.add('hidden');
      filterLocalOptions('');
    }

    function filterLocalOptions(query) {
      const q = query.toLowerCase().trim();
      let matchCount = 0;
      optionsList.querySelectorAll('[data-select-option]').forEach(opt => {
        if (opt.dataset.filteredOut === 'true') {
          opt.classList.add('hidden');
          return;
        }
        const label = (opt.dataset.label || '').toLowerCase();
        const sublabel = (opt.dataset.sublabel || '').toLowerCase();
        const fullText = (opt.textContent || '').toLowerCase();
        const matches = !q || label.includes(q) || sublabel.includes(q) || fullText.includes(q);
        opt.classList.toggle('hidden', !matches);
        if (matches) matchCount++;
      });
      if (noResultsEl) {
        noResultsEl.classList.toggle('hidden', matchCount > 0);
      }
    }

    function renderAsyncResults(items) {
      optionsList.innerHTML = '';
      showingAsync = true;
      const currentVal = String(hiddenInput?.value ?? '');

      if (!Array.isArray(items) || items.length === 0) {
        if (noResultsEl) noResultsEl.classList.remove('hidden');
        return;
      }

      if (noResultsEl) noResultsEl.classList.add('hidden');

      items.forEach(item => {
        const val = String(item.value ?? '');
        const label = String(item.label ?? '');
        const sublabel = String(item.sublabel ?? '');
        const isCurrent = val === currentVal;

        const li = document.createElement('li');
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', isCurrent ? 'true' : 'false');
        li.setAttribute('data-select-option', '');
        li.setAttribute('tabindex', '0');
        li.dataset.value = val;
        li.dataset.label = label;
        li.dataset.sublabel = sublabel;
        if (item.branch_id) li.dataset.branchId = String(item.branch_id);
        li.className = isCurrent
          ? 'px-3 py-2 rounded-xl flex items-center justify-between gap-2 cursor-pointer transition-colors bg-emerald-50 text-emerald-900 font-bold'
          : 'px-3 py-2 rounded-xl flex items-center justify-between gap-2 cursor-pointer transition-colors text-slate-700 hover:bg-slate-100';

        const textWrap = document.createElement('div');
        textWrap.className = 'truncate';

        const labelSpan = document.createElement('span');
        labelSpan.className = 'block truncate';
        labelSpan.textContent = label;
        textWrap.appendChild(labelSpan);

        if (sublabel) {
          const subSpan = document.createElement('span');
          subSpan.className = 'block text-[10px] text-slate-400 font-normal truncate';
          subSpan.textContent = sublabel;
          textWrap.appendChild(subSpan);
        }

        li.appendChild(textWrap);
        optionsList.appendChild(li);
      });
    }

    async function fetchAsyncOptions(query) {
      if (activeAbort) activeAbort.abort();
      activeAbort = new AbortController();

      if (loadingEl) loadingEl.classList.remove('hidden');
      if (noResultsEl) noResultsEl.classList.add('hidden');
      optionsList.innerHTML = '';
      showingAsync = true;

      try {
        const url = new URL(asyncUrl, window.location.origin);
        url.searchParams.set('q', query);
        const res = await fetch(url.toString(), {
          credentials: 'same-origin',
          headers: { 'Accept': 'application/json' },
          signal: activeAbort.signal,
        });
        if (!res.ok) throw new Error('Lookup error');
        const payload = await res.json();
        if (loadingEl) loadingEl.classList.add('hidden');
        renderAsyncResults(payload.results || []);
      } catch (err) {
        if (err.name === 'AbortError') return;
        if (loadingEl) loadingEl.classList.add('hidden');
        if (noResultsEl) noResultsEl.classList.remove('hidden');
      }
    }

    function commitValue(val, label) {
      if (hiddenInput) {
        hiddenInput.value = val;
        hiddenInput.dispatchEvent(new Event('change', { bubbles: true }));
      }

      const isCleared = String(val) === '' || String(val) === String(clearValue);
      if (labelEl) {
        labelEl.textContent = isCleared && !label ? placeholderText : (label || placeholderText);
        labelEl.className = isCleared && !label
          ? 'truncate text-slate-400'
          : 'truncate text-slate-900 font-semibold';
      }

      syncClearVisibility(val);

      if (navigatePrefix && val) {
        const sepIdx = navigatePrefix.indexOf('?');
        const baseNav = sepIdx >= 0 ? navigatePrefix.slice(0, sepIdx) : navigatePrefix;
        const querySuffix = sepIdx >= 0 ? navigatePrefix.slice(sepIdx) : '';
        window.location.href = `${baseNav.replace(/\/$/, '')}/${encodeURIComponent(val)}${querySuffix}`;
        return;
      }

      if (submitOnChange) {
        const parentForm = wrapper.closest('form');
        if (parentForm) {
          parentForm.requestSubmit ? parentForm.requestSubmit() : parentForm.submit();
        }
      }
    }

    function selectOption(opt) {
      const val = opt.dataset.value ?? '';
      const label = opt.dataset.label ?? '';

      optionsList.querySelectorAll('[data-select-option]').forEach(o => {
        const isCurrent = o === opt;
        o.setAttribute('aria-selected', isCurrent ? 'true' : 'false');
        o.className = isCurrent
          ? 'px-3 py-2 rounded-xl flex items-center justify-between gap-2 cursor-pointer transition-colors bg-emerald-50 text-emerald-900 font-bold'
          : 'px-3 py-2 rounded-xl flex items-center justify-between gap-2 cursor-pointer transition-colors text-slate-700 hover:bg-slate-100';
      });

      commitValue(val, label);
      closeDropdown();
      trigger.focus();
    }

    bindOptionTabIndexes();
    syncClearVisibility(hiddenInput?.value ?? '');

    if (clearBtn) {
      const handleClear = (e) => {
        e.stopPropagation();
        e.preventDefault();
        optionsList.querySelectorAll('[data-select-option]').forEach(o => {
          o.setAttribute('aria-selected', 'false');
          o.className = 'px-3 py-2 rounded-xl flex items-center justify-between gap-2 cursor-pointer transition-colors text-slate-700 hover:bg-slate-100';
        });
        commitValue(clearValue, '');
        closeDropdown();
        trigger.focus();
      };
      clearBtn.addEventListener('click', handleClear);
      clearBtn.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') handleClear(e);
      });
    }

    trigger.addEventListener('click', (e) => {
      if (e.target.closest('[data-select-clear]')) return;
      e.stopPropagation();
      toggleDropdown();
    });

    searchInput?.addEventListener('input', (e) => {
      const val = e.target.value;
      clearTimeout(debounceTimer);
      if (asyncUrl && val.trim().length > 0) {
        if (loadingEl) loadingEl.classList.remove('hidden');
        if (noResultsEl) noResultsEl.classList.add('hidden');
        debounceTimer = setTimeout(() => fetchAsyncOptions(val.trim()), 300);
      } else if (asyncUrl && val.trim().length === 0) {
        restoreInitialOptions();
      } else {
        filterLocalOptions(val);
      }
    });

    searchInput?.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        closeDropdown();
        trigger.focus();
      } else if (e.key === 'ArrowDown') {
        e.preventDefault();
        const firstVisible = optionsList.querySelector('[data-select-option]:not(.hidden)');
        firstVisible?.focus();
      } else if (e.key === 'Enter') {
        e.preventDefault();
        const visibleOptions = optionsList.querySelectorAll('[data-select-option]:not(.hidden)');
        if (visibleOptions.length > 0) {
          selectOption(visibleOptions[0]);
        }
      }
    });

    optionsList.addEventListener('click', (e) => {
      const opt = e.target.closest('[data-select-option]');
      if (!opt) return;
      e.stopPropagation();
      selectOption(opt);
    });

    optionsList.addEventListener('keydown', (e) => {
      const opt = e.target.closest('[data-select-option]');
      if (!opt) return;
      if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        selectOption(opt);
      } else if (e.key === 'ArrowDown') {
        e.preventDefault();
        let next = opt.nextElementSibling;
        while (next && (next.classList.contains('hidden') || !next.hasAttribute('data-select-option'))) {
          next = next.nextElementSibling;
        }
        next?.focus();
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        let prev = opt.previousElementSibling;
        while (prev && (prev.classList.contains('hidden') || !prev.hasAttribute('data-select-option'))) {
          prev = prev.previousElementSibling;
        }
        if (prev) {
          prev.focus();
        } else {
          searchInput?.focus();
        }
      } else if (e.key === 'Escape') {
        closeDropdown();
        trigger.focus();
      }
    });

    document.addEventListener('click', (e) => {
      if (!wrapper.contains(e.target)) {
        closeDropdown();
      }
    });
  });
}

// Inisialisasi Fitur saat DOM siap
// Sinkronisasi Multi-Persistensi Perangkat (Cookie + LocalStorage)
function initDeviceTokenPersistence() {
  try {
    const metaToken = document.querySelector('meta[name="device-token"]')?.content?.trim();
    const localToken = localStorage.getItem('hrd_device')?.trim();

    if (metaToken && (!localToken || localToken !== metaToken)) {
      localStorage.setItem('hrd_device', metaToken);
    }

    const effectiveToken = localStorage.getItem('hrd_device') || metaToken;
    if (effectiveToken) {
      document.querySelectorAll('.device-token-input').forEach(input => {
        if (!input.value) input.value = effectiveToken;
      });
    }

    document.addEventListener('submit', (e) => {
      const form = e.target;
      if (!form) return;
      const tokenInput = form.querySelector('.device-token-input') || form.elements?.device_token;
      if (tokenInput && !tokenInput.value) {
        const stored = localStorage.getItem('hrd_device');
        if (stored) tokenInput.value = stored;
      }
    }, true);
  } catch (e) {}
}

function initDebouncedTableSearch() {
  document.querySelectorAll('input[data-table-search]').forEach(input => {
    if (input.dataset.debounceInitialized) return;
    input.dataset.debounceInitialized = 'true';
    const form = input.closest('form');
    if (!form) return;

    let timerId = null;
    let lastSubmitted = input.value;
    input.addEventListener('input', () => {
      clearTimeout(timerId);
      timerId = setTimeout(() => {
        if (input.value !== lastSubmitted) {
          lastSubmitted = input.value;
          form.requestSubmit ? form.requestSubmit() : form.submit();
        }
      }, 400);
    });
  });
}

function initDataActionHandlers() {
  document.addEventListener('click', (e) => {
    const printBtn = e.target.closest('[data-print-page]');
    if (printBtn) {
      e.preventDefault();
      window.print();
      return;
    }

    const backBtn = e.target.closest('[data-history-back]');
    if (backBtn) {
      e.preventDefault();
      window.history.back();
      return;
    }

    const reloadBtn = e.target.closest('[data-reload-page]');
    if (reloadBtn) {
      e.preventDefault();
      window.location.reload();
      return;
    }

    const copyBtn = e.target.closest('[data-copy-text], [data-copy-url]');
    if (copyBtn) {
      e.preventDefault();
      const value = copyBtn.dataset.copyText ?? copyBtn.dataset.copyUrl ?? copyBtn.dataset.url ?? '';
      if (!value || !navigator.clipboard?.writeText) return;
      navigator.clipboard.writeText(value).then(() => {
        if (copyBtn.dataset.copyToast) {
          window.showToast?.({ type: 'success', message: copyBtn.dataset.copyToast });
          return;
        }
        const labelNode = copyBtn.dataset.copyLabelSelector
          ? copyBtn.querySelector(copyBtn.dataset.copyLabelSelector)
          : copyBtn;
        if (labelNode) {
          const prev = labelNode.textContent;
          labelNode.textContent = 'Tersalin!';
          setTimeout(() => { labelNode.textContent = prev; }, 2000);
        }
      }).catch(() => {});
      return;
    }

    const pwBtn = e.target.closest('[data-toggle-input-password]');
    if (pwBtn) {
      e.preventDefault();
      const targetId = pwBtn.dataset.toggleInputPassword;
      const inp = targetId ? document.getElementById(targetId) : null;
      if (inp) {
        inp.type = inp.type === 'password' ? 'text' : 'password';
        pwBtn.textContent = inp.type === 'password' ? 'Lihat' : 'Tutup';
      }
      return;
    }

    const ipBtn = e.target.closest('[data-append-ip]');
    if (ipBtn) {
      e.preventDefault();
      const target = document.getElementById(ipBtn.dataset.ipTarget || 'network_ips');
      const ip = ipBtn.dataset.appendIp || '';
      if (target && ip) {
        const list = target.value.split(/[\s,;]+/).filter(Boolean);
        if (!list.includes(ip)) {
          target.value = (target.value.trim() ? target.value.trim() + ', ' : '') + ip;
        }
      }
      return;
    }

    const toggleEl = e.target.closest('[data-toggle-hidden], [data-show-target], [data-hide-target]');
    if (toggleEl) {
      if (toggleEl.dataset.toggleHidden) {
        const el = document.getElementById(toggleEl.dataset.toggleHidden);
        el?.classList.toggle('hidden');
      }
      if (toggleEl.dataset.showTarget) {
        const el = document.getElementById(toggleEl.dataset.showTarget);
        el?.classList.remove('hidden');
      }
      if (toggleEl.dataset.hideTarget) {
        const el = document.getElementById(toggleEl.dataset.hideTarget);
        el?.classList.add('hidden');
      }
      if (toggleEl.dataset.focusTarget) {
        document.getElementById(toggleEl.dataset.focusTarget)?.focus();
      }
    }
  });

  document.addEventListener('change', (e) => {
    const fileInput = e.target.closest('[data-file-name-target]');
    if (fileInput) {
      const target = document.getElementById(fileInput.dataset.fileNameTarget);
      if (target) target.textContent = fileInput.files?.[0]?.name || '';
    }
  });
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', () => {
    initToastNotifications();
    initKeyboardShortcuts();
    initConfirmModal();
    initSearchableSelects();
    initDebouncedTableSearch();
    initDeviceTokenPersistence();
    initDataActionHandlers();
  });
} else {
  initToastNotifications();
  initKeyboardShortcuts();
  initConfirmModal();
  initSearchableSelects();
  initDebouncedTableSearch();
  initDeviceTokenPersistence();
  initDataActionHandlers();
}

// Selfie check-in: hanya dari kamera langsung (getUserMedia), tidak ada unggah dari galeri.
document.querySelectorAll('[data-selfie-block]').forEach(block => {
  const video = block.querySelector('.selfie-video');
  const preview = block.querySelector('.selfie-preview');
  const canvas = block.querySelector('.selfie-canvas');
  const input = block.querySelector('.selfie-input');
  const time = block.querySelector('.selfie-time');
  const status = block.querySelector('.selfie-status');
  const openBtn = block.querySelector('[data-selfie-open]');
  const shootBtn = block.querySelector('[data-selfie-shoot]');
  const retakeBtn = block.querySelector('[data-selfie-retake]');
  let stream = null;

  const stop = () => { stream?.getTracks().forEach(t => t.stop()); stream = null; };
  const open = async () => {
    input.value = ''; time.value = '';
    preview.hidden = true; retakeBtn.hidden = true;
    try {
      stream = await navigator.mediaDevices.getUserMedia({video: {facingMode: 'user', width: {ideal: 720}}, audio: false});
      video.srcObject = stream; video.hidden = false; await video.play();
      openBtn.hidden = true; shootBtn.hidden = false;
      status.textContent = 'Arahkan wajah ke kamera, lalu tekan Jepret.';
    } catch {
      status.textContent = 'Kamera tidak bisa dibuka. Izinkan akses kamera untuk situs ini, lalu coba lagi.';
    }
  };
  openBtn.addEventListener('click', open);
  retakeBtn.addEventListener('click', open);
  shootBtn.addEventListener('click', () => {
    if (!video.videoWidth) return;
    const scale = Math.min(1, 720 / video.videoWidth);
    canvas.width = Math.round(video.videoWidth * scale);
    canvas.height = Math.round(video.videoHeight * scale);
    canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
    input.value = canvas.toDataURL('image/jpeg', 0.85);
    time.value = String(Date.now());
    preview.src = input.value; preview.hidden = false;
    video.hidden = true; shootBtn.hidden = true; retakeBtn.hidden = false;
    stop();
    status.textContent = 'Selfie siap. Lanjutkan check-in.';
  });
  window.addEventListener('pagehide', stop);
});
