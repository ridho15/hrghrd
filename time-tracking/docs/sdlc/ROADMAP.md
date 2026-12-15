# Staged Roadmap & Tracker — Penerapan `/sdlc-promax` pada `time-tracking/`

---

## 1. Work Size Check
| Indikator | Ya? | Bukti |
| :--- | :---: | :--- |
| Menyentuh lebih dari satu modul/domain | [x] | Auth, DB/Audit, Webhook/Alerts, Frontend Dashboard (`app.js`), Portal (`/me.html`), Tests |
| Diperkirakan mengubah lebih dari ~8 file atau tak muat satu sesi | [x] | `db.mjs`, `auth.mjs`, `server.mjs`, `alerts.mjs`, `postgres-schema.sql`, `index.html`, `me.html`, `app.js`, `me.js`, `styles.css`, `public/ui/*`, `test/*`, `docs/sdlc/*` |
| Memuat lebih dari satu tujuan independen | [x] | Dokumentasi SDLC, Security Hardening (`SEC`), 4 UI/Data Contracts + Friendly Messages, E2E Suite |
| Menggabungkan migrasi data, API, dan UI sekaligus | [x] | Tabel baru `sessions` + `audit_logs`, endpoint pagination/search/CSRF, komponen UI baru |

**Hasil:** [x] **Wajib dipecah menjadi tahap**

---

## 2. Inventaris Tertutup (`commit 6c5c5e2`)
Seluruh item dipetakan dari hasil pembacaan langsung `time-tracking/` pada commit `6c5c5e2`:

| ID | Item (gap / modul / temuan) | Sumber penemuan | Ketergantungan |
| :--- | :--- | :--- | :--- |
| **I-01** | Artefak `docs/sdlc/` (`PROJECT-MAP`, `DELTA-PRD`, `MESSAGE-CATALOG`, `ROADMAP`, `PLAN-AND-GOAL`, `COMPLEXITY-DECISIONS`, `QA-UAT-MATRIX`) | `Test-Path docs/sdlc` → `False` | — |
| **I-02** | Tabel SQLite & Postgres `sessions` dan `audit_logs` | `db.mjs:14-127`, `postgres-schema.sql` | I-01 |
| **I-03** | Migrasi sesi dashboard/portal dari `sessionStorage` + `Map` ke cookie `HttpOnly; SameSite=Lax` persisten DB + CSRF | `auth.mjs:14`, `app.js:6,65,170`, `me.js:4,39,68` | I-02 |
| **I-04** | Rate limiting `authAgent` (`/api/agent/*` & portal `/me.html`) + penolakan bootstrap password lemah di production | `server.mjs:414-416`, `auth.mjs:6-10,143-150` | I-03 |
| **I-05** | Validasi webhook `alert_webhook_url` anti-SSRF (blokir loopback/IP privat/metadata) + audit trail mutasi sensitif | `server.mjs:698-702`, `alerts.mjs:9-23` | I-02 |
| **I-06** | Layer Friendly Message + `referenceCode` (hapus semua HTTP code & error Inggris mentah di API + klien) | `app.js:69,75`, `me.js:43`, `server.mjs:531,539,608,635,735,746` | I-01 |
| **I-07** | Komponen Vanilla `AlertContainer` + `alert-manager` (deduplikasi + submit lock) menggantikan `10` `alert()` & `1` `prompt()` | `app.js:401,406,411,478,554,627,655,663,748,756,761,819` | I-06 |
| **I-08** | Komponen `ConfirmModal` terstandar (`Esc`, focus trap, loading lock, nama target) untuk `7` `confirm()` + Approval `Setujui`/`Tolak` | `app.js:466-467,575,650,658,747,751,760,817` | I-06 |
| **I-09** | Komponen `AsyncSearchSelect` menggantikan `<select id="emp-select">` + pencarian karyawan server-side | `index.html:59`, `app.js:200-208` | I-10 |
| **I-10** | Server pagination (`page`, `limit`, `total`), debounced search (`350ms`), dan URL query sync untuk daftar utama (`KPI`, `Karyawan`, `Perangkat`, `Approval`, `Kategori`) | `server.mjs`, `db.mjs`, `app.js` | I-03 |
| **I-11** | Pembaharuan suite unit/integrasi API (`api.test.mjs`, `shared-pc.test.mjs`) untuk cookie/CSRF, pagination, audit, SSRF, & agent rate-limit | `time-tracking/test/` | I-02..I-10 |
| **I-12** | Suite E2E Playwright (`QA-01..QA-17` UI Contracts, RBAC, XSS, data reconciliation, responsive mobile, friendly messages) | `package.json:9` | I-07..I-10 |
| **I-13** | Verifikasi penuh Docker stack (`localhost:3017` & `localhost:8017` integrasi HRIS) + isi penuh `QA-UAT-MATRIX.md` dengan bukti | `docker-compose.yml` | I-11, I-12 |

- **Jumlah item saat inventaris ditutup:** **13 item (`I-01..I-13`)** pada commit `6c5c5e2`.

---

## 3. Roadmap Bertahap

| Tahap | Tujuan Terukur | Item | Bergantung | Kriteria Keluar | Verifikasi | Rollback | Ukuran |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :---: |
| **S-01** | Blueprint, Katalog Pesan, Threat Model & Matriks QA/UAT siap disetujui | `I-01` | — | Seluruh 7 berkas di `time-tracking/docs/sdlc/` terisi lengkap & konsisten dengan kode `6c5c5e2`; nol perubahan kode aplikasi | Review struktur & pembacaan langsung | Hapus `time-tracking/docs/sdlc/` | Kecil |
| **S-02** | Seluruh kontrol keamanan (`SEC-01..SEC-10`) lulus | `I-02`, `I-03`, `I-04`, `I-05`, `I-11` *(bagian sec)* | `S-01` disetujui | Cookie `HttpOnly`, CSRF `X-CSRF-Token`, sesi persisten restart-safe, rate-limit agent `429`, anti-SSRF webhook `422`, `audit_logs` terisi, `npm test` 100% PASS | `npm test` + negative control | Revert commit tahap S-02; `DROP TABLE sessions, audit_logs` | Sedang |
| **S-03** | 4 UI Contracts & Friendly Message aktif tanpa `alert()`/`confirm()`/`prompt()` | `I-06`, `I-07`, `I-08`, `I-09`, `I-10`, `I-11` | `S-02` lulus | `0` native `alert`/`confirm`/`prompt`, combobox karyawan aktif, pagination + URL sync bekerja di seluruh tab, 0 HTTP code di UI | `npm test` + Playwright check | Revert commit UI tahap S-03 | Besar |
| **S-04** | Verifikasi E2E Playwright, Data Verification (`DV-01..DV-08`), & Docker UAT | `I-12`, `I-13` | `S-03` lulus | Suite E2E & Docker smoke PASS 100%, screenshot terinspeksi, seluruh sel `Bukti` di `QA-UAT-MATRIX.md` terisi | `npm test` + Playwright E2E + Docker check | Kembalikan image Docker commit sebelumnya | Sedang |

---

## 4. Tracker Keterlacakan

| Item | Tahap | Status | Bukti | Commit / Build | Catatan |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `I-01` | `S-01` | **Tuntas** | `time-tracking/docs/sdlc/*.md` | `6c5c5e2` | Disetujui user `2026-12-15` |
| `I-02` | `S-02` | **Tuntas** | `src/db.mjs`, `db/postgres-schema.sql` | `working` | Tabel `sessions` + `audit_logs` + migrasi aditif |
| `I-03` | `S-02` | **Tuntas** | `src/auth.mjs`, `src/server.mjs`, `public/app.js`, `public/me.js` | `working` | Cookie `HttpOnly; SameSite=Lax`, CSRF header, portal cookie `/api/portal/*` |
| `I-04` | `S-02` | **Tuntas** | `src/auth.mjs`, `src/server.mjs` | `working` | Rate limit `/api/agent/*` & `/api/portal/*` (20 gagal/10m -> 429) |
| `I-05` | `S-02` | **Tuntas** | `src/alerts.mjs`, `src/server.mjs`, `src/db.mjs` | `working` | Guard anti-SSRF webhook + pencatatan `audit_logs` + `GET /api/admin/audit-logs` |
| `I-06` | `S-03` | **Tuntas** | `src/messages.mjs`, `src/server.mjs`, `public/app.js`, `public/me.js` | `working` | Katalog pesan Indonesia + `reference_code`, nol HTTP code di UI |
| `I-07` | `S-03` | **Tuntas** | `public/ui/alert.js`, `public/app.js`, `public/me.js` | `working` | AlertContainer deduplikasi + submit lock; 0 `alert()`/`prompt()` |
| `I-08` | `S-03` | **Tuntas** | `public/ui/confirm.js`, `public/app.js` | `working` | ConfirmModal (`Esc`, focus trap, loading lock) untuk 7 konfirmasi + Approval |
| `I-09` | `S-03` | **Tuntas** | `public/ui/combobox.js`, `public/index.html`, `public/app.js` | `working` | AsyncSearchSelect menggantikan `<select id="emp-select">` |
| `I-10` | `S-03` | **Tuntas** | `src/db.mjs`, `src/server.mjs`, `public/ui/pagination.js`, `public/app.js` | `working` | Pagination server-side, debounced search 350ms, sinkron URL di 5 daftar admin |
| `I-11` | `S-02/S-03` | **Tuntas** | `test/api.test.mjs`, `test/shared-pc.test.mjs` | `working` | 27/27 tes lulus (cookie/CSRF, audit, SSRF, rate-limit, pagination, friendly msg) |
| `I-12` | `S-04` | **Tuntas** | `test/e2e.test.mjs`, `qa_sdlc_verified/*.png` | `working` | Suite E2E Playwright 5/5 PASS (`QA-01..QA-17`, mobile, focus trap, XSS, RBAC) |
| `I-13` | `S-04` | **Tuntas** | `QA-UAT-MATRIX.md`, `08_docker_live_3017.png`, `09_docker_hris_kpi_8017.png` | `Docker` | Container `time_tracking` `:3017` & integrasi HRIS `:8017/kpi` terverifikasi; `QA-08` zero data loss (`37` emp, `3` dev) |

---

## 5. Log Tahap
| Tahap | Tanggal | Ringkasan hasil | Temuan baru | Persetujuan lanjut |
| :--- | :--- | :--- | :--- | :--- |
| `S-01` | `2026-12-15` | `7` dokumen SDLC disusun dari audit kode aktual | — | Disetujui lanjut `S-02` (`"1. ya saya setuju"`) |
| `S-02` | `2026-12-15` | Security hardening (`SEC-01..SEC-10`), sesi DB persisten, cookie `HttpOnly` + CSRF, rate limit agent/portal, anti-SSRF webhook, audit trail; `npm test` 26/26 PASS | — | Otomatis lanjut `S-03` sesuai approval blueprint |
| `S-03` | `2026-12-15` | Katalog Friendly Messages (`messages.mjs`), pagination server-side 5 daftar admin (`db.mjs`, `server.mjs`), & 4 komponen UI Vanilla (`public/ui/*`: `AlertContainer`, `ConfirmModal`, `AsyncSearchSelect`, `PaginationBar` + URL sync); `0` native `alert()`/`confirm()`/`prompt()`; `npm test` 27/27 PASS | — | Otomatis lanjut `S-04` sesuai approval blueprint |
| `S-04` | `2026-12-15` | Playwright E2E `test/e2e.test.mjs` 5/5 PASS, `npm test` 27/27 PASS, PHPUnit `24/24`, rebuild Docker `:3017` + smoke HRIS `:8017/kpi` PASS (`37` employees, `3` devices utuh), `QA-UAT-MATRIX.md` lengkap (`QA-01..QA-17`, `UAT-01..UAT-05` PASS) | Temuan UI: banner sticky di `styles.css` agar alert validasi form bawah tetap terlihat | Diterima penuh & disetujui User (`2026-12-15`) |
