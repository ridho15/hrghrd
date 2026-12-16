# Delta-PRD: Penyelarasan Standar `/sdlc-promax` Core HRIS (`docs/sdlc/DELTA-PRD.md`)

---

## 1. Ringkasan Eksekutif & Profil Proyek
- **Nama Aplikasi:** HR Group Enterprise HRIS (Core Laravel)
- **Mode Siklus SDLC:** Brownfield Hardening & Compliance Upgrade (basis `4829735`, pasca-penyelesaian P0 & P1)
- **Profil Proyek:** Internal + Produksi
- **Tujuan Terukur P2:**
  1. `0` kode status HTTP (`403`/`404`/`409`/`419`/`500`) dan istilah teknis (`Internal Server`, `CSRF`) tampil di halaman error Blade; error `500` menghasilkan `referenceCode` (`HRIS-ERR-XXXX`) yang tercatat di log aplikasi.
  2. `0` panggilan `alert()` / `confirm()` / `prompt()` native pada JS Blade (`org-chart/index.blade.php`, `map-picker.blade.php`).
  3. Toast notifikasi terdeduplikasi dan pencarian tabel mendukung *debounce* (`400ms`) tanpa memutus submit form manual.
  4. Modal konfirmasi global menerapkan *focus trap* (`Tab`/`Shift+Tab`) untuk aksesibilitas.
  5. Tahap lanjutan (`S-03` Async Combobox + migrasi `<select>`, `S-04` eliminasi `'unsafe-inline'` CSP) dipetakan penuh dalam inventaris tertutup di `ROADMAP.md`.

## 2. Arsitektur Trust Boundaries
```mermaid
flowchart TD
    Browser["Browser Karyawan / Manajer / HR / Admin"] -->|"HTTPS Cookie Session + CSRF + SecurityHeaders"| Web["Laravel Web Routes (routes/web.php)"]
    Mobile["Mobile App / API Client"] -->|"Sanctum Bearer Token"| Api["Laravel REST API (/api/v1/*)"]
    Candidate["Kandidat Onboarding"] -->|"Token Unik + Throttle 15/m"| Portal["CandidatePortalController"]
    Web --> Services["Domain Services & Access RBAC"]
    Api --> Services
    Portal --> Services
    Services -->|"Parameterized Eloquent / DB"| MySQL[("MySQL 8.4 / SQLite Test")]
    Services -->|"HMAC-SHA256 Signed HTTP"| TT["Time Tracking Companion (:3000)"]
```

## 3. Spesifikasi Fitur P2 (`P2-01..P2-05`)
| ID | Fitur | Tahap | Kriteria Selesai |
| :--- | :--- | :---: | :--- |
| **P2-01** | Halaman Error Ramah & `referenceCode` 5xx | `S-02` | `403`/`404`/`409`/`419`/`500` bebas kode HTTP & jargon teknis; exception 5xx di `bootstrap/app.php` mencatat `HRIS-ERR-XXXX` ke log dan menampilkannya ke layar. |
| **P2-02** | Eliminasi `alert()` Native & Toast Deduplikasi | `S-02` | `org-chart` & `map-picker` memakai `window.showToast`; notifikasi berulang dengan jenis+pesan sama menggabungkan counter (`2×`) tanpa menumpuk. |
| **P2-03** | Debounced Search Toolbar & Modal Focus Trap | `S-02` | `input[data-table-search]` auto-submit `400ms` setelah berhenti mengetik; `#global-confirm-modal` mengunci navigasi `Tab` dan mengembalikan fokus saat ditutup. |
| **P2-04** | Async Searchable Combobox & Eliminasi `<select>` Relasional (`77` elemen) | `S-03` | Endpoint pencarian async karyawan/cabang/posisi + refactor komponen combobox & 77 `<select>` pada form/filter. |
| **P2-05** | Eliminasi `'unsafe-inline'` CSP (`18` `<script>` + `86` `on*=`) | `S-04` | Nonce CSP per-request + migrasi seluruh inline script dan atribut `on*=` ke module JS terbundel Vite. |

## 4. Checklist Keamanan Ringkas (`SEC-01..SEC-10`)
- `SEC-01` (Otorisasi Server): Ya (`Access.php` + FormRequest + middleware `auth`, `active`, `must.change.password`; backdoor `/dev-login-employee` dihapus di P0).
- `SEC-02` (Query Aman): Ya (Eloquent / prepared bindings; query agregasi SQL di `DashboardController` di P1).
- `SEC-03` (XSS & CSP): Parsial — `showToast` aman (`textContent`), Markdown dokumen di-strip HTML, `'unsafe-eval'` dihapus di P1; `'unsafe-inline'` dijadwalkan dihapus di `S-04`.
- `SEC-04` (CSRF): Ya (`VerifyCsrfToken` Laravel + Sanctum Bearer untuk API mobile).
- `SEC-05` (Sesi & Rate Limit): Ya (`HttpOnly`, `SameSite=Lax`, `SESSION_SECURE_COOKIE=true` di Docker, throttle login/API/kiosk/portal).
- `SEC-06` & `SEC-07`: Ya pasca-P0 (`docker-compose.yml` hardened, file sensitif dikeluarkan dari Git).
- `SEC-08`: Ya pasca-P1 (`composer audit` = `0` advisory; `npm audit --omit=dev` = `0` prod vuln).
- `SEC-09` & `SEC-10`: Ya (`Audit::record`, SSRF guard di `time-tracking`, upload private disk dengan validasi MIME & size).
