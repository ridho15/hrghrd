<?php

namespace App\Console\Commands;

use App\Models\Shift;
use App\Models\User;
use App\Services\ShiftService;
use Illuminate\Console\Command;

/**
 * Bersihkan jadwal yang terlanjur dibuat untuk karyawan yang sudah berhenti,
 * sumber Alfa palsu di kalender dan payroll.
 */
class CleanupResignedShifts extends Command
{
    protected $signature = 'hrd:bersihkan-shift-resign {--dry-run : Hanya tampilkan, tidak menghapus}';

    protected $description = 'Hapus shift setelah tanggal berhenti/resign yang belum punya presensi, dan daftar karyawan nonaktif tanpa tanggal berhenti';

    public function handle(ShiftService $shifts): int
    {
        $dry = (bool) $this->option('dry-run');

        $resigned = User::whereNotNull('ended_at')->orderBy('name')->get();
        $rows = [];
        foreach ($resigned as $user) {
            $count = Shift::where('user_id', $user->id)
                ->where('start_at', '>', $user->ended_at->copy()->endOfDay()->toDateTimeString())
                ->whereDoesntHave('attendance')
                ->count();
            if ($count === 0) {
                continue;
            }
            $removed = $dry ? $count : $shifts->removeAfterEmployment($user);
            $rows[] = [$user->name, $user->ended_at->toDateString(), $removed];
        }

        $this->info($dry ? 'Shift yang AKAN dihapus:' : 'Shift yang dihapus:');
        $this->table(['Karyawan', 'Berhenti per', 'Jumlah shift'], $rows ?: [['-', '-', 0]]);

        $orphans = User::where('active', false)->whereNull('ended_at')
            ->whereIn('role', ['employee', 'manager'])->orderBy('name')->pluck('name');
        if ($orphans->isNotEmpty()) {
            $this->warn('Karyawan nonaktif TANPA tanggal berhenti (isi tanggal berhenti di profil, lalu jalankan perintah ini lagi):');
            foreach ($orphans as $name) {
                $this->line(' - ' . $name);
            }
        }

        return self::SUCCESS;
    }
}
