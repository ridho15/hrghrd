# Message Catalog — HR Group Enterprise HRIS (`docs/sdlc/MESSAGE-CATALOG.md`)

Standar pesan antarmuka pengguna Core HRIS berdasarkan **Friendly Message Standard** (`/sdlc-promax`): Bahasa Indonesia sehari-hari, aktif, tidak menyalahkan pengguna, **tanpa** kode HTTP (`401`, `403`, `404`, `409`, `419`, `500`), **tanpa** istilah teknis (`server`, `API`, `endpoint`, `CSRF`, `SQL`, `JSON`, `null`, `undefined`, `NaN`, `stack trace`).

---

## A. Halaman Gangguan & Kondisi Sistem (`resources/views/errors/*.blade.php`)

| Kondisi (Internal Tim) | Judul Layar | Penjelasan Bahasa Awam | Langkah Lanjutan | Kode Bantuan? |
| :--- | :--- | :--- | :--- | :---: |
| `403` Akses ditolak / batas role & cabang | Halaman Ini Tidak Dapat Dibuka | Akun Anda belum memiliki izin untuk membuka halaman atau menjalankan tindakan ini. | Kembali ke Beranda atau hubungi Admin HR jika Anda memerlukan akses. | Tidak |
| `404` Halaman / data tidak ditemukan | Halaman Tidak Ditemukan | Halaman atau data yang Anda buka sudah dipindahkan, dihapus, atau alamatnya keliru. | Periksa alamat tautan atau kembali ke Beranda. | Tidak |
| `409` Konflik status data (payroll terkunci / shift disetujui) | Tindakan Belum Bisa Diproses | Data ini sudah dikunci atau sedang berada pada tahap proses lain sehingga tidak bisa diubah langsung. | Periksa status jadwal, cuti, atau periode gaji terkait sebelum mencoba lagi. | Tidak |
| `419` Token sesi formulir kedaluwarsa | Sesi Halaman Telah Berakhir | Halaman dibiarkan terbuka terlalu lama tanpa aktivitas demi menjaga keamanan akun Anda. | Muat ulang halaman ini atau masuk kembali ke akun Anda. | Tidak |
| `500` Gangguan sistem tak terduga | Layanan Sedang Mengalami Kendala | Terjadi gangguan sementara di sistem kami saat memproses permintaan Anda, bukan kesalahan data Anda. | Tunggu sebentar lalu coba lagi. Jika terus berulang, kirimkan kode bantuan ke tim IT/HR. | Ya (`HRIS-ERR-XXXX`) |

## B. Aturan Toast & Validasi JS (`resources/js/app.js`)
- Judul default error toast: `"Permintaan Tidak Dapat Diproses"` (dilarang `"Terjadi Kesalahan"`).
- Seluruh pesan dari JS dirender via `textContent` (anti-DOM XSS) dan dideduplikasi per `(type, title, message)` dengan penghitung `2×`, `3×`.
- Pesan lokasi / peta (`map-picker.blade.php`) dan bagan organisasi (`org-chart/index.blade.php`) wajib memakai `window.showToast` dan tidak boleh memanggil `alert()`.
