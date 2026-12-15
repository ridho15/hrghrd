// Centralized Indonesian Friendly Message catalog + reference code helper.
// Rules: plain Indonesian, no HTTP codes (401/403/500), no technical jargon
// (API/server/JSON/SQL/null/timeout). Reference codes are logged for 5xx errors.
import { randomBytes } from 'node:crypto';

export function makeReferenceCode() {
  return `TT-ERR-${randomBytes(2).toString('hex').toUpperCase()}`;
}

export const FRIENDLY = {
  UNAUTHORIZED_DASHBOARD: 'Sesi Anda sudah berakhir. Demi keamanan, silakan masuk kembali — pilihan filter Anda tetap tersimpan.',
  UNAUTHORIZED_PORTAL: 'Token tidak cocok atau akun sedang dinonaktifkan. Periksa kembali token Anda atau hubungi admin HR.',
  BAD_LOGIN: 'Username atau kata sandi belum cocok. Periksa kembali lalu coba masuk lagi.',
  RATE_LIMITED: 'Terlalu banyak percobaan masuk. Tunggu sekitar 10 menit, lalu coba kembali.',
  FORBIDDEN_ADMIN: 'Anda belum punya akses ke fitur ini. Perubahan pengaturan atau token hanya dibuka untuk Admin.',
  FORBIDDEN_CSRF: 'Permintaan keamanan tidak cocok karena halaman terlalu lama terbuka. Muat ulang halaman ini, lalu ulangi.',
  NOT_FOUND: 'Data yang dicari tidak ditemukan atau sudah dihapus. Muat ulang daftar lalu pilih data yang tersedia.',
  METHOD_NOT_ALLOWED: 'Permintaan ini tidak dikenali oleh halaman. Muat ulang halaman lalu coba kembali.',
  PAYLOAD_TOO_LARGE: 'Ukuran data yang dikirim terlalu besar. Ringkas isian Anda lalu coba simpan lagi.',
  INVALID_BODY: 'Format data yang dikirim belum lengkap atau rusak. Muat ulang halaman lalu ulangi.',
  OVERLAP_TIMESHEET: 'Timesheet untuk periode ini bertumpuk dengan pengajuan yang masih menunggu atau sudah disetujui. Pilih rentang tanggal lain.',
  SERVER_ERROR: 'Layanan sedang bermasalah sementara dan tim teknis sedang menanganinya. Tunggu beberapa saat lalu coba lagi.',
  NETWORK_ERROR: 'Tidak bisa terhubung saat ini. Periksa koneksi jaringan Anda, lalu klik Coba lagi.',
  BAD_DATE_RANGE: 'Rentang tanggal belum sesuai. Pastikan tanggal akhir tidak lebih awal dari tanggal mulai (maksimal 400 hari).',
};

/**
 * Maps any low-level error text into a plain Indonesian user message.
 */
export function toFriendlyError(rawMessage) {
  const msg = String(rawMessage || '').trim();
  if (!msg) return FRIENDLY.SERVER_ERROR;
  const low = msg.toLowerCase();
  if (low.includes('invalid category')) return 'Kategori aplikasi tidak dikenal. Pilih Produktif, Netral, atau Non-produktif.';
  if (low.includes('app_name required')) return 'Nama aplikasi wajib diisi (maksimal 128 karakter).';
  if (low.includes('invalid decision')) return 'Keputusan persetujuan belum valid. Pilih Setujui atau Tolak.';
  if (low.includes('already reviewed') || low.includes('timesheet not found')) {
    return 'Timesheet ini sudah diputuskan sebelumnya atau tidak lagi tersedia. Muat ulang daftar Approval.';
  }
  if (low.includes('employee not found')) return 'Karyawan tersebut tidak ditemukan atau sudah dihapus.';
  if (low.includes('device not found')) return 'Komputer bersama tersebut tidak ditemukan atau sudah dihapus.';
  if (low.includes('invalid status')) return 'Filter status timesheet yang dipilih tidak tersedia.';
  return msg;
}
