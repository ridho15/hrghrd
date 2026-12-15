# Intentional Complexity Register — Time Tracking (`docs/sdlc/COMPLEXITY-DECISIONS.md`)

Daftar kompleksitas atau pengecualian arsitektur yang **sengaja dipertahankan atas persetujuan developer / pemilik produk** (*Complexity & Scope Drift Protocol*).

> **Aturan Keras:** Agen dilarang mengisi atau menyetujui baris di Bagian 2 secara sepihak. Baris di Bagian 2 hanya dicatat setelah mendapat konfirmasi developer/pemilik produk.

## 1. Profil Proyek
- **Profil:** [ ] Prototipe  [x] Internal  [x] Produksi  [ ] Terregulasi / keuangan
- **Alasan profil dan tanggal ditetapkan:** Aplikasi pelacakan aktivitas & KPI internal karyawan terintegrasi dengan HRIS perusahaan dalam lingkungan Docker produksi (`2026-12-15`). Membutuhkan keamanan penuh OWASP (`SEC-01..SEC-10`), konsistensi angka KPI lintas portal dan HRIS, serta 4 kontrak antarmuka tanpa kompleksitas multi-tenant atau bundler berlebihan.
- **Versi tujuan/PRD saat dicatat:** Delta-PRD v1.0 (`commit 6c5c5e2`)

## 2. Daftar Keputusan (Diisi/Disetujui oleh Pemilik Produk / Developer)
| ID | Kompleksitas yang disengaja (modul, lapisan, fitur, dependensi) | Lokasi | Alasan konkret | Penyetuju | Tanggal | Versi tujuan/PRD | Tinjau ulang pada |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **CX-01** | Stack zero-dependency Vanilla ES Modules + CSS Custom Variables & `node:sqlite` (tanpa React/Tailwind bundler) | `time-tracking/public/*`, `time-tracking/src/*` | Menjaga ukuran container `node:22-alpine` sangat ringkas (`0` npm runtime deps), build cepat tanpa Vite/node_modules, serta tetap memenuhi 4 kontrak UI & token desain HRIS | User / Product Owner (`"2. ya saya setuju"`) | `2026-12-15` | `Delta-PRD v1.0` (`6c5c5e2`) | `2027-06-15` |

## 3. Riwayat Perubahan Keputusan
| Tanggal | ID | Perubahan (dicabut / diperbarui) | Alasan | Oleh |
| :--- | :--- | :--- | :--- | :--- |
| | | | | |
