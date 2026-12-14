<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Izin/cuti/sakit yang disetujui per karyawan per tanggal, dimuat sekali per
 * karyawan per request. Dipakai kalender supaya hari cuti/sakit tidak tampil "Alfa".
 */
final class LeaveLookup
{
    /**
     * Cache hidup selama satu request (disimpan di atribut request, bukan static).
     *
     * @return array<int, array<string, array{type: string, certificate: bool, paid: bool}>>
     */
    private static function cache(): array
    {
        return request()->attributes->get('leave_lookup', []);
    }

    private static function store(array $cache): void
    {
        request()->attributes->set('leave_lookup', $cache);
    }

    public const LABELS = ['sick' => 'Sakit', 'izin' => 'Izin', 'leave' => 'Cuti', 'leave_exchange' => 'Cuti', 'unpaid_leave' => 'Cuti (tidak dibayar)', 'day_off' => 'Libur'];

    /**
     * @return array{type: string, certificate: bool, paid: bool}|null
     */
    public static function on(int $userId, string $date): ?array
    {
        if (! array_key_exists($userId, self::cache())) {
            self::preload([$userId]);
        }

        return self::cache()[$userId][substr($date, 0, 10)] ?? null;
    }

    /**
     * Muat izin/cuti beberapa karyawan sekaligus (satu query, mencegah N+1 di kalender).
     *
     * @param  array<int, int>  $userIds
     */
    public static function preload(array $userIds): void
    {
        $cache = self::cache();
        $missing = array_values(array_diff(array_map('intval', $userIds), array_keys($cache)));
        if ($missing === []) {
            return;
        }
        foreach ($missing as $id) {
            $cache[$id] = [];
        }
        $rows = DB::table('leave_days as d')->join('leave_requests as r', 'r.id', '=', 'd.leave_request_id')
            ->whereIn('r.user_id', $missing)->where('d.status', 'approved')
            ->get(['r.user_id', 'd.date', 'd.paid', 'r.type', 'r.certificate_path']);
        foreach ($rows as $row) {
            $cache[(int) $row->user_id][substr((string) $row->date, 0, 10)] = [
                'type' => $row->type,
                'certificate' => ! empty($row->certificate_path),
                'paid' => (bool) $row->paid,
            ];
        }
        self::store($cache);
    }

    public static function label(?array $leave): ?string
    {
        if (! $leave) {
            return null;
        }
        if ($leave['type'] === 'sick') {
            return $leave['certificate'] ? 'Sakit (surat)' : 'Sakit (tanpa surat)';
        }

        return self::LABELS[$leave['type']] ?? 'Izin';
    }

    public static function flush(): void
    {
        self::store([]);
    }
}
