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
| **H-03** | Ganti `alert()` native di `org-chart/index.blade.php:246` & `map-picker.blade.php:348,368,403,407` dengan `window.showToast` | Hasil grep `alert(` pada `resources/views/` + Playwright `QA-B06` | `S-02` | **Tuntas** *(Build + E2E browser `org-chart` PASS; interaksi tombol GPS `map-picker` belum diuji browser)* |
| **H-04** | Deduplikasi toast, debounced search `400ms` (`data-table-search`), & focus trap `ConfirmModal` di `resources/js/app.js` | `resources/js/app.js`, `table-toolbar.blade.php`, Playwright `QA-B03/06/08` | `S-02` | **Tuntas** *(Playwright Chromium E2E verified)* |
| **H-05** | Penguatan assertion rekonsiliasi numerik `QA-15` di `time-tracking/test/e2e.test.mjs` | `time-tracking/test/e2e.test.mjs:217-237` | `S-02` | **Tuntas** |
| **H-06** | Endpoint Async Searchable Combobox (`/lookups/*`) & migrasi `<select>` relasional pada Blade (`77 -> 49` native `<select>`, `18 -> 46` `<x-searchable-select>`) | `AsyncLookupControllerTest` (`4/4` PASS), Playwright `QA-B03/04/09` (`/lookups/branches`, `/lookups/employees`, self-scope RBAC) | `S-03` | **Tuntas** *(Playwright E2E + `631/631` PHPUnit PASS)* |
| **H-07** | Eliminasi `'unsafe-inline'` CSP: nonce per-request (`Vite::useCspNonce()`) & migrasi `<script>` / atribut `on*=` di Blade | `SecurityHeadersTest` (`2/2`), `634/634` PHPUnit, & Playwright `qa-hris-1797391788700` (`QA-B01..B10`: `0` CSP violation / `0` pageerror) | `S-04` | **Tuntas** *(Verified browser Chromium E2E pada subhimpunan rute inti; rute `map-picker`/`kiosk-qr` belum diuji klik browser)* |
| **K-01** | Pencarian debounced, filter skor/tracker, sort, & paginasi server-side di `/kpi` + detail KPI & log aktivitas `/kpi/{userId}` | `KpiController`, `KpiService`, `TimeTrackingKpiClient`, `kpi.blade.php`, `kpi-show.blade.php`, `server.mjs` (`/api/integration/hris/kpi/employee`) | `KPI-01` | **Tuntas** *(`KpiPageTest` + `634/634` PHPUnit + dual-server Playwright `qa-kpi-1797409819473` PASS)* |
| **K-02** | Pelacakan website + breakdown multi-app di `time-tracking` & Windows Agent + sinkronisasi `/kpi/categories` | `db.mjs`, `kpi.mjs`, `server.mjs` (`/api/integration/hris/categories`), `kpi-categories.blade.php`, `time-tracking/agent/*.cs` (`v0.4.0`) | `KPI-02` | **Tuntas (Backend/UI/Test PASS; binary `.exe` belum dibuild lokal)** *(Time Tracking `28/28` + `5/5`, `634/634` PHPUnit, Playwright `QA-K01..K04` PASS; `HrgTracker.exe` butuh CI GitHub Actions / `.NET 8 Desktop SDK`)* |

## 3. Kriteria Keluar Per Tahap
- **S-01:** Seluruh dokumen `docs/sdlc/` Core HRIS terbentuk dan `time-tracking/docs/sdlc/` sinkron dengan `HEAD`.
- **S-02:** Tes PHPUnit baru untuk halaman error ramah + `HRIS-ERR-XXXX` lulus; `0` `alert(` di `org-chart` & `map-picker`; `vite build`, `vendor\bin\phpunit`, `npm test`, dan `e2e.test.mjs` lulus 100%.
- **S-03:** Endpoint async search tersedia, komponen `searchable-select` mendukung async fetch, dan seluruh `<select>` relasional >5 opsi termigrasi + teruji.
- **S-04:** `0` `<script>` tanpa nonce, `0` atribut `on*=` di Blade, `'unsafe-inline'` dihapus dari `script-src` di `SecurityHeaders.php`, dan lulus uji browser/E2E.
- **KPI-01 & KPI-02:** Pencarian/filter/paginasi `/kpi`, detail & timeline log `/kpi/{userId}` berproteksi RBAC, pelacakan website & multi-app ter-sinkron dengan `/kpi/categories`, lulus tes otomatis & dual-server E2E Chromium.
