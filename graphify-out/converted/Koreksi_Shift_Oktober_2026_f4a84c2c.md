<!-- converted from Koreksi_Shift_Oktober_2026.xlsx -->

## Sheet: Ringkasan
| Koreksi jadwal shift hrd.playgo.id, 12–31 Oktober 2026 |  |  |  |  |  |
| --- | --- | --- | --- | --- | --- |
| Dibuat 12 Okt 2026 16:15 WIB dari data sistem saat itu. Rincian per shift ada di tab Rincian Shift. |  |  |  |  |  |
| Cabang | Sudah benar | Jam salah | Seharusnya libur | Belum ada shift | Perlu tindakan |
| Muara Karang | 15 | 42 | 3 | 0 | 45 |
| Limitless UNTAR II | 27 | 44 | 5 | 0 | 49 |
| Green Garden | 24 | 36 | 0 | 0 | 36 |
| Total | 66 | 122 | 8 | 0 | 130 |
| Jam shift yang benar |  |  |  |  |  |
| Muara Karang | Pagi 07:00–16:00, Siang 11:00–20:00 |  |  |  |  |
| Limitless UNTAR II | Pagi 06:00–15:00, Siang 13:00–22:00 |  |  |  |  |
| Green Garden | Pagi 06:30–15:30 (sebelumnya terinput 07:00–16:00), Siang 11:00–20:00 |  |  |  |  |
| Sumber jadwal benar |  |  |  |  |  |
| Muara Karang | Sheet MK "21 september s/d 20 Okt" + konfirmasi 12–18 Okt via chat; 22–31 Okt melanjutkan pola 14 hari (sama dengan 8–17 Okt) |  |  |  |  |
| Limitless UNTAR II | Daftar perubahan dari Reyner, 12 Okt 2026 (13–31 Okt). 12 Okt tidak diubah |  |  |  |  |
| Green Garden | Pola jadwal yang sudah ada; hanya jam pagi yang diubah |  |  |  |  |
| Catatan untuk developer |  |  |  |  |  |
| 1 | Shift berstatus Disetujui tidak bisa direvisi (tombol Revisi → error 409). Mohon ubah jam langsung di database atau perbaiki fitur revisi. |  |  |  |  |
| 2 | Hapus shift juga menghapus presensi yang terkait. Shift yang dihapus di sini belum punya presensi, kecuali tanggal 12 Okt. |  |  |  |  |
| 3 | Shift baru dibuat dengan status Disetujui di cabang dan karyawan yang tertulis. |  |  |  |  |
| 4 | 12 Okt: Vanessa dan Hidayat dijadwalkan siang padahal masuk pagi. Kemungkinan tercatat alpha; mohon dikoreksi di Tinjau Presensi. |  |  |  |  |
## Sheet: Rincian Shift
| Cabang | Karyawan | Tanggal | Hari | Jadwal benar | Jam benar | ID shift di sistem | Jam di sistem | Status | Tindakan developer |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Muara Karang | Fikri Apriadi | 2026-10-12 00:00:00 | Sen | Siang | 11:00–20:00 | #427 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Muara Karang | Fikri Apriadi | 2026-10-13 00:00:00 | Sel | Siang | 11:00–20:00 | #40 | 07:00–16:00 | Jam salah | Ubah jam shift #40 menjadi 11:00–20:00 |
| Muara Karang | Fikri Apriadi | 2026-10-14 00:00:00 | Rab | Siang | 11:00–20:00 | #108 | 07:00–16:00 | Jam salah | Ubah jam shift #108 menjadi 11:00–20:00 |
| Muara Karang | Fikri Apriadi | 2026-10-15 00:00:00 | Kam | Siang | 11:00–20:00 | #109 | 07:00–16:00 | Jam salah | Ubah jam shift #109 menjadi 11:00–20:00 |
| Muara Karang | Fikri Apriadi | 2026-10-16 00:00:00 | Jum | Siang | 11:00–20:00 | #110 | 07:00–16:00 | Jam salah | Ubah jam shift #110 menjadi 11:00–20:00 |
| Muara Karang | Fikri Apriadi | 2026-10-17 00:00:00 | Sab | Libur | - | - | - | Sudah benar | Tidak perlu |
| Muara Karang | Fikri Apriadi | 2026-10-18 00:00:00 | Min | Pagi | 07:00–16:00 | #111 | 11:00–20:00 | Jam salah | Ubah jam shift #111 menjadi 07:00–16:00 |
| Muara Karang | Fikri Apriadi | 2026-10-19 00:00:00 | Sen | Pagi | 07:00–16:00 | #112 | 11:00–20:00 | Jam salah | Ubah jam shift #112 menjadi 07:00–16:00 |
| Muara Karang | Fikri Apriadi | 2026-10-20 00:00:00 | Sel | Pagi | 07:00–16:00 | #113 | 11:00–20:00 | Jam salah | Ubah jam shift #113 menjadi 07:00–16:00 |
| Muara Karang | Fikri Apriadi | 2026-10-21 00:00:00 | Rab | Pagi | 07:00–16:00 | #114 | 11:00–20:00 | Jam salah | Ubah jam shift #114 menjadi 07:00–16:00 |
| Muara Karang | Fikri Apriadi | 2026-10-22 00:00:00 | Kam | Pagi | 07:00–16:00 | #115 | 11:00–20:00 | Jam salah | Ubah jam shift #115 menjadi 07:00–16:00 |
| Muara Karang | Fikri Apriadi | 2026-10-23 00:00:00 | Jum | Siang | 11:00–20:00 | #116 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Muara Karang | Fikri Apriadi | 2026-10-24 00:00:00 | Sab | Siang | 11:00–20:00 | #428 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Muara Karang | Fikri Apriadi | 2026-10-25 00:00:00 | Min | Libur | - | #117 | 07:00–16:00 | Seharusnya libur | Hapus shift #117 |
| Muara Karang | Fikri Apriadi | 2026-10-26 00:00:00 | Sen | Siang | 11:00–20:00 | #118 | 07:00–16:00 | Jam salah | Ubah jam shift #118 menjadi 11:00–20:00 |
| Muara Karang | Fikri Apriadi | 2026-10-27 00:00:00 | Sel | Siang | 11:00–20:00 | #119 | 07:00–16:00 | Jam salah | Ubah jam shift #119 menjadi 11:00–20:00 |
| Muara Karang | Fikri Apriadi | 2026-10-28 00:00:00 | Rab | Siang | 11:00–20:00 | #120 | 07:00–16:00 | Jam salah | Ubah jam shift #120 menjadi 11:00–20:00 |
| Muara Karang | Fikri Apriadi | 2026-10-29 00:00:00 | Kam | Siang | 11:00–20:00 | #121 | 07:00–16:00 | Jam salah | Ubah jam shift #121 menjadi 11:00–20:00 |
| Muara Karang | Fikri Apriadi | 2026-10-30 00:00:00 | Jum | Siang | 11:00–20:00 | #122 | 07:00–16:00 | Jam salah | Ubah jam shift #122 menjadi 11:00–20:00 |
| Muara Karang | Fikri Apriadi | 2026-10-31 00:00:00 | Sab | Libur | - | - | - | Sudah benar | Tidak perlu |
| Muara Karang | Vanessa Egga Sherina | 2026-10-12 00:00:00 | Sen | Pagi | 07:00–16:00 | #415 | 11:00–20:00 | Jam salah | Ubah jam shift #415 menjadi 07:00–16:00. Tanggal sudah lewat: koreksi juga presensi/alpha di Tinjau Presensi |
| Muara Karang | Vanessa Egga Sherina | 2026-10-13 00:00:00 | Sel | Pagi | 07:00–16:00 | #91 | 11:00–20:00 | Jam salah | Ubah jam shift #91 menjadi 07:00–16:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-14 00:00:00 | Rab | Pagi | 07:00–16:00 | #92 | 11:00–20:00 | Jam salah | Ubah jam shift #92 menjadi 07:00–16:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-15 00:00:00 | Kam | Pagi | 07:00–16:00 | #93 | 11:00–20:00 | Jam salah | Ubah jam shift #93 menjadi 07:00–16:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-16 00:00:00 | Jum | Pagi | 07:00–16:00 | #94 | 11:00–20:00 | Jam salah | Ubah jam shift #94 menjadi 07:00–16:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-17 00:00:00 | Sab | Pagi | 07:00–16:00 | #95 | 11:00–20:00 | Jam salah | Ubah jam shift #95 menjadi 07:00–16:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-18 00:00:00 | Min | Libur | - | - | - | Sudah benar | Tidak perlu |
| Muara Karang | Vanessa Egga Sherina | 2026-10-19 00:00:00 | Sen | Siang | 11:00–20:00 | #96 | 07:00–16:00 | Jam salah | Ubah jam shift #96 menjadi 11:00–20:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-20 00:00:00 | Sel | Siang | 11:00–20:00 | #97 | 07:00–16:00 | Jam salah | Ubah jam shift #97 menjadi 11:00–20:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-21 00:00:00 | Rab | Siang | 11:00–20:00 | #98 | 07:00–16:00 | Jam salah | Ubah jam shift #98 menjadi 11:00–20:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-22 00:00:00 | Kam | Siang | 11:00–20:00 | #99 | 07:00–16:00 | Jam salah | Ubah jam shift #99 menjadi 11:00–20:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-23 00:00:00 | Jum | Pagi | 07:00–16:00 | #100 | 07:00–16:00 | Sudah benar | Tidak perlu |
| Muara Karang | Vanessa Egga Sherina | 2026-10-24 00:00:00 | Sab | Libur | - | #101 | 07:00–16:00 | Seharusnya libur | Hapus shift #101 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-25 00:00:00 | Min | Pagi | 07:00–16:00 | #429 | 07:00–16:00 | Sudah benar | Tidak perlu |
| Muara Karang | Vanessa Egga Sherina | 2026-10-26 00:00:00 | Sen | Pagi | 07:00–16:00 | #102 | 11:00–20:00 | Jam salah | Ubah jam shift #102 menjadi 07:00–16:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-27 00:00:00 | Sel | Pagi | 07:00–16:00 | #103 | 11:00–20:00 | Jam salah | Ubah jam shift #103 menjadi 07:00–16:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-28 00:00:00 | Rab | Pagi | 07:00–16:00 | #104 | 11:00–20:00 | Jam salah | Ubah jam shift #104 menjadi 07:00–16:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-29 00:00:00 | Kam | Pagi | 07:00–16:00 | #105 | 11:00–20:00 | Jam salah | Ubah jam shift #105 menjadi 07:00–16:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-30 00:00:00 | Jum | Pagi | 07:00–16:00 | #106 | 11:00–20:00 | Jam salah | Ubah jam shift #106 menjadi 07:00–16:00 |
| Muara Karang | Vanessa Egga Sherina | 2026-10-31 00:00:00 | Sab | Pagi | 07:00–16:00 | #107 | 11:00–20:00 | Jam salah | Ubah jam shift #107 menjadi 07:00–16:00 |
| Muara Karang | Hidayat | 2026-10-12 00:00:00 | Sen | Pagi | 07:00–16:00 | #416 | 11:00–20:00 | Jam salah | Ubah jam shift #416 menjadi 07:00–16:00. Tanggal sudah lewat: koreksi juga presensi/alpha di Tinjau Presensi |
| Muara Karang | Hidayat | 2026-10-13 00:00:00 | Sel | Pagi | 07:00–16:00 | #123 | 11:00–20:00 | Jam salah | Ubah jam shift #123 menjadi 07:00–16:00 |
| Muara Karang | Hidayat | 2026-10-14 00:00:00 | Rab | Pagi | 07:00–16:00 | #124 | 11:00–20:00 | Jam salah | Ubah jam shift #124 menjadi 07:00–16:00 |
| Muara Karang | Hidayat | 2026-10-15 00:00:00 | Kam | Pagi | 07:00–16:00 | #125 | 11:00–20:00 | Jam salah | Ubah jam shift #125 menjadi 07:00–16:00 |
| Muara Karang | Hidayat | 2026-10-16 00:00:00 | Jum | Pagi | 07:00–16:00 | #126 | 11:00–20:00 | Jam salah | Ubah jam shift #126 menjadi 07:00–16:00 |
| Muara Karang | Hidayat | 2026-10-17 00:00:00 | Sab | Pagi | 07:00–16:00 | #127 | 11:00–20:00 | Jam salah | Ubah jam shift #127 menjadi 07:00–16:00 |
| Muara Karang | Hidayat | 2026-10-18 00:00:00 | Min | Libur | - | - | - | Sudah benar | Tidak perlu |
| Muara Karang | Hidayat | 2026-10-19 00:00:00 | Sen | Pagi | 07:00–16:00 | #128 | 07:00–16:00 | Sudah benar | Tidak perlu |
| Muara Karang | Hidayat | 2026-10-20 00:00:00 | Sel | Pagi | 07:00–16:00 | #129 | 07:00–16:00 | Sudah benar | Tidak perlu |
| Muara Karang | Hidayat | 2026-10-21 00:00:00 | Rab | Pagi | 07:00–16:00 | #130 | 07:00–16:00 | Sudah benar | Tidak perlu |
| Muara Karang | Hidayat | 2026-10-22 00:00:00 | Kam | Pagi | 07:00–16:00 | #131 | 07:00–16:00 | Sudah benar | Tidak perlu |
| Muara Karang | Hidayat | 2026-10-23 00:00:00 | Jum | Pagi | 07:00–16:00 | #132 | 07:00–16:00 | Sudah benar | Tidak perlu |
| Muara Karang | Hidayat | 2026-10-24 00:00:00 | Sab | Libur | - | #133 | 07:00–16:00 | Seharusnya libur | Hapus shift #133 |
| Muara Karang | Hidayat | 2026-10-25 00:00:00 | Min | Pagi | 07:00–16:00 | #430 | 07:00–16:00 | Sudah benar | Tidak perlu |
| Muara Karang | Hidayat | 2026-10-26 00:00:00 | Sen | Pagi | 07:00–16:00 | #134 | 11:00–20:00 | Jam salah | Ubah jam shift #134 menjadi 07:00–16:00 |
| Muara Karang | Hidayat | 2026-10-27 00:00:00 | Sel | Pagi | 07:00–16:00 | #135 | 11:00–20:00 | Jam salah | Ubah jam shift #135 menjadi 07:00–16:00 |
| Muara Karang | Hidayat | 2026-10-28 00:00:00 | Rab | Pagi | 07:00–16:00 | #136 | 11:00–20:00 | Jam salah | Ubah jam shift #136 menjadi 07:00–16:00 |
| Muara Karang | Hidayat | 2026-10-29 00:00:00 | Kam | Pagi | 07:00–16:00 | #137 | 11:00–20:00 | Jam salah | Ubah jam shift #137 menjadi 07:00–16:00 |
| Muara Karang | Hidayat | 2026-10-30 00:00:00 | Jum | Pagi | 07:00–16:00 | #138 | 11:00–20:00 | Jam salah | Ubah jam shift #138 menjadi 07:00–16:00 |
| Muara Karang | Hidayat | 2026-10-31 00:00:00 | Sab | Pagi | 07:00–16:00 | #139 | 11:00–20:00 | Jam salah | Ubah jam shift #139 menjadi 07:00–16:00 |
| Limitless UNTAR II | Taryuni | 2026-10-13 00:00:00 | Sel | Pagi | 06:00–15:00 | #200 | 06:00–15:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-14 00:00:00 | Rab | Pagi | 06:00–15:00 | #201 | 06:00–15:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-15 00:00:00 | Kam | Pagi | 06:00–15:00 | #202 | 06:00–15:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-16 00:00:00 | Jum | Pagi | 06:00–15:00 | #431 | 06:00–15:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-17 00:00:00 | Sab | Siang | 13:00–22:00 | #203 | 06:00–15:00 | Jam salah | Ubah jam shift #203 menjadi 13:00–22:00 |
| Limitless UNTAR II | Taryuni | 2026-10-18 00:00:00 | Min | Libur | - | #204 | 06:00–15:00 | Seharusnya libur | Hapus shift #204 |
| Limitless UNTAR II | Taryuni | 2026-10-19 00:00:00 | Sen | Siang | 13:00–22:00 | #205 | 13:00–22:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-20 00:00:00 | Sel | Siang | 13:00–22:00 | #206 | 13:00–22:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-21 00:00:00 | Rab | Siang | 13:00–22:00 | #207 | 13:00–22:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-22 00:00:00 | Kam | Siang | 13:00–22:00 | #208 | 13:00–22:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-23 00:00:00 | Jum | Siang | 13:00–22:00 | #432 | 13:00–22:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-24 00:00:00 | Sab | Siang | 13:00–22:00 | #209 | 06:00–15:00 | Jam salah | Ubah jam shift #209 menjadi 13:00–22:00 |
| Limitless UNTAR II | Taryuni | 2026-10-25 00:00:00 | Min | Libur | - | #210 | 13:00–22:00 | Seharusnya libur | Hapus shift #210 |
| Limitless UNTAR II | Taryuni | 2026-10-26 00:00:00 | Sen | Pagi | 06:00–15:00 | #211 | 06:00–15:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-27 00:00:00 | Sel | Pagi | 06:00–15:00 | #212 | 06:00–15:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-28 00:00:00 | Rab | Pagi | 06:00–15:00 | #213 | 06:00–15:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-29 00:00:00 | Kam | Pagi | 06:00–15:00 | #214 | 06:00–15:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-30 00:00:00 | Jum | Pagi | 06:00–15:00 | #433 | 06:00–15:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Taryuni | 2026-10-31 00:00:00 | Sab | Siang | 13:00–22:00 | #215 | 13:00–22:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Arin Sadita | 2026-10-13 00:00:00 | Sel | Siang | 13:00–22:00 | #216 | 06:00–15:00 | Jam salah | Ubah jam shift #216 menjadi 13:00–22:00 |
| Limitless UNTAR II | Arin Sadita | 2026-10-14 00:00:00 | Rab | Siang | 13:00–22:00 | #217 | 06:00–15:00 | Jam salah | Ubah jam shift #217 menjadi 13:00–22:00 |
| Limitless UNTAR II | Arin Sadita | 2026-10-15 00:00:00 | Kam | Siang | 13:00–22:00 | #218 | 06:00–15:00 | Jam salah | Ubah jam shift #218 menjadi 13:00–22:00 |
| Limitless UNTAR II | Arin Sadita | 2026-10-16 00:00:00 | Jum | Siang | 13:00–22:00 | #219 | 13:00–22:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Arin Sadita | 2026-10-17 00:00:00 | Sab | Libur | - | - | - | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Arin Sadita | 2026-10-18 00:00:00 | Min | Siang | 13:00–22:00 | #220 | 13:00–22:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Arin Sadita | 2026-10-19 00:00:00 | Sen | Pagi | 06:00–15:00 | #221 | 13:00–22:00 | Jam salah | Ubah jam shift #221 menjadi 06:00–15:00 |
| Limitless UNTAR II | Arin Sadita | 2026-10-20 00:00:00 | Sel | Pagi | 06:00–15:00 | #222 | 13:00–22:00 | Jam salah | Ubah jam shift #222 menjadi 06:00–15:00 |
| Limitless UNTAR II | Arin Sadita | 2026-10-21 00:00:00 | Rab | Pagi | 06:00–15:00 | #223 | 13:00–22:00 | Jam salah | Ubah jam shift #223 menjadi 06:00–15:00 |
| Limitless UNTAR II | Arin Sadita | 2026-10-22 00:00:00 | Kam | Pagi | 06:00–15:00 | #224 | 13:00–22:00 | Jam salah | Ubah jam shift #224 menjadi 06:00–15:00 |
| Limitless UNTAR II | Arin Sadita | 2026-10-23 00:00:00 | Jum | Pagi | 06:00–15:00 | #225 | 06:00–15:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Arin Sadita | 2026-10-24 00:00:00 | Sab | Libur | - | - | - | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Arin Sadita | 2026-10-25 00:00:00 | Min | Siang | 13:00–22:00 | #226 | 06:00–15:00 | Jam salah | Ubah jam shift #226 menjadi 13:00–22:00 |
| Limitless UNTAR II | Arin Sadita | 2026-10-26 00:00:00 | Sen | Siang | 13:00–22:00 | #227 | 06:00–15:00 | Jam salah | Ubah jam shift #227 menjadi 13:00–22:00 |
| Limitless UNTAR II | Arin Sadita | 2026-10-27 00:00:00 | Sel | Siang | 13:00–22:00 | #228 | 06:00–15:00 | Jam salah | Ubah jam shift #228 menjadi 13:00–22:00 |
| Limitless UNTAR II | Arin Sadita | 2026-10-28 00:00:00 | Rab | Siang | 13:00–22:00 | #229 | 06:00–15:00 | Jam salah | Ubah jam shift #229 menjadi 13:00–22:00 |
| Limitless UNTAR II | Arin Sadita | 2026-10-29 00:00:00 | Kam | Siang | 13:00–22:00 | #230 | 06:00–15:00 | Jam salah | Ubah jam shift #230 menjadi 13:00–22:00 |
| Limitless UNTAR II | Arin Sadita | 2026-10-30 00:00:00 | Jum | Siang | 13:00–22:00 | #231 | 06:00–15:00 | Jam salah | Ubah jam shift #231 menjadi 13:00–22:00 |
| Limitless UNTAR II | Arin Sadita | 2026-10-31 00:00:00 | Sab | Libur | - | - | - | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-13 00:00:00 | Sel | Pagi | 06:00–15:00 | #232 | 13:00–22:00 | Jam salah | Ubah jam shift #232 menjadi 06:00–15:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-14 00:00:00 | Rab | Pagi | 06:00–15:00 | #233 | 13:00–22:00 | Jam salah | Ubah jam shift #233 menjadi 06:00–15:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-15 00:00:00 | Kam | Pagi | 06:00–15:00 | #234 | 13:00–22:00 | Jam salah | Ubah jam shift #234 menjadi 06:00–15:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-16 00:00:00 | Jum | Pagi | 06:00–15:00 | #235 | 13:00–22:00 | Jam salah | Ubah jam shift #235 menjadi 06:00–15:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-17 00:00:00 | Sab | Libur | - | #236 | 13:00–22:00 | Seharusnya libur | Hapus shift #236 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-18 00:00:00 | Min | Siang | 13:00–22:00 | #434 | 13:00–22:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-19 00:00:00 | Sen | Siang | 13:00–22:00 | #237 | 06:00–15:00 | Jam salah | Ubah jam shift #237 menjadi 13:00–22:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-20 00:00:00 | Sel | Siang | 13:00–22:00 | #238 | 06:00–15:00 | Jam salah | Ubah jam shift #238 menjadi 13:00–22:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-21 00:00:00 | Rab | Siang | 13:00–22:00 | #239 | 06:00–15:00 | Jam salah | Ubah jam shift #239 menjadi 13:00–22:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-22 00:00:00 | Kam | Siang | 13:00–22:00 | #240 | 06:00–15:00 | Jam salah | Ubah jam shift #240 menjadi 13:00–22:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-23 00:00:00 | Jum | Siang | 13:00–22:00 | #241 | 06:00–15:00 | Jam salah | Ubah jam shift #241 menjadi 13:00–22:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-24 00:00:00 | Sab | Siang | 13:00–22:00 | #242 | 06:00–15:00 | Jam salah | Ubah jam shift #242 menjadi 13:00–22:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-25 00:00:00 | Min | Libur | - | - | - | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-26 00:00:00 | Sen | Pagi | 06:00–15:00 | #243 | 13:00–22:00 | Jam salah | Ubah jam shift #243 menjadi 06:00–15:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-27 00:00:00 | Sel | Pagi | 06:00–15:00 | #244 | 13:00–22:00 | Jam salah | Ubah jam shift #244 menjadi 06:00–15:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-28 00:00:00 | Rab | Pagi | 06:00–15:00 | #245 | 13:00–22:00 | Jam salah | Ubah jam shift #245 menjadi 06:00–15:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-29 00:00:00 | Kam | Pagi | 06:00–15:00 | #246 | 13:00–22:00 | Jam salah | Ubah jam shift #246 menjadi 06:00–15:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-30 00:00:00 | Jum | Pagi | 06:00–15:00 | #247 | 13:00–22:00 | Jam salah | Ubah jam shift #247 menjadi 06:00–15:00 |
| Limitless UNTAR II | Muhamad Ramdhan | 2026-10-31 00:00:00 | Sab | Libur | - | #248 | 13:00–22:00 | Seharusnya libur | Hapus shift #248 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-13 00:00:00 | Sel | Siang | 13:00–22:00 | #249 | 06:00–15:00 | Jam salah | Ubah jam shift #249 menjadi 13:00–22:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-14 00:00:00 | Rab | Siang | 13:00–22:00 | #250 | 06:00–15:00 | Jam salah | Ubah jam shift #250 menjadi 13:00–22:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-15 00:00:00 | Kam | Siang | 13:00–22:00 | #251 | 06:00–15:00 | Jam salah | Ubah jam shift #251 menjadi 13:00–22:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-16 00:00:00 | Jum | Siang | 13:00–22:00 | #252 | 06:00–15:00 | Jam salah | Ubah jam shift #252 menjadi 13:00–22:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-17 00:00:00 | Sab | Siang | 13:00–22:00 | #435 | 13:00–22:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-18 00:00:00 | Min | Libur | - | #253 | 13:00–22:00 | Seharusnya libur | Hapus shift #253 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-19 00:00:00 | Sen | Pagi | 06:00–15:00 | #254 | 13:00–22:00 | Jam salah | Ubah jam shift #254 menjadi 06:00–15:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-20 00:00:00 | Sel | Pagi | 06:00–15:00 | #255 | 13:00–22:00 | Jam salah | Ubah jam shift #255 menjadi 06:00–15:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-21 00:00:00 | Rab | Pagi | 06:00–15:00 | #256 | 13:00–22:00 | Jam salah | Ubah jam shift #256 menjadi 06:00–15:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-22 00:00:00 | Kam | Pagi | 06:00–15:00 | #257 | 13:00–22:00 | Jam salah | Ubah jam shift #257 menjadi 06:00–15:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-23 00:00:00 | Jum | Pagi | 06:00–15:00 | #258 | 13:00–22:00 | Jam salah | Ubah jam shift #258 menjadi 06:00–15:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-24 00:00:00 | Sab | Libur | - | - | - | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-25 00:00:00 | Min | Siang | 13:00–22:00 | #259 | 13:00–22:00 | Sudah benar | Tidak perlu |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-26 00:00:00 | Sen | Siang | 13:00–22:00 | #260 | 06:00–15:00 | Jam salah | Ubah jam shift #260 menjadi 13:00–22:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-27 00:00:00 | Sel | Siang | 13:00–22:00 | #261 | 06:00–15:00 | Jam salah | Ubah jam shift #261 menjadi 13:00–22:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-28 00:00:00 | Rab | Siang | 13:00–22:00 | #262 | 06:00–15:00 | Jam salah | Ubah jam shift #262 menjadi 13:00–22:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-29 00:00:00 | Kam | Siang | 13:00–22:00 | #263 | 06:00–15:00 | Jam salah | Ubah jam shift #263 menjadi 13:00–22:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-30 00:00:00 | Jum | Siang | 13:00–22:00 | #264 | 06:00–15:00 | Jam salah | Ubah jam shift #264 menjadi 13:00–22:00 |
| Limitless UNTAR II | Ronny Juliansyah | 2026-10-31 00:00:00 | Sab | Siang | 13:00–22:00 | #436 | 13:00–22:00 | Sudah benar | Tidak perlu |
| Green Garden | Sri Wahyuni Lestari | 2026-10-12 00:00:00 | Sen | Siang | 11:00–20:00 | #419 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Sri Wahyuni Lestari | 2026-10-13 00:00:00 | Sel | Siang | 11:00–20:00 | #41 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Sri Wahyuni Lestari | 2026-10-14 00:00:00 | Rab | Siang | 11:00–20:00 | #42 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Sri Wahyuni Lestari | 2026-10-15 00:00:00 | Kam | Siang | 11:00–20:00 | #43 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Sri Wahyuni Lestari | 2026-10-16 00:00:00 | Jum | Siang | 11:00–20:00 | #44 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Sri Wahyuni Lestari | 2026-10-17 00:00:00 | Sab | Libur | - | - | - | Sudah benar | Tidak perlu |
| Green Garden | Sri Wahyuni Lestari | 2026-10-18 00:00:00 | Min | Pagi | 06:30–15:30 | #45 | 07:00–16:00 | Jam salah | Ubah jam shift #45 menjadi 06:30–15:30 |
| Green Garden | Sri Wahyuni Lestari | 2026-10-19 00:00:00 | Sen | Pagi | 06:30–15:30 | #46 | 07:00–16:00 | Jam salah | Ubah jam shift #46 menjadi 06:30–15:30 |
| Green Garden | Sri Wahyuni Lestari | 2026-10-20 00:00:00 | Sel | Pagi | 06:30–15:30 | #47 | 07:00–16:00 | Jam salah | Ubah jam shift #47 menjadi 06:30–15:30 |
| Green Garden | Sri Wahyuni Lestari | 2026-10-21 00:00:00 | Rab | Pagi | 06:30–15:30 | #48 | 07:00–16:00 | Jam salah | Ubah jam shift #48 menjadi 06:30–15:30 |
| Green Garden | Sri Wahyuni Lestari | 2026-10-22 00:00:00 | Kam | Pagi | 06:30–15:30 | #49 | 07:00–16:00 | Jam salah | Ubah jam shift #49 menjadi 06:30–15:30 |
| Green Garden | Sri Wahyuni Lestari | 2026-10-23 00:00:00 | Jum | Pagi | 06:30–15:30 | #50 | 07:00–16:00 | Jam salah | Ubah jam shift #50 menjadi 06:30–15:30 |
| Green Garden | Sri Wahyuni Lestari | 2026-10-24 00:00:00 | Sab | Pagi | 06:30–15:30 | #51 | 07:00–16:00 | Jam salah | Ubah jam shift #51 menjadi 06:30–15:30 |
| Green Garden | Sri Wahyuni Lestari | 2026-10-25 00:00:00 | Min | Libur | - | - | - | Sudah benar | Tidak perlu |
| Green Garden | Sri Wahyuni Lestari | 2026-10-26 00:00:00 | Sen | Siang | 11:00–20:00 | #52 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Sri Wahyuni Lestari | 2026-10-27 00:00:00 | Sel | Siang | 11:00–20:00 | #53 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Sri Wahyuni Lestari | 2026-10-28 00:00:00 | Rab | Siang | 11:00–20:00 | #54 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Sri Wahyuni Lestari | 2026-10-29 00:00:00 | Kam | Siang | 11:00–20:00 | #55 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Sri Wahyuni Lestari | 2026-10-30 00:00:00 | Jum | Siang | 11:00–20:00 | #56 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Sri Wahyuni Lestari | 2026-10-31 00:00:00 | Sab | Libur | - | - | - | Sudah benar | Tidak perlu |
| Green Garden | Maria Eva Reo Welan | 2026-10-12 00:00:00 | Sen | Libur | - | - | - | Sudah benar | Tidak perlu |
| Green Garden | Maria Eva Reo Welan | 2026-10-13 00:00:00 | Sel | Pagi | 06:30–15:30 | #57 | 07:00–16:00 | Jam salah | Ubah jam shift #57 menjadi 06:30–15:30 |
| Green Garden | Maria Eva Reo Welan | 2026-10-14 00:00:00 | Rab | Pagi | 06:30–15:30 | #58 | 07:00–16:00 | Jam salah | Ubah jam shift #58 menjadi 06:30–15:30 |
| Green Garden | Maria Eva Reo Welan | 2026-10-15 00:00:00 | Kam | Pagi | 06:30–15:30 | #59 | 07:00–16:00 | Jam salah | Ubah jam shift #59 menjadi 06:30–15:30 |
| Green Garden | Maria Eva Reo Welan | 2026-10-16 00:00:00 | Jum | Pagi | 06:30–15:30 | #60 | 07:00–16:00 | Jam salah | Ubah jam shift #60 menjadi 06:30–15:30 |
| Green Garden | Maria Eva Reo Welan | 2026-10-17 00:00:00 | Sab | Pagi | 06:30–15:30 | #61 | 07:00–16:00 | Jam salah | Ubah jam shift #61 menjadi 06:30–15:30 |
| Green Garden | Maria Eva Reo Welan | 2026-10-18 00:00:00 | Min | Libur | - | - | - | Sudah benar | Tidak perlu |
| Green Garden | Maria Eva Reo Welan | 2026-10-19 00:00:00 | Sen | Siang | 11:00–20:00 | #62 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Maria Eva Reo Welan | 2026-10-20 00:00:00 | Sel | Siang | 11:00–20:00 | #63 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Maria Eva Reo Welan | 2026-10-21 00:00:00 | Rab | Siang | 11:00–20:00 | #64 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Maria Eva Reo Welan | 2026-10-22 00:00:00 | Kam | Siang | 11:00–20:00 | #65 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Maria Eva Reo Welan | 2026-10-23 00:00:00 | Jum | Siang | 11:00–20:00 | #66 | 11:00–20:00 | Sudah benar | Tidak perlu |
| Green Garden | Maria Eva Reo Welan | 2026-10-24 00:00:00 | Sab | Libur | - | - | - | Sudah benar | Tidak perlu |
| Green Garden | Maria Eva Reo Welan | 2026-10-25 00:00:00 | Min | Pagi | 06:30–15:30 | #67 | 07:00–16:00 | Jam salah | Ubah jam shift #67 menjadi 06:30–15:30 |
| Green Garden | Maria Eva Reo Welan | 2026-10-26 00:00:00 | Sen | Pagi | 06:30–15:30 | #68 | 07:00–16:00 | Jam salah | Ubah jam shift #68 menjadi 06:30–15:30 |
| Green Garden | Maria Eva Reo Welan | 2026-10-27 00:00:00 | Sel | Pagi | 06:30–15:30 | #69 | 07:00–16:00 | Jam salah | Ubah jam shift #69 menjadi 06:30–15:30 |
| Green Garden | Maria Eva Reo Welan | 2026-10-28 00:00:00 | Rab | Pagi | 06:30–15:30 | #70 | 07:00–16:00 | Jam salah | Ubah jam shift #70 menjadi 06:30–15:30 |
| Green Garden | Maria Eva Reo Welan | 2026-10-29 00:00:00 | Kam | Pagi | 06:30–15:30 | #71 | 07:00–16:00 | Jam salah | Ubah jam shift #71 menjadi 06:30–15:30 |
| Green Garden | Maria Eva Reo Welan | 2026-10-30 00:00:00 | Jum | Pagi | 06:30–15:30 | #72 | 07:00–16:00 | Jam salah | Ubah jam shift #72 menjadi 06:30–15:30 |
| Green Garden | Maria Eva Reo Welan | 2026-10-31 00:00:00 | Sab | Pagi | 06:30–15:30 | #73 | 07:00–16:00 | Jam salah | Ubah jam shift #73 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-12 00:00:00 | Sen | Libur | - | - | - | Sudah benar | Tidak perlu |
| Green Garden | Tian Anrikana | 2026-10-13 00:00:00 | Sel | Pagi | 06:30–15:30 | #74 | 07:00–16:00 | Jam salah | Ubah jam shift #74 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-14 00:00:00 | Rab | Pagi | 06:30–15:30 | #75 | 07:00–16:00 | Jam salah | Ubah jam shift #75 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-15 00:00:00 | Kam | Pagi | 06:30–15:30 | #76 | 07:00–16:00 | Jam salah | Ubah jam shift #76 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-16 00:00:00 | Jum | Pagi | 06:30–15:30 | #77 | 07:00–16:00 | Jam salah | Ubah jam shift #77 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-17 00:00:00 | Sab | Pagi | 06:30–15:30 | #78 | 07:00–16:00 | Jam salah | Ubah jam shift #78 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-18 00:00:00 | Min | Libur | - | - | - | Sudah benar | Tidak perlu |
| Green Garden | Tian Anrikana | 2026-10-19 00:00:00 | Sen | Pagi | 06:30–15:30 | #79 | 07:00–16:00 | Jam salah | Ubah jam shift #79 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-20 00:00:00 | Sel | Pagi | 06:30–15:30 | #80 | 07:00–16:00 | Jam salah | Ubah jam shift #80 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-21 00:00:00 | Rab | Pagi | 06:30–15:30 | #81 | 07:00–16:00 | Jam salah | Ubah jam shift #81 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-22 00:00:00 | Kam | Pagi | 06:30–15:30 | #82 | 07:00–16:00 | Jam salah | Ubah jam shift #82 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-23 00:00:00 | Jum | Pagi | 06:30–15:30 | #83 | 07:00–16:00 | Jam salah | Ubah jam shift #83 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-24 00:00:00 | Sab | Pagi | 06:30–15:30 | #84 | 07:00–16:00 | Jam salah | Ubah jam shift #84 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-25 00:00:00 | Min | Libur | - | - | - | Sudah benar | Tidak perlu |
| Green Garden | Tian Anrikana | 2026-10-26 00:00:00 | Sen | Pagi | 06:30–15:30 | #85 | 07:00–16:00 | Jam salah | Ubah jam shift #85 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-27 00:00:00 | Sel | Pagi | 06:30–15:30 | #86 | 07:00–16:00 | Jam salah | Ubah jam shift #86 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-28 00:00:00 | Rab | Pagi | 06:30–15:30 | #87 | 07:00–16:00 | Jam salah | Ubah jam shift #87 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-29 00:00:00 | Kam | Pagi | 06:30–15:30 | #88 | 07:00–16:00 | Jam salah | Ubah jam shift #88 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-30 00:00:00 | Jum | Pagi | 06:30–15:30 | #89 | 07:00–16:00 | Jam salah | Ubah jam shift #89 menjadi 06:30–15:30 |
| Green Garden | Tian Anrikana | 2026-10-31 00:00:00 | Sab | Pagi | 06:30–15:30 | #90 | 07:00–16:00 | Jam salah | Ubah jam shift #90 menjadi 06:30–15:30 |