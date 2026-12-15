<?php

namespace App\Console\Commands;

use App\Services\TimeTrackingSyncService;
use Illuminate\Console\Command;

/**
 * Menyinkronkan seluruh cabang aktif serta karyawan & manajer HRIS ke Time Tracking.
 */
class SyncTimeTrackingCommand extends Command
{
    protected $signature = 'time-tracking:sync {--if-configured : Keluar sukses tanpa error jika integrasi belum dikonfigurasi}';

    protected $description = 'Sinkronkan cabang dan akun karyawan/manajer HRIS ke server Time Tracking';

    public function handle(TimeTrackingSyncService $sync): int
    {
        if (! $sync->configured()) {
            if ($this->option('if-configured')) {
                $this->info('Integrasi Time Tracking belum dikonfigurasi; sinkronisasi dilewati.');

                return self::SUCCESS;
            }

            $this->warn('TIME_TRACKING_URL atau TIME_TRACKING_SECRET belum diatur.');

            return self::FAILURE;
        }

        $result = $sync->syncAll();
        if (! $result['ok']) {
            $this->error('Sinkronisasi ke Time Tracking gagal. Periksa log aplikasi.');

            return $this->option('if-configured') ? self::SUCCESS : self::FAILURE;
        }

        $this->info("Sinkronisasi Time Tracking selesai: {$result['branches']} cabang, {$result['users']} karyawan/manajer.");

        return self::SUCCESS;
    }
}
