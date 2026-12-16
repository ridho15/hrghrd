# Staged Roadmap & Tracker — P2 Penyelarasan `/sdlc-promax` Core HRIS

---

## 1. Work Size Check
- Menyentuh >1 modul (`errors/*`, `bootstrap/app.php`, `resources/js/app.js`, `org-chart`, `map-picker`, `77` elemen `<select>`, `18` `<script>` + `86` `on*=` di ~24 Blade view).
- **Hasil:** **Wajib dipecah menjadi 4 tahap (`S-01..S-04`)**.

## 2. Inventaris Tertutup (`commit 4829735`)
| ID | Item | Bukti Sumber (`file` / hitungan) | Tahap | Status |
| :--- | :--- | :--- | :---: | :---: |
| **H-01** | Inisialisasi `docs/sdlc/` Core HRIS & sinkronisasi `time-tracking/docs/sdlc/` ke `HEAD` | Root tanpa `docs/sdlc/`; `time-tracking/docs/sdlc/PROJECT-MAP.md` stale di `6c5c5e2` | `S-01` | **Tuntas** |
| **H-02** | Hapus kode HTTP & jargon teknis dari `errors/{403,404,409,419,500}.blade.php` + logging `referenceCode` `HRIS-ERR-XXXX` di `bootstrap/app.php` | `resources/views/errors/*.blade.php` | `S-02` | **Tuntas** |
| **H-03** | Ganti `alert()` native di `org-chart/index.blade.php:246` & `map-picker.blade.php:348,368,403,407` dengan `window.showToast` | Hasil grep `alert(` pada `resources/views/` | `S-02` | **Tuntas** *(Static & Vite build verified; Laravel browser E2E pending)* |
| **H-04** | Deduplikasi toast, debounced search `400ms` (`data-table-search`), & focus trap `ConfirmModal` di `resources/js/app.js` | `resources/js/app.js:290-554`, `table-toolbar.blade.php` | `S-02` | **Tuntas** *(Vite build verified; Laravel browser E2E pending)* |
| **H-05** | Penguatan assertion rekonsiliasi numerik `QA-15` di `time-tracking/test/e2e.test.mjs` | `time-tracking/test/e2e.test.mjs:217-237` | `S-02` | **Tuntas** |
| **H-06** | Endpoint Async Searchable Combobox (`/lookups/*`) & migrasi `<select>` relasional pada Blade (`77 -> 49` native `<select>`, `18 -> 46` `<x-searchable-select>`) | Grep `<select\b` = `49` (sisa enum kecil, import CSV, & modal dinamis JS-coupled); `x-searchable-select` = `46` | `S-03` | **Tuntas** *(Endpoint + Build + 629 PHPUnit PASS; E2E browser Blade pending)* |
| **H-07** | Eliminasi `'unsafe-inline'` CSP: nonce per-request (`Vite::useCspNonce()`) & migrasi `<script>` / atribut `on*=` di Blade | `SecurityHeaders.php`, `resources/js/app.js`, & 27 Blade views (`SecurityHeadersTest`: `0` inline `on*=`, `0` nonceless `<script>`) | `S-04` | **Tuntas (Code/Static/CSP Verified)** *(SecurityHeadersTest 2/2, Vite build, 630/630 PHPUnit PASS; E2E browser Blade belum dijalankan)* |

## 3. Kriteria Keluar Per Tahap
- **S-01:** Seluruh dokumen `docs/sdlc/` Core HRIS terbentuk dan `time-tracking/docs/sdlc/` sinkron dengan `HEAD`.
- **S-02:** Tes PHPUnit baru untuk halaman error ramah + `HRIS-ERR-XXXX` lulus; `0` `alert(` di `org-chart` & `map-picker`; `vite build`, `vendor\bin\phpunit`, `npm test`, dan `e2e.test.mjs` lulus 100%.
- **S-03:** Endpoint async search tersedia, komponen `searchable-select` mendukung async fetch, dan seluruh `<select>` relasional >5 opsi termigrasi + teruji.
- **S-04:** `0` `<script>` tanpa nonce, `0` atribut `on*=` di Blade, `'unsafe-inline'` dihapus dari `script-src` di `SecurityHeaders.php`, dan lulus uji browser/E2E.
