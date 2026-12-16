# Message Catalog — HR Group Time Tracking (`docs/sdlc/MESSAGE-CATALOG.md`)

Katalog resmi seluruh pesan untuk pengguna aplikasi web Time Tracking. Seluruh pesan mengikuti **Friendly Message Standard**: bahasa Indonesia sehari-hari, aktif, tidak menyalahkan pengguna, tanpa kode status HTTP (`401`/`403`/`500`), tanpa jargon teknis (`API`, `server`, `JSON`, `SQL`, `timeout`, `null`, `undefined`, `NaN`), dan memakai rumus **apa yang terjadi + penyebab awam + langkah berikutnya**.

---

## A. Kondisi Sistem
> Kolom **Kondisi teknis** hanya untuk developer/log, tidak pernah ditampilkan ke layar pengguna.

| Kondisi teknis (tim) | Judul untuk pengguna | Penyebab (bahasa awam) | Langkah yang bisa dilakukan | Kode bantuan? |
| :--- | :--- | :--- | :--- | :---: |
| `401` sesi dashboard habis / belum login | Sesi Anda sudah berakhir | Demi keamanan, Anda perlu masuk kembali setelah beberapa waktu tidak aktif. | Silakan masuk lagi. Pilihan filter Anda tetap tersimpan. | [ ] |
| `401` token portal `/me.html` salah | Token tidak cocok atau akun nonaktif | Token yang dimasukkan keliru atau akun sedang dinonaktifkan admin. | Periksa kembali token Anda, atau minta token terbaru ke admin HR. | [ ] |
| `403` akses endpoint admin oleh manajer / role lain | Anda belum punya akses ke fitur ini | Perubahan pengaturan atau pengelolaan token hanya dibuka untuk Admin. | Hubungi admin utama bila Anda memerlukan perubahan ini. | [ ] |
| `403` CSRF mismatch / origin invalid | Permintaan keamanan tidak cocok | Halaman mungkin dibuka terlalu lama atau dari tab yang sudah kadaluarsa. | Muat ulang halaman ini, lalu ulangi langkah tadi. | [ ] |
| `404` karyawan / komputer / timesheet / rute tidak ada | Data tidak ditemukan | Data tersebut mungkin sudah dihapus atau alamatnya berubah. | Muat ulang daftar dan pilih data yang masih tersedia. | [ ] |
| `409` timesheet tumpang-tindih | Timesheet untuk tanggal ini sudah ada | Periode yang Anda pilih bertumpuk dengan timesheet yang masih menunggu atau sudah disetujui. | Pilih rentang tanggal lain yang belum pernah dikirim. | [ ] |
| `422` validasi isian form | Ada isian yang perlu diperbaiki | *(Sebutkan kolom dan aturannya secara spesifik di bagian B)* | Perbaiki isian yang ditandai, lalu simpan ulang. | [ ] |
| `429` rate limit login / agent portal | Terlalu banyak percobaan masuk | Demi keamanan, percobaan masuk dijeda sementara setelah beberapa kali gagal. | Tunggu sekitar 10 menit, lalu coba masuk kembali. | [ ] |
| `5xx` gangguan tak terduga backend | Layanan sedang bermasalah sementara | Terjadi kendala di sistem kami, bukan kesalahan pada data Anda. | Tunggu beberapa saat lalu coba lagi. Jika terus berulang, sampaikan kode bantuan ke admin. | [x] (`TT-ERR-XXXX`) |
| Jaringan putus / `fetch` gagal | Tidak bisa terhubung | Koneksi internet atau sambungan ke aplikasi sedang terputus. | Periksa koneksi jaringan Anda, lalu klik Coba lagi. | [ ] |

---

## B. Validasi Form (per Isian)

| Halaman / Form | Isian | Aturan | Pesan ramah |
| :--- | :--- | :--- | :--- |
| Login Dashboard | Password | Wajib | Masukkan kata sandi untuk melanjutkan. |
| Login Portal (`/me.html`) | Token agent | Wajib, format valid | Masukkan token dari aplikasi atau admin HR Anda. |
| Kelola Karyawan | Nama lengkap | Wajib, maks 100 | Nama lengkap karyawan wajib diisi. |
| Kelola Karyawan | Email | Format valid, unik | Alamat email belum lengkap atau sudah dipakai karyawan lain. Contoh: `budi@perusahaan.co.id`. |
| Kelola Karyawan | Target jam | Angka bulat/desimal `1..24` | Target jam kerja per hari harus di antara 1 sampai 24 jam. |
| Kelola Karyawan | Zona waktu | IANA valid | Pilih zona waktu kerja yang tersedia (`WIB`, `WITA`, `WIT`, `UTC`). |
| Komputer Bersama | Nama komputer | Wajib, maks 80 | Nama komputer bersama wajib diisi (contoh: `Kasir 1`). |
| Komputer Bersama | Alamat kiosk QR HRIS | URL `http`/`https`, maks 300 | Alamat kiosk belum valid. Awali dengan `https://` atau `http://`. |
| Pengguna Dashboard | Username | `3..32` karakter alfanumerik/`.`/`_`/`-` | Username harus 3–32 karakter (huruf, angka, titik, `_`, atau `-`) dan belum dipakai. |
| Pengguna Dashboard | Password | `8..128` karakter | Kata sandi minimal 8 karakter. |
| Pengaturan Alert | Batas offline | Angka bulat `1..1440` | Batas offline harus diisi antara 1 sampai 1.440 menit. |
| Pengaturan Alert | Webhook Slack/Teams | URL eksternal `https`/`http` aman (bukan IP lokal/internal) | Alamat webhook harus berupa tautan internet publik yang valid (`https://...`), bukan alamat jaringan lokal. |
| Portal `/me.html` Timesheet | Dari / Sampai | Tanggal valid, `Sampai >= Dari`, maks `62` hari, tidak di masa depan | Periksa kembali rentang tanggal: tanggal akhir harus sesudah tanggal mulai, maksimal 62 hari, dan bukan tanggal mendatang. |
| Portal `/me.html` Timesheet | Catatan | Maks 500 karakter | Catatan terlalu panjang, maksimal 500 karakter. |
| Approval Timesheet | Catatan reviewer | Maks 500 karakter | Catatan peninjau maksimal 500 karakter. |

---

## C. Sukses, Peringatan & Info

| Kejadian | Jenis | Pesan |
| :--- | :--- | :--- |
| Karyawan ditambahkan / token diperbarui | Sukses | **[Nama]** berhasil diperbarui. Token siap disalin. |
| Karyawan diaktifkan / dinonaktifkan | Sukses | Status pelacakan untuk **[Nama]** berhasil diperbarui. |
| Komputer bersama ditambah / diperbarui / token baru | Sukses | Komputer bersama **[Label]** berhasil disimpan. |
| Pemakaian komputer bersama diakhiri | Sukses | Sesi pemakaian **[Label]** sudah diakhiri. Komputer siap dipakai karyawan berikutnya. |
| Kategori aplikasi diubah | Sukses | Kategori aplikasi **[Nama Aplikasi]** diperbarui menjadi **[Kategori]**. |
| Pengaturan alert disimpan / dihapus | Sukses | Pengaturan notifikasi offline berhasil diperbarui. |
| Timesheet dikirim | Sukses | Timesheet terkirim dan sedang menunggu keputusan atasan. |
| Timesheet disetujui / ditolak | Sukses | Timesheet milik **[Nama]** telah **[disetujui/ditolak]**. |
| Token tersalin ke clipboard | Info | Tersalin ke clipboard. Jika perangkat Anda memblokir salin otomatis, salin langsung dari kotak token yang ditampilkan. |
| Popup PDF diblokir browser | Peringatan | Jendela cetak diblokir browser Anda. Izinkan jendela baru untuk situs ini lalu coba Cetak PDF lagi. |

---

## D. Teks Kosong & Loading

| Tempat | Kondisi | Pesan |
| :--- | :--- | :--- |
| Combobox Karyawan | Mengetik / memuat | Mencari karyawan... |
| Combobox Karyawan | Tidak ada hasil | Karyawan tidak ditemukan. Coba kata kunci lain. |
| Tabel Ringkasan / Karyawan / Approval / Kategori | Kosong setelah filter/cari | Tidak ada data yang cocok dengan filter saat ini. Coba ubah kata kunci atau bersihkan filter. |
| Daftar Karyawan | Belum ada sama sekali | Belum ada karyawan aktif. Tambahkan karyawan di Pengaturan atau sinkronkan dari HRIS. |
| Aktivitas per 10 Menit | Kosong pada tanggal dipilih | Belum ada aktivitas pada tanggal ini. Agent mengirim data tiap 10 menit selama komputer menyala dan pelacakan tidak dijeda. |
| Approval Timesheet | Kosong | Belum ada timesheet yang sesuai filter saat ini. |
| Riwayat Alert | Kosong | Belum ada perubahan status agent yang tercatat. |

---

## E. Modal Konfirmasi Standar

| Aksi | Judul Modal | Deskripsi Dampak (menyebut entitas target) | Tombol Konfirmasi | Tombol Batal | Dapat dibatalkan? |
| :--- | :--- | :--- | :--- | :--- | :---: |
| Nonaktifkan karyawan | Nonaktifkan [Nama]? | Pelacakan untuk "[Nama]" akan dihentikan dan data baru dari agent pribadinya tidak diterima lagi. Riwayat lama tetap aman. | Ya, nonaktifkan | Batal | Ya (aktifkan ulang) |
| Buat token karyawan baru | Ganti token [Nama]? | Token lama untuk "[Nama]" langsung berhenti bekerja. Aplikasi agent di komputernya perlu diisi token baru. | Ya, ganti token | Batal | Tidak (token lama hangus) |
| Akhiri pemakaian komputer bersama | Akhiri pemakaian [Label]? | Pencatatan karyawan pada komputer "[Label]" dihentikan sekarang sampai ada karyawan lain yang absen masuk di komputer ini. | Ya, akhiri sesi | Batal | Ya (check-in ulang) |
| Buat token komputer baru | Ganti token komputer [Label]? | Token lama pada "[Label]" langsung tidak berlaku. HrgTracker.exe di komputer tersebut wajib diisi token baru. | Ya, ganti token | Batal | Tidak (token lama hangus) |
| Nonaktifkan komputer bersama | Nonaktifkan [Label]? | Komputer "[Label]" tidak akan menerima laporan aktivitas baru dan sesi pemakai saat ini diakhiri. | Ya, nonaktifkan | Batal | Ya (aktifkan ulang) |
| Hapus pengguna dashboard | Hapus pengguna [Username]? | Akun dashboard "[Username]" dihapus permanen dan langsung keluar dari semua sesi aktif. | Ya, hapus | Batal | Tidak |
| Hapus webhook alert | Hapus tautan notifikasi? | Notifikasi otomatis agent offline ke Slack/Teams akan berhenti dikirim sampai tautan baru diisi kembali. | Ya, hapus | Batal | Ya (isi URL lagi) |
| Setujui timesheet | Setujui timesheet [Nama]? | Timesheet "[Nama]" untuk periode [Periode] ([Jam]) akan ditandai Disetujui. | Ya, setujui | Batal | Tidak |
| Tolak timesheet | Tolak timesheet [Nama]? | Timesheet "[Nama]" untuk periode [Periode] akan ditandai Ditolak beserta catatan Anda untuk karyawan. | Ya, tolak | Batal | Ya (kirim ulang) |

---

## F. Glosarium Istilah Konsisten

| Istilah Dipakai | Hindari |
| :--- | :--- |
| Karyawan | User lapangan, pekerja, emp |
| Komputer bersama | Device, PC shared, mesin |
| Pengguna dashboard | Admin account, operator |
| Sesi masuk / Keluar | Auth token, bearer, JWT |
| Kode bantuan (`TT-ERR-...`) | Stack trace, exception, error 500 |

---

## G. Catatan Tinjauan Non-Developer (`UAT-05`)
| Tanggal | Peninjau | Hasil | Perbaikan |
| :--- | :--- | :--- | :--- |
| `2026-12-15` | User / Product Owner & Antigravity QA | Disetujui (`UAT-05` PASS; `0` kode HTTP & `0` istilah teknis pada UI) | Penyesuaian sticky alert di `styles.css` |
