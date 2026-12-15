<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Satu-satunya tempat yang mengubah tanggal + jam mulai/selesai menjadi rentang shift.
 *
 * Jam selesai yang lebih awal dari jam mulai berarti shift lintas hari (selesai
 * besok). Durasi dibatasi `shift_max_hours` (default 12 jam) supaya salah ketik
 * seperti 18.00-15.00 (21 jam) atau shift 16 jam ditolak, bukan diam-diam disimpan.
 */
final class ShiftWindow
{
    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function resolve(string $date, string $startTime, string $endTime): array
    {
        $start = Carbon::parse($date . ' ' . $startTime, 'Asia/Jakarta');
        $end = Carbon::parse($date . ' ' . $endTime, 'Asia/Jakarta');
        if ($end->lte($start)) {
            $end->addDay();
        }

        $message = self::invalidReason($start, $end);
        abort_if($message !== null, 422, $message ?? '');

        return [$start, $end];
    }

    /**
     * Pesan kesalahan bila durasi shift tidak wajar, atau null bila valid.
     */
    public static function invalidReason(Carbon $start, Carbon $end): ?string
    {
        $minutes = (int) abs($start->diffInMinutes($end));
        $maxHours = max(1, self::maxHours());

        if ($minutes < 30) {
            return 'Durasi shift minimal 30 menit.';
        }

        if ($minutes > $maxHours * 60) {
            $hours = round($minutes / 60, 1);
            $overnight = $end->toDateString() !== $start->toDateString() ? ' (jam selesai lebih awal dari jam mulai dianggap selesai besok)' : '';

            return "Durasi shift {$hours} jam melebihi batas {$maxHours} jam{$overnight}. Periksa kembali jam mulai dan jam selesai.";
        }

        return null;
    }

    public static function maxHours(): int
    {
        return Rules::int('shift_max_hours');
    }
}
