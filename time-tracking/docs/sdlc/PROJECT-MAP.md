# Project Map — HR Group Time Tracking (`time-tracking/`)

Peta struktur modul `time-tracking/` sebagai rujukan efisien untuk penerapan `/sdlc-promax`.

> Peta adalah **petunjuk, bukan bukti**. Sebelum mengedit, buka file aslinya dan pastikan simbol serta barisnya ada (*Focused Change Protocol*).

## Header
- **Dibuat / diperbarui pada:** 2026-12-16
- **Hash commit saat dipetakan:** `4829735`
- **Cakupan:** Modul web, API, skema DB, dan suite tes di `time-tracking/` (companion desktop C# `time-tracking/agent/` dicatat sebagai batas terpisah; disarankan HTTPS wajib di instalasi produksi)
- **Dibuat dengan:** Pembacaan langsung kode + `graphify-out/`
- **Perintah tes:** `npm test` (`27` tes API/shared-PC) & `npm run test:e2e` (`5` tes Playwright) di `d:\Website\hrghrd\time-tracking`
- **Versi kunci:** Node `>= 22.13` (`node:sqlite` built-in, runtime lokal `v24.9.0`, container `node:22-alpine`); zero npm runtime dependencies

## Cara Memeriksa Keusangan
```bash
git rev-parse --short HEAD
git diff --name-only 4829735..HEAD -- time-tracking/
```

## Modul
| Modul | Tanggung jawab | Lokasi | Rute / endpoint utama | Tabel | Pemanggil / dependensi utama | Tes | Titik rawan | Hash |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **HTTP Server & Router** | Routing API agent, integrasi HRIS, auth dashboard, admin/manager API, static assets, security headers | `time-tracking/src/server.mjs` | `/api/health`, `/api/login`, `/api/logout`, `/api/agent/*`, `/api/admin/*`, `/api/integration/hris/*`, `/` | Semua via `db.mjs` | Node `http`/`https`/`crypto`, `db.mjs`, `auth.mjs`, `kpi.mjs`, `report.mjs`, `alerts.mjs` | `api.test.mjs`, `shared-pc.test.mjs` | CSP, HMAC verification, JSON payload bounds, validasi input | `6c5c5e2` |
| **Database Layer (SQLite)** | Koneksi WAL, migrasi aditif, CRUD karyawan, interval, kategori, device, session komputer bersama, timesheet, alerts, user dashboard | `time-tracking/src/db.mjs` | — (dipanggil `server.mjs`, `kpi.mjs`, `alerts.mjs`, `auth.mjs`) | `employees`, `activity_intervals`, `agent_status`, `app_categories`, `app_settings`, `users`, `agent_alerts`, `timesheets`, `devices`, `device_sessions` | `node:sqlite` (`DatabaseSync`) | `api.test.mjs`, `shared-pc.test.mjs` | Sinkronisasi skema dengan `db/postgres-schema.sql`, uniqueness interval & default device | `6c5c5e2` |
| **Auth & Session** | Hashing `scrypt`, session dashboard in-memory (akan dimigrasi ke SQLite + cookie), rate-limit login, autentikasi token agent/device | `time-tracking/src/auth.mjs` | `/api/login`, `/api/logout`, middleware `hasRole`, `authAgent` | `users`, `employees`, `devices` | `node:crypto`, `db.mjs` | `api.test.mjs`, `shared-pc.test.mjs` | Sesi hilang saat restart (`Map`), `authAgent` belum kena rate-limit | `6c5c5e2` |
| **KPI Engine** | Agregasi interval per karyawan & hari kerja, skor KPI (50/20/30), daftar `top_apps`, timeline harian | `time-tracking/src/kpi.mjs` | `/api/admin/kpi`, `/api/agent/me`, `/api/admin/employees/:id/timeline`, `/api/integration/hris/kpi` | `employees`, `activity_intervals`, `app_categories` | `db.mjs`, `tz.mjs` | `api.test.mjs`, `shared-pc.test.mjs` | Timezone batas hari lokal, pembulatan `activityPct` & `score` | `6c5c5e2` |
| **Alerts Monitor** | Pemantauan periodik status offline/online agent dan pengiriman webhook eksternal | `time-tracking/src/alerts.mjs` | Background timer tiap 60 detik | `agent_status`, `agent_alerts`, `app_settings` | `db.mjs`, `fetch` eksternal | `api.test.mjs` | Validasi URL webhook terhadap IP lokal/SSRF | `6c5c5e2` |
| **Printable Report** | Render laporan HTML self-contained untuk cetak/PDF KPI karyawan | `time-tracking/src/report.mjs` | `GET /api/admin/report` | via `kpi.mjs` | `kpi.mjs` | `api.test.mjs` (partial) | Escape XSS via `esc()`, konsistensi angka dengan UI & CSV | `6c5c5e2` |
| **Timezone Utils** | Validasi IANA TZ, konversi rentang tanggal lokal ke UTC, hitung hari kerja (Sen–Jum + hari libur aktif) | `time-tracking/src/tz.mjs` | — (helper) | — | `Intl.DateTimeFormat` | `api.test.mjs` | Pergantian tanggal UTC 23:xx ke WIB | `6c5c5e2` |
| **Dashboard Admin/Manager** | UI SPA 5 tab (`Tracker`, `Ringkasan`, `Rincian`, `Approval`, `Pengaturan`) | `time-tracking/public/index.html`, `app.js`, `styles.css` | `/`, `favicon.svg` | — (consume `/api/admin/*`) | `sessionStorage`, `fetch`, `window.alert/confirm` *(target refactor)* | Belum ada E2E di `package.json` | `<select>` native karyawan, 10 `alert()`, 7 `confirm()`, tanpa pagination/URL filter | `6c5c5e2` |
| **Portal Karyawan** | UI mandiri read-only karyawan melihat waktu kerja & kirim timesheet | `time-tracking/public/me.html`, `me.js`, `styles.css` | `/me.html` | — (consume `/api/agent/me`, `/api/agent/timesheets`) | `sessionStorage`, `fetch` | Belum ada E2E di `package.json` | Penyimpanan token di `sessionStorage`, fallback pesan HTTP mentah | `6c5c5e2` |

## Alur Data Utama
| Alur | Input -> Proses -> Simpan -> Tampil -> Ekspor |
| :--- | :--- |
| **Aktivitas Agent** | Desktop Agent `HrgTracker.exe` -> `POST /api/agent/activity` (`validateInterval`, `deviceEmployeeForInterval`) -> `activity_intervals` (`ON CONFLICT DO NOTHING`) -> `kpi.mjs` -> Dashboard (`Tracker`, `Ringkasan`, `Rincian`, `/me.html`) & HRIS `/kpi` -> `export/kpi.csv` & `/api/admin/report` |
| **Sinkronisasi HRIS & Komputer Bersama** | HRIS (`User`/`Branch`/`time-tracking:sync` + check-in QR/cabang) -> signed webhook `/api/integration/hris/sync` & `/attendance` -> `employees` & `devices` & `device_sessions` -> Heartbeat `POST /api/agent/heartbeat` & HRIS `/branches/{id}` & `/people/{id}` |
| **Timesheet & Approval** | Karyawan via `/me.html` -> `POST /api/agent/timesheets` (`hasOverlappingTimesheet`, `trackedSeconds`) -> `timesheets` (`submitted`) -> Admin/Manajer di tab `Approval` -> `POST /api/admin/timesheets/:id/review` -> `timesheets` (`approved`/`rejected`) |

## Konvensi Proyek
- Bahasa antarmuka pengguna: Bahasa Indonesia sehari-hari tanpa istilah teknis.
- Tidak memakai bundler JS; file statis dilayani langsung dari `public/` dengan CSP strict (dilarang inline `<script>` / `onclick`).
- Semua SQL ditulis di `src/db.mjs` dan dijaga sinkron dengan `db/postgres-schema.sql`.
