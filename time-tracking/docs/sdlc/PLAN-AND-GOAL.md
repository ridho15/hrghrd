# Plan & Goal Verification — `/sdlc-promax` Time Tracking (`docs/sdlc/PLAN-AND-GOAL.md`)

---

## 1. Gerbang Tujuan

| Unsur | Isi | Lolos? |
| :--- | :--- | :---: |
| **Tujuan (satu kalimat)** | Meningkatkan kepatuhan keamanan OWASP, keandalan sesi/audit, 4 kontrak UI/data, dan cakupan uji otomatis aplikasi web Time Tracking (`time-tracking/`) tanpa merusak kompatibilitas `HrgTracker.exe` dan HRIS Laravel. | [x] |
| **Hasil terukur** | `100%` mutasi dashboard memakai cookie `HttpOnly` + CSRF + audit log; `0` pemakaian `alert()`/`confirm()`/`prompt()` & native `<select id="emp-select">`; pagination/filter URL-synced di 5 daftar admin; `0` kode HTTP/istilah teknis di UI; seluruh tes API (`25+`) dan E2E Playwright (`QA-01..QA-17`) PASS. | [x] |
| **Kriteria selesai** | (1) Dokumen `docs/sdlc/` disetujui; (2) `npm test` PASS dengan uji cookie/CSRF/SSRF/rate-limit/pagination; (3) E2E Playwright PASS (`QA-01..QA-17`, `DV-01..DV-08`); (4) Integrasi Docker `:3017` ↔ HRIS `:8017` PASS & `QA-UAT-MATRIX.md` terisi bukti. | [x] |
| **Ruang lingkup** | `time-tracking/src/*`, `time-tracking/public/*`, `time-tracking/db/postgres-schema.sql`, `time-tracking/test/*`, `time-tracking/docs/sdlc/*`. | [x] |
| **Non-goals** | Rekompilasi binary C# `HrgTracker.exe`, perubahan kontrak payload agent `/api/agent/heartbeat` & `/api/agent/activity`, atau migrasi framework JS (React/Vite). | [x] |

---

## 2. Gerbang Rencana

### 2.1 Pemeriksaan Terhadap Keadaan Nyata (`commit 6c5c5e2`)

| Asumsi Rencana | Bukti Aktual (`file:baris`) | Status |
| :--- | :--- | :---: |
| Sesi saat ini tersimpan in-memory & di `sessionStorage` browser | `auth.mjs:14` (`new Map()`), `app.js:6,170`, `me.js:4,68` | Terbukti |
| Ada 10 `alert()`, 7 `confirm()`, 1 `prompt()` di dashboard | `app.js:401,406,411,478,554,575,627,650,655,658,663,747,748,751,756,760,761,817,819` | Terbukti |
| Pilihan karyawan memakai native `<select>` tanpa pencarian | `index.html:59`, `app.js:200-208` | Terbukti |
| `approve`/`reject` timesheet tidak memakai modal konfirmasi | `app.js:466-481` | Terbukti |
| Endpoint agent & webhook offline belum punya proteksi penuh | `server.mjs:414-416,698-702`, `alerts.mjs:15-22` | Terbukti |
| Pesan HTTP/Inggris bocor ke UI | `app.js:69,75`, `me.js:43`, `server.mjs:531,539,608,635,735,746` | Terbukti |
| Desktop `HrgTracker.exe` memakai Bearer token `agentToken`/`deviceToken` | `time-tracking/agent/ApiClient.cs` & `server.mjs:414-475` | Terbukti |

*(Catatan kompatibilitas krusial: portal `/me.html` dan `HrgTracker.exe` sama-sama memanggil `/api/agent/*`! `HrgTracker.exe` tetap harus dilayani lewat `Authorization: Bearer`, sedangkan browser `/me.html` akan masuk lewat endpoint/cookie portal khusus `/api/portal/login` + cookie `HttpOnly` agar `HrgTracker.exe` tidak terpengaruh sama sekali!)*

### 2.2 Urutan Tugas & Ketergantungan

| No | Tugas | Tahap | Bergantung | Risiko & Mitigasi | Rollback |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **T-01** | Finalisasi & review `docs/sdlc/*` bersama user | `S-01` | — | Lingkup melebar → batasi di `time-tracking/` | Hapus `docs/sdlc/` |
| **T-02** | Tambah tabel `sessions` & `audit_logs` + migrasi aditif SQLite & `postgres-schema.sql` | `S-02` | `T-01` | Tabel eksisting rusak → `CREATE TABLE IF NOT EXISTS` | `DROP TABLE` baru |
| **T-03** | Implementasi cookie `HttpOnly; SameSite=Lax`, CSRF header, sesi persisten DB untuk Dashboard & Portal `/me.html` (pertahankan Bearer `authAgent` untuk `HrgTracker.exe`) | `S-02` | `T-02` | Tes lama pakai `Authorization: Bearer` di `/api/admin/*` → uji kedua mode / update test helper + validasi keamanan | Kembalikan header token session |
| **T-04** | Tambah rate limiting `/api/agent/*` & `/api/portal/*`, SSRF guard `alert_webhook_url`, serta pencatatan `audit_logs` | `S-02` | `T-02` | DNS lookup timeout di webhook validation → parse IP & regex host lokal sinkron + DNS guard ber-timeout pendek | Revert fungsi validasi webhook |
| **T-05** | Terapkan Friendly Message layer + `referenceCode` (`TT-ERR-XXXX`) di `server.mjs`, `app.js`, `me.js` | `S-03` | `T-03` | Test lama mencocokkan pesan error lama → cek & perbarui kontrak assertion test secara transparan | Revert error mapper |
| **T-06** | Implementasi komponen UI Vanilla: `AlertContainer`, `ConfirmModal`, `AsyncSearchSelect`, dan pagination + URL query sync | `S-03` | `T-05` | Strict CSP (`script-src 'self'`) → dilarang inline event handler, semua event di-bind dari file JS module/static di `public/` | Kembalikan `public/app.js` lama |
| **T-07** | Tambah Playwright E2E (`QA-01..QA-17`), kontrol negatif, rekonsiliasi `DV-01..DV-08`, rebuild Docker, & isi `QA-UAT-MATRIX.md` | `S-04` | `T-06` | Browser headless timeout di Docker → pakai `127.0.0.1` + `waitUntil: 'load'` | Revert image Docker |

---

## 3. Matriks Keterlacakan PRD → Tugas → Tes → QA

| Butir PRD | Tugas | Berkas Tes | Baris QA / DV | Status |
| :--- | :--- | :--- | :--- | :---: |
| `F-01`, `SEC-04`, `SEC-05` | `T-02`, `T-03`, `T-04` | `api.test.mjs`, `e2e.test.mjs` | `QA-07`, `QA-10`, `QA-11`, `QA-12` | **Tuntas** |
| `F-02` | `T-06` | `api.test.mjs`, `e2e.test.mjs` | `QA-02`, `DV-02` | **Tuntas** |
| `F-03` | `T-06` | `api.test.mjs`, `e2e.test.mjs` | `QA-01`, `QA-13..QA-16`, `DV-01..DV-08` | **Tuntas** |
| `F-04` | `T-05`, `T-06` | `e2e.test.mjs` | `QA-03`, `QA-17` | **Tuntas** |
| `F-05` | `T-06` | `e2e.test.mjs` | `QA-04`, `QA-05`, `QA-06` | **Tuntas** |
| `F-06`, `SEC-09`, `SEC-10` | `T-04` | `api.test.mjs`, `e2e.test.mjs` | `QA-08`, `QA-09` | **Tuntas** |

---

## 4. Persetujuan Tercatat *(Diisi Setelah User Menyetujui Tahap 1)*

| Dokumen yang disetujui | Versi / Hash | Penyetuju | Tanggal | Kutipan / bukti persetujuan |
| :--- | :--- | :--- | :--- | :--- |
| Tahap 1 Blueprint (`DELTA-PRD`, `ROADMAP`, `PLAN-AND-GOAL`, `MESSAGE-CATALOG`, `COMPLEXITY-DECISIONS`) | `6c5c5e2` / v1.0 | User / Product Owner | `2026-12-15` | *"1. ya saya setuju / 2. ya saya setuju"* |

---

## 5. Log Perubahan Rencana
| Tanggal | Perubahan | Alasan | Dampak | Disetujui ulang oleh |
| :--- | :--- | :--- | :--- | :--- |
| — | — | — | — | — |

---

## 6. Gerbang Tujuan Tercapai *(Diisi Setelah Tahap 4 Selesai)*
| Kriteria Selesai | Hasil | Bukti | Selisih |
| :--- | :---: | :--- | :--- |
| 1. Dokumen `docs/sdlc/` lengkap & disetujui | **Tuntas** | `time-tracking/docs/sdlc/*.md` | — |
| 2. Security hardening (`SEC-01..SEC-10`) PASS | **Tuntas** | `test/api.test.mjs` (cookie `HttpOnly`, CSRF `403`, SSRF `400`, rate limit `429`, `audit_logs`) | — |
| 3. 4 UI Contracts & Friendly Message terpasang | **Tuntas** | `public/ui/*.js`, `src/messages.mjs`, `0` native `alert()`/`confirm()`/`prompt()` | — |
| 4. Suite tes + Playwright E2E + Docker verifikasi PASS | **Tuntas** | `npm test` (27/27 PASS), `test/e2e.test.mjs` (5/5 PASS), `:3017` & `:8017/kpi` live PASS | `UAT-05` menunggu review bahasa langsung User/PO |
