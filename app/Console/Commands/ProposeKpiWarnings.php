<?php

namespace App\Console\Commands;

use App\Services\KpiWarningService;
use App\Support\PayrollPeriod;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Usulan SP dari KPI periode yang baru selesai. Aman dijalankan berulang: satu karyawan
 * hanya mendapat satu usulan per periode.
 */
class ProposeKpiWarnings extends Command
{
    protected $signature = 'hrd:kpi-sp {month? : Periode YYYY-MM; default periode sebelum periode berjalan}';

    protected $description = 'Buat usulan SP untuk karyawan dengan skor KPI di bawah batas';

    public function handle(KpiWarningService $service): int
    {
        $month = (string) ($this->argument('month')
            ?: Carbon::createFromFormat('!Y-m', PayrollPeriod::current(), 'Asia/Jakarta')->subMonthNoOverflow()->format('Y-m'));
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            $this->error('Format periode harus YYYY-MM.');

            return self::FAILURE;
        }
        $res = $service->propose($month);
        $this->info("Periode {$month}: {$res['created']} usulan SP dibuat, {$res['skipped']} dilewati.");

        return self::SUCCESS;
    }
}
