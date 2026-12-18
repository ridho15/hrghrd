<?php

namespace App\Console\Commands;

use App\Services\HrGroup\KeycloakSyncService;
use Illuminate\Console\Command;

/**
 * Menyinkronkan seluruh Brand, Cabang (Unit), dan Staf Aktif HRIS ke Keycloak via Admin Portal.
 */
class SyncHrGroupCommand extends Command
{
    protected $signature = 'hrgroup:sync-sso {--if-configured : Keluar sukses tanpa error jika integrasi sync belum dikonfigurasi}';

    protected $description = 'Sinkronkan Brand, Unit (cabang), dan seluruh staf aktif HRD ke Keycloak SSO';

    public function handle(KeycloakSyncService $sync): int
    {
        if (! $sync->configured()) {
            if ($this->option('if-configured')) {
                $this->info('Integrasi sinkronisasi Keycloak belum dikonfigurasi; dilewati.');

                return self::SUCCESS;
            }

            $this->warn('HRG_PORTAL_URL atau HRG_SYNC_SECRET belum diatur.');

            return self::FAILURE;
        }

        $result = $sync->syncAll();
        if (! $result['ok']) {
            $this->error('Sinkronisasi ke Keycloak Admin Portal gagal. Periksa log aplikasi.');

            return $this->option('if-configured') ? self::SUCCESS : self::FAILURE;
        }

        $this->info(
            "Sinkronisasi SSO selesai: {$result['brands']} brand, {$result['branches']} unit, "
            . "{$result['created']} dibuat, {$result['updated']} diperbarui, "
            . "{$result['deactivated']} dinonaktifkan, {$result['skipped']} dilewati."
        );

        return self::SUCCESS;
    }
}
