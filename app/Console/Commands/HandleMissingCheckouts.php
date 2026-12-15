<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Services\TimeTrackingNotifier;
use App\Support\AdminNotifier;
use App\Support\Audit;
use App\Support\Period;
use App\Support\Rules;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Absen masuk tanpa absen pulang: setelah batas waktu (akhir shift +
 * checkout_late_hours) admin cabang diberi tahu. Bila aturan
 * `missing_checkout_action` = close_at_shift_end, jam pulang otomatis diisi
 * jam akhir shift dan ditandai untuk ditinjau.
 */
class HandleMissingCheckouts extends Command
{
    protected $signature = 'hrd:lupa-absen-pulang';

    protected $description = 'Tandai dan beri tahu admin tentang absen masuk tanpa absen pulang';

    public function handle(): int
    {
        $now = now('Asia/Jakarta');
        $lateHours = max(1, Rules::int('checkout_late_hours'));
        $autoClose = Rules::get('missing_checkout_action') === 'close_at_shift_end';
        $handled = 0;

        Attendance::with(['shift', 'user'])
            ->whereNotNull('checkin_at')->whereNull('checkout_at')
            // Hanya 7 hari terakhir: data lama tidak dibanjiri notifikasi atau diubah diam-diam.
            ->whereHas('shift', fn ($q) => $q->where('end_at', '<', $now->copy()->subHours($lateHours)->toDateTimeString())
                ->where('end_at', '>=', $now->copy()->subDays(7)->toDateTimeString()))
            ->chunkById(200, function ($rows) use ($autoClose, &$handled) {
                foreach ($rows as $attendance) {
                    $flags = $attendance->flags ?? [];
                    if (collect($flags)->contains(fn ($f) => is_array($f) && ($f['missing_checkout'] ?? false))) {
                        continue;
                    }
                    $shift = $attendance->shift;
                    try {
                        Period::writable($shift->branch_id, $shift->start_at->toDateString());
                    } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
                        continue; // periode payroll sudah disetujui/dikunci
                    }
                    $end = Carbon::parse($shift->end_at, 'Asia/Jakarta');
                    $flags[] = [
                        'missing_checkout' => true,
                        'action' => $autoClose ? 'closed_at_shift_end' : 'flagged',
                        'recorded_at' => now('Asia/Jakarta')->toDateTimeString(),
                    ];
                    $values = ['flags' => $flags];
                    if ($autoClose) {
                        $values['checkout_at'] = $end->toDateTimeString();
                    }
                    $attendance->update($values);
                    Audit::record('attendance', $attendance->id, $autoClose ? 'auto_checkout' : 'missing_checkout_flag', 'Lupa absen pulang');
                    if ($attendance->user) {
                        app(TimeTrackingNotifier::class)->attendance($attendance->user, 'out', null, $autoClose ? $end : null);
                    }

                    $name = $attendance->user?->name ?? 'Karyawan';
                    AdminNotifier::push(
                        'missing_checkout',
                        'missing_checkout:' . $attendance->id,
                        $shift->branch_id,
                        $attendance->user_id,
                        "Lupa absen pulang: {$name}",
                        "{$name} absen masuk {$attendance->checkin_at->format('d M H.i')} tanpa absen pulang (shift selesai {$end->format('d M H.i')}). "
                            . ($autoClose ? 'Jam pulang otomatis diisi jam akhir shift; koreksi bila perlu.' : 'Koreksi jam pulangnya di halaman review presensi.'),
                        route('attendance.review'),
                    );
                    $handled++;
                }
            });

        $this->info("{$handled} presensi tanpa absen pulang ditangani.");

        return self::SUCCESS;
    }
}
