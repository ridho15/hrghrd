# Delta-PRD: Penerapan Standar `/sdlc-promax` pada Web Time Tracking (`docs/sdlc/DELTA-PRD.md`)

---

## 1. Ringkasan Eksekutif & Informasi Proyek
- **Nama Aplikasi / Modul:** HR Group Time Tracking & KPI Web App (`time-tracking/`)
- **Mode Siklus SDLC:** Brownfield Hardening & Compliance Upgrade (dari commit `6c5c5e2`)
- **Tech Stack Utama:** Node.js `>=22.13` (`node:http`, `node:crypto`), Vanilla ES Modules (`public/app.js`, `public/me.js`), CSS tokens (`public/styles.css`)
- **Database Engine:** SQLite (`node:sqlite` WAL mode) dengan skema cermin PostgreSQL (`db/postgres-schema.sql`)
- **Target Pengguna:** Super Admin HR/IT, Manajer Cabang, Karyawan (`portal /me.html`), Desktop Agent (`HrgTracker.exe`), serta Sistem HRIS Laravel
- **Tujuan Bisnis Utama:** Memastikan aplikasi web Time Tracking aman sesuai OWASP (`SEC-01..SEC-10`), skalabel untuk puluhan hingga ratusan karyawan lewat pagination/search/combobox, bebas pesan error mentah, dan terverifikasi penuh lintas UI, API, dan DB.
- **Hasil Terukur:**
  1. `0` secret/session token di `sessionStorage`; sesi memakai cookie `HttpOnly; SameSite=Lax` yang bertahan lintas restart via tabel `sessions`.
  2. `100%` endpoint `/api/agent/*` memiliki rate limit; `alert_webhook_url` menolak IP internal/loopback/metadata; aksi sensitif tercatat di `audit_logs`.
  3. `0` `window.alert()` / `confirm()` / `prompt()` tersisa di `public/*.js`; `0` `<select>` native untuk daftar karyawan relasional (`#emp-select`); seluruh tabel/daftar utama mendukung server pagination + pencarian debounced + query URL.
  4. `0` kode status HTTP atau pesan error Inggris/teknis tampil ke pengguna; `100%` kegagalan 5xx menyertakan `referenceCode`.
  5. Seluruh tes API & E2E Playwright (`QA-01..QA-17`) serta `QA-UAT-MATRIX.md` berstatus terverifikasi berbukti.
- **Ruang Lingkup:** `time-tracking/src/`, `time-tracking/public/`, `time-tracking/db/`, dan `time-tracking/test/`.
- **Non-goals:**
  - Tidak mengubah protokol API desktop agent (`/api/agent/heartbeat`, `/api/agent/activity`) yang dipakai oleh `HrgTracker.exe`.
  - Tidak mengubah kontrak webhook HRIS (`/api/integration/hris/*`).
  - Tidak menambah React/Vite/Tailwind bundler pada `time-tracking/` (diusulkan ke `COMPLEXITY-DECISIONS.md` untuk menjaga zero-dependency).
- **Profil Proyek:** Internal + Produksi (`HR Group Enterprise HRIS companion`)
- **Persetujuan PRD:** Disetujui oleh User / Product Owner pada `2026-12-15` (`v1.0`, commit `6c5c5e2`)

---

## 2. Role-Based Access Control (RBAC) Matrix

| Role | Cakupan Akses Modul | Read | Create | Update | Delete / Destruktif | Kontrol Server Wajib |
| :--- | :--- | :---: | :---: | :---: | :---: | :--- |
| **Admin** (`role=admin`) | Seluruh fitur dashboard (`Tracker`, `Ringkasan`, `Rincian`, `Approval`, `Pengaturan`) | Semua karyawan, device, token, audit log | Karyawan, device, pengguna dashboard | Setting, kategori, status karyawan/device, review timesheet | Hapus user, hapus webhook, nonaktifkan karyawan/device, rotasi token | Cookie sesi `HttpOnly`, CSRF header untuk mutasi, `hasRole(['admin'])` |
| **Manajer** (`role=manager`) | Monitoring & approval timesheet | Data karyawan & device (tanpa token rahasia), KPI, timeline, timesheet | — | Review timesheet (`approved`/`rejected`) | ❌ (`403`) | `hasRole(['admin','manager'])`, admin-only block membalas `403` ramah |
| **Karyawan** (`/me.html`) | Portal data pribadi & kirim timesheet | Data pribadi & timesheet sendiri saja (`emp.id`) | Kirim timesheet pribadi (`POST /api/agent/timesheets`) | — | ❌ | Cookie sesi portal / agent token, rate-limit, scoping `emp.id` |
| **Desktop Agent** (`HrgTracker.exe`) | Heartbeat & ingest interval 10 menit | Config `target_hours`, pemakai PC saat ini | Interval aktivitas (`activity_intervals`) | Heartbeat status | ❌ | Bearer `agent_token` / `device_token` |
| **HRIS Laravel** | Sinkronisasi cabang/karyawan, check-in/out, pull KPI | `/api/integration/hris/kpi`, `/employees/:id`, `/branches/:code/devices` | Sync & device cabang | Rotasi token pegawai, sesi device | Deactivate via sync | HMAC-SHA256 `{timestamp}.{payload}` + replay window `300s` |

---

## 3. Arsitektur, Alur Sesi & Skema Data (Mermaid)

### 3.1 Batas Kepercayaan (*Trust Boundaries*) & Komponen
```mermaid
flowchart TD
    Browser["Browser Admin / Manajer / Karyawan"] -->|"HTTPS/HTTP Cookie HttpOnly + X-CSRF-Token"| Server["Node HTTP Server (server.mjs)"]
    Agent["HrgTracker.exe Desktop Agent"] -->|"Bearer agent_token / device_token"| Server
    HRIS["Aplikasi Web HRIS (Laravel)"] -->|"HMAC-SHA256 Signed Integration"| Server
    Server -->|"Prepared Statements"| SQLite[("SQLite DB (WAL)")]
    Server -->|"SSRF-Checked External Webhook"| Webhook["Webhook Slack / Teams Eksternal"]
```

### 3.2 Alur Autentikasi Cookie, Sesi Persisten & CSRF (`SEC-04`, `SEC-05`)
```mermaid
sequenceDiagram
    participant U as Browser Dashboard / Portal
    participant S as server.mjs
    participant A as auth.mjs + SQLite sessions

    U->>S: POST /api/login (username, password)
    S->>A: rateLimited(ip, username) & verify scrypt
    A->>A: Buat session_id + csrf_token -> INSERT sessions
    A-->>S: Set-Cookie hrg_sid (HttpOnly, SameSite=Lax) + csrf_token
    S-->>U: 200 {role, username, csrf_token}
    U->>S: POST /api/admin/... (Cookie hrg_sid + Header X-CSRF-Token)
    S->>A: Validasi session aktif di SQLite + timingSafeEqual(csrf_token)
    A-->>S: Session valid (userId, role)
    S-->>U: 200 OK + catat audit_logs bila aksi sensitif
```

### 3.3 Perubahan Skema Database (Aditif Zero Data-Loss)
```mermaid
erDiagram
    users ||--o{ sessions : "memiliki"
    employees ||--o{ sessions : "portal_me"
    users ||--o{ audit_logs : "pelaku"
    sessions {
        TEXT id PK
        TEXT kind "dashboard | portal"
        INTEGER user_id
        INTEGER employee_id
        TEXT role
        TEXT csrf_token
        TEXT expires_at
        TEXT created_at
    }
    audit_logs {
        INTEGER id PK
        TEXT actor
        TEXT actor_role
        TEXT action
        TEXT target_type
        TEXT target_id
        TEXT detail
        TEXT reference_code
        TEXT created_at
    }
```

---

## 4. Threat Model Ringan (`SEC-01..SEC-10`)

| Batas / Aset | Ancaman | Kontrol Penutup (`SEC`) | Tahap |
| :--- | :--- | :--- | :---: |
| Browser ↔ API | Pencurian token sesi di `sessionStorage` bila terjadi injeksi script | Cookie `HttpOnly; SameSite=Lax; Secure` (`TRUST_PROXY`/HTTPS aware), tidak menyimpan secret sesi di `sessionStorage` (`SEC-05`) | Tahap 2 |
| Browser ↔ API (Mutasi) | Cross-Site Request Forgery saat memakai cookie sesi | Verifikasi header `X-CSRF-Token` dari sesi SQLite + cek header `Origin`/`Referer` pada seluruh `POST`/`DELETE` berbasis cookie (`SEC-04`) | Tahap 2 |
| `/me.html` & `/api/agent/*` | Brute-force token agent melalui `/api/agent/me` atau login | Rate limit per IP (`rateLimitedAgent(ip)`) membalas `429` dengan pesan ramah tanpa membocorkan apakah token mirip (`SEC-05`) | Tahap 2 |
| `alerts.mjs` Webhook Outbound | SSRF ke layanan internal (`127.0.0.1`, `169.254.169.254`, `10.0.0.0/8`, `time_tracking`, `mysql`) | Tolak hostname lokal (`localhost`, `.local`, `.internal`, tanpa TLD publik) serta resolve DNS & blokir IPv4/IPv6 private/loopback/link-local sebelum simpan & sebelum `fetch` (`SEC-10`) | Tahap 2 |
| Aksi Admin & Approval | Tidak ada jejak audit saat rotasi token / hapus user / ubah webhook | Catat `actor`, `action`, `target_type`, `target_id`, ringkasan aman (tanpa token/password) ke tabel `audit_logs` (`SEC-09`) | Tahap 2 |

### 4.1 Checklist Keamanan `SEC-01..SEC-10`
| ID | Risiko | Kontrol Wajib | Target Status |
| :--- | :--- | :--- | :---: |
| **SEC-01** | Broken Access Control / IDOR | Otorisasi role & object-scoping per endpoint di server (`401`/`403`) | Ya |
| **SEC-02** | Injeksi SQL / Payload | Prepared statements di `db.mjs`, validasi skema ketat di `server.mjs` | Ya |
| **SEC-03** | XSS | `esc()` pada seluruh template HTML JS/SSR + CSP `script-src 'self'` | Ya |
| **SEC-04** | CSRF | Cookie `SameSite=Lax` + wajib `X-CSRF-Token` di setiap mutasi sesi browser | Ya (Tahap 2) |
| **SEC-05** | Autentikasi & Sesi | Cookie `HttpOnly` + `Secure` (saat HTTPS/proxy), sesi persisten di SQLite, rate limit login + `/api/agent/*` | Ya (Tahap 2) |
| **SEC-06** | Security Misconfiguration | `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, no stack trace | Ya |
| **SEC-07** | Secret & Konfigurasi | Zero secret di klien/repo; `.env` ter-ignore; password default ditolak/ditandai keras di production | Ya |
| **SEC-08** | Komponen Rentan | Zero third-party npm deps; runtime Node LTS diaudit versi | Ya |
| **SEC-09** | Logging & Audit | Tabel `audit_logs` untuk aksi sensitif; log teknis pakai `referenceCode` tanpa token | Ya (Tahap 2) |
| **SEC-10** | Upload & SSRF | Validasi webhook anti-SSRF (blokir IP privat/loopback); upload file: **Tidak berlaku** (fitur unggah berkas belum/tidak ada) | Ya (Tahap 2) |

---

## 5. Spesifikasi Fitur & No-Happy-Path (`F-01..F-06`)

| ID | Fitur | Alur Utama | Skenario Kegagalan (*No Happy Path*) | Penanganan UI & Solusi |
| :--- | :--- | :--- | :--- | :--- |
| **F-01** | Sesi Cookie Aman & CSRF | Login dashboard & `/me.html` menukar kredensial dengan cookie `HttpOnly` + token CSRF; refresh tetap login; logout menghapus row sesi DB | Sesi kadaluwarsa saat form disubmit (`401`); salah password berulang (`429`); restart server | Alert ramah di `AlertContainer`; input form tidak hilang; login kembali melanjutkan state URL |
| **F-02** | Combobox Karyawan (`AsyncSearchSelect`) | Pada tab `Tracker` & `Rincian`, pengguna mengetik nama/departemen di combobox -> pencarian ke server (debounced `350ms`) -> pilih karyawan -> URL & tampilan update | Kata kunci tidak cocok; koneksi putus; navigasi hanya pakai keyboard | Indikator `"Mencari karyawan..."`, empty state `"Karyawan tidak ditemukan"`, ArrowUp/Down/Enter/Esc bekerja |
| **F-03** | Pagination, Search & URL Sync Daftar | Tab `Ringkasan`, `Approval`, `Pengaturan -> Kelola karyawan / Komputer / Kategori aplikasi` memakai pagination (`page`, `limit`, `total`), debounced search (`350ms`), dan sinkron `?tab=...&page=...&q=...&status=...` | Halaman melebihi total; reload browser di tengah filter; jumlah data `0` | Halaman otomatis terkoreksi ke batas valid; URL mempertahankan posisi & filter saat refresh |
| **F-04** | Alert Deduplikasi & Submit Lock (`AlertContainer`) | Semua form & aksi tombol mengunci tombol submit dengan status memuat; alert muncul terpusat di atas view tanpa `window.alert()` / `prompt()` | Rapid multi-click `3x`; kegagalan `5xx` atau offline; salin token tanpa Clipboard API | Hanya `1` alert tampil per ID deterministik; tombol terkunci sampai selesai; kode bantuan `TT-ERR-XXXX` |
| **F-05** | Modal Konfirmasi Terstandar (`ConfirmModal`) | 7 aksi destruktif/kritis Pengaturan + `Setujui`/`Tolak` timesheet membuka modal menyebut nama entitas, dampak, tombol batal (`Esc`), dan tombol aksi spesifik | Tekan `Escape`; klik backdrop; tekan tombol konfirmasi 2x cepat | `Tab` terkunci di dalam modal (*Focus Trap*); scroll terkunci; tombol aksi disabled selama `fetch` |
| **F-06** | Anti-SSRF & Audit Log | Setting webhook menolak URL internal; aksi penting menulis ke `audit_logs` | URL mengarah ke `127.0.0.1` / `169.254.169.254` / `localhost` | Ditolak validasi `422` dengan pesan ramah di `#alert-msg` tanpa bocor error jaringan |

### 5.1 Matriks Kepatuhan Standar UI & Data
| Halaman / Bagian | Strategi List | Pencarian & Multi-Filter URL-Synced | Combobox Asinkron | Modal Konfirmasi |
| :--- | :--- | :--- | :--- | :--- |
| `Tracker` & `Rincian` | Timeline per tanggal (`max 24h/hari`) | `?tab=tracker&emp=ID&day=YYYY-MM-DD` | Combobox **Karyawan** (`/api/admin/employees?q=...&limit=20`) | — |
| `Ringkasan KPI` | Pagination (`page`, `limit=10/25/50`, `total`) | `?tab=summary&day=...&q=...&state=...&page=...` | — | — |
| `Approval` Timesheet | Pagination (`page`, `limit=10/25`, `total`) | `?tab=approval&status=submitted|approved|rejected|all&q=...&page=...` | — | `Setujui` & `Tolak` timesheet |
| `Pengaturan` (Karyawan, Komputer, Kategori) | Pagination/search terpadu per bagian (`limit=10`) | Filter pencarian nama/label/aplikasi + `?emp_page=...` | — | Nonaktifkan karyawan/PC, Token baru, Akhiri sesi PC, Hapus user, Hapus webhook |

---

## 6. Matriks Verifikasi Data (`DV-01..DV-08`)

| ID | Lokasi / Komponen | Informasi | Sumber Data | Aturan Hitung & Format | Cara Verifikasi | Status |
| :--- | :--- | :--- | :--- | :--- | :--- | :---: |
| **DV-01** | Toolbar Daftar (`Ringkasan`/`Approval`/`Karyawan`) | `"Menampilkan X–Y dari Z data"` | `GET /api/admin/...` → `total` | Hitung baris terfilter sebelum `LIMIT/OFFSET` | Playwright + query `SELECT COUNT(*)` SQLite untuk filter identik | [x] |
| **DV-02** | Kartu Fokus `Tracker` & `/me.html` | `Waktu kerja` (`H:MM jam`) & `% target` | `activity_intervals` (`active_seconds + idle_seconds`) | Rentang hari lokal TZ karyawan; `min(100, work / (target_hours * 3600) * 100)` | Bandingkan layar dengan API & query `SUM(active_seconds + idle_seconds)` UTC | [x] |
| **DV-03** | Kartu Metrik `Tracker` | `Waktu aktif %`, `Skor KPI`, `Ketikan`, `Gerakan mouse` | `kpi.mjs` (`employeeSummary`) | `50% jam aktif/target + 20% aktivitas + 30% produktif`; ribuan format `id-ID` (`1.670`) | Cocokkan dengan perhitungan rumus manual & DB sum | [x] |
| **DV-04** | Panel `Pemakaian aplikasi` | % Produktif & menit per kategori | `activity_intervals JOIN app_categories` | Pembulatan `Math.round(sec / 60)` per kelas; `0` saat kosong (tanpa `NaN`) | Tes kategori diubah lalu verifikasi angka konsisten setelah muat ulang | [x] |
| **DV-05** | Timeline `Aktivitas per 10 menit` | Label jam lokal & durasi per slot | `activity_intervals.started_at` (UTC) | Konversi ke `tzOf(empId)`; data `23:30 UTC` tampil hari berikutnya di WIB | Uji unit & Playwright data interval pukul `17:30Z` (`00:30 WIB` esok hari) | [x] |
| **DV-06** | Badge `Approval` & Daftar Timesheet | Jumlah `PENDING` di nav + `tracked_seconds` | `timesheets` (`status='submitted'`) | Format periode `id-ID`; badge tersembunyi bila `0` | Bandingkan angka badge dengan `COUNT(*) WHERE status='submitted'` | [x] |
| **DV-07** | Badge Status Agent & `Komputer bersama` | `Online` / `Dijeda` / `Offline` / `Agent belum terpasang` | `agent_status` + `device_sessions` | Offline bila selisih menit >= `offline_threshold_min` | Bandingkan state dengan selisih waktu DB | [x] |
| **DV-08** | Ekspor CSV & PDF (`Ringkasan`) | Baris & kolom `kpi_*.csv` + `/api/admin/report` | `allEmployeesSummary(range)` | Formula-injection guarded (`'`), nilai identik dengan `Ringkasan` untuk rentang sama | Rekonsiliasi baris, jam, ketikan, dan skor CSV vs HTML report vs API | [x] |

---

## 7. Safe Database Schema Migration Diff (Zero Data-Loss)

| Tabel | Perubahan | Tipe & Constraint | Nullable / Default | Strategi Aman | Rollback |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `sessions` *(baru)* | Buat tabel sesi | `id TEXT PK, kind TEXT, user_id INT, employee_id INT, role TEXT, csrf_token TEXT, expires_at TEXT, created_at TEXT` | `NOT NULL` pada field inti, `user_id`/`employee_id` nullable | `CREATE TABLE IF NOT EXISTS` aditif; sinkronkan ke `postgres-schema.sql` | `DROP TABLE IF EXISTS sessions;` (kembali ke sesi terhapus) |
| `audit_logs` *(baru)* | Buat tabel audit | `id INTEGER PK, actor TEXT, actor_role TEXT, action TEXT, target_type TEXT, target_id TEXT, detail TEXT, reference_code TEXT, created_at TEXT` | `target_id`/`detail`/`reference_code` nullable | `CREATE TABLE IF NOT EXISTS` + indeks waktu DESC; nol dampak data lama | `DROP TABLE IF EXISTS audit_logs;` |
