# QA Test Matrix & UAT Sign-off — Core HRIS (`docs/sdlc/QA-UAT-MATRIX.md`)

> **Aturan bukti:** Baris hanya boleh dicentang `[x]` setelah dieksekusi pada build target dengan kolom **Bukti** dan **Commit / Build** terisi.

| Test ID | Skenario | Kategori | Hasil yang Diharapkan | Status | Bukti | Commit / Build |
| :--- | :--- | :--- | :--- | :---: | :--- | :--- |
| **HRIS-QA-01** | Route `/dev-login-employee` ditolak | Security (`SEC-01`) | HTTP `404` & sesi tetap guest | [x] | `AuthAndRbacNegativeTest::test_dev_login_employee_backdoor_route_is_not_accessible` | `4829735` |
| **HRIS-QA-02** | Header CSP tanpa `'unsafe-eval'` + `object-src 'none'` | Security (`SEC-03`) | Header keamanan terpasang lengkap | [x] | `SecurityHeadersTest::test_security_headers_are_present_in_responses` | `4829735` |
| **HRIS-QA-03** | Zero advisory `composer audit` & prod `npm audit` | Security (`SEC-08`) | `0` vulnerability advisories | [x] | `composer audit --no-interaction`, `npm audit --omit=dev --json` | `4829735` |
| **HRIS-QA-04** | Halaman error `403`/`404`/`409`/`419`/`500` bebas kode HTTP & jargon + `HRIS-ERR-XXXX` pada 500 | Friendly Message | Tidak ada string `"Kode Status"`, `"Internal Server"`, `"CSRF"`; 500 menampilkan `HRIS-ERR-` & log tersimpan | [x] | `FriendlyErrorAndReferenceCodeTest` (`2/2` PASS, `50` assertions) | `4829735+S02` |
| **HRIS-QA-05** | `window.showToast` anti-XSS + deduplikasi & zero `alert()` di `org-chart`/`map-picker`, debounced search, focus trap modal | Standar UI / Security | Tidak ada `alert(` pada file target; toast dedup + debounced search + modal focus trap terbundel | [ ] | Static check (`0` `alert(` di file target) + `vite build` PASS; **browser E2E Laravel belum dijalankan** | `4829735+S02` |
| **HRIS-QA-06** | Time Tracking `QA-15` rekonsiliasi numerik lintas Tracker/Ringkasan/API/CSV/HTML Report | Verifikasi Data | Angka `working_seconds`, `keystrokes`, `mouse_moves`, `score` identik lintas API/CSV/HTML/UI | [x] | `time-tracking`: `npm test` (`27/27` PASS) & `npm run test:e2e` (`5/5` PASS) | `4829735+S02` |
| **HRIS-QA-07** | Async Searchable Combobox (`/lookups/*`) & migrasi `<select>` relasional | Standar UI / Security | Endpoint ter-scope RBAC (`SEC-01`), loading/clear/empty state, migrasi `<select>` relasional berdiri sendiri | [x] | `AsyncLookupControllerTest` (`4/4` PASS), `629/629` PHPUnit, `vite build`; *(catatan: uji klik browser JS pada Blade belum dijalankan)* | `4829735+S03` |
| **HRIS-QA-08** | Strict CSP tanpa `'unsafe-inline'` pada `script-src` | Security (`SEC-03`) | `0` inline `on*=` & seluruh tombol/halaman tetap berfungsi | [ ] | *(Target Tahap S-04)* | — |
