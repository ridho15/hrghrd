<?php

namespace App\Console\Commands;

use App\Services\StoreCheck\StoreCheckService;
use Illuminate\Console\Command;

class StoreCheckScan extends Command
{
    protected $signature = 'hrd:buka-tutup-cek';

    protected $description = 'Cek laporan buka/tutup tempat usaha yang tidak dikirim, bukti anomali yang lewat batas, dan hapus video lama.';

    public function handle(StoreCheckService $service): int
    {
        $stats = $service->scan();
        $this->info("Tidak lapor: {$stats['missing']}, eskalasi: {$stats['escalated']}, video dihapus: {$stats['videos_deleted']}");

        return self::SUCCESS;
    }
}
