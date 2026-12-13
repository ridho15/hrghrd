<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Notifikasi di dashboard admin/HR/manajer cabang. Setiap kejadian punya kunci
 * unik sehingga kejadian yang sama (misal percobaan absen berulang) hanya
 * memunculkan satu notifikasi.
 */
final class AdminNotifier
{
    public static function push(string $type, string $dedupeKey, ?int $branchId, ?int $subjectUserId, string $title, string $body, ?string $url = null): void
    {
        DB::table('admin_notifications')->insertOrIgnore([
            'type' => $type,
            'dedupe_key' => mb_substr($dedupeKey, 0, 120),
            'branch_id' => $branchId,
            'subject_user_id' => $subjectUserId,
            'title' => mb_substr($title, 0, 200),
            'body' => mb_substr($body, 0, 1000),
            'url' => $url,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function deviceLocked(User $user, string $context): void
    {
        self::push(
            'device_locked',
            'device_locked:' . $user->id . ':' . now('Asia/Jakarta')->toDateString(),
            $user->branch_id,
            $user->id,
            "Perangkat terkunci: {$user->name}",
            "{$user->name} mencoba {$context} dari perangkat berbeda dan ditolak. Bila karyawan memang ganti HP, reset perangkat di profilnya.",
            route('people.show', $user->id),
        );
    }

    /**
     * Notifikasi belum dibaca yang boleh dilihat pengguna saat ini.
     */
    public static function unreadCount(): int
    {
        return self::visibleQuery()->whereNull('read_at')->count();
    }

    public static function visibleQuery(): \Illuminate\Database\Query\Builder
    {
        $user = auth()->user();
        $query = DB::table('admin_notifications');
        if (! (Access::admin() || Access::hr())) {
            $query->whereIn('branch_id', Access::listBranchIds() ?: [-1]);
        }

        return $query;
    }
}
