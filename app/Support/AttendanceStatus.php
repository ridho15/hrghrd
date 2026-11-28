<?php

namespace App\Support;

/**
 * Label status presensi untuk tampilan. Sebelumnya semua status selain
 * present/late tampil sebagai "Alfa", termasuk presensi yang dikoreksi.
 */
final class AttendanceStatus
{
    public const LABELS = [
        'present' => 'Hadir Tepat Waktu',
        'late' => 'Terlambat',
        'corrected' => 'Hadir (Dikoreksi)',
        'early_checkout' => 'Pulang Lebih Awal',
        'rejected' => 'Presensi Ditolak',
        'absent' => 'Alfa',
    ];

    public static function label(?string $status, int $lateUnits = 0): string
    {
        if ($status === 'late' && $lateUnits > 0) {
            return 'Terlambat (' . ($lateUnits * Rules::int('late_unit_minutes')) . 'm)';
        }

        return self::LABELS[$status] ?? 'Tidak Diketahui';
    }

    /**
     * Kelas warna badge: hijau hadir, kuning perlu perhatian, merah alfa/ditolak.
     */
    public static function tone(?string $status): string
    {
        return match ($status) {
            'present', 'corrected' => 'bg-emerald-100 text-emerald-800',
            'late', 'early_checkout' => 'bg-amber-100 text-amber-800',
            default => 'bg-rose-100 text-rose-800',
        };
    }
}
