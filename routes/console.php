<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Butuh cron di server: * * * * * cd /path/aplikasi && php artisan schedule:run >> /dev/null 2>&1
Schedule::command('hrd:lupa-absen-pulang')->hourly()->withoutOverlapping();

// Laporan buka/tutup tempat usaha: laporan yang tidak dikirim, bukti lewat batas, hapus video lama.
Schedule::command('hrd:buka-tutup-cek')->everyFifteenMinutes()->withoutOverlapping();

// SP otomatis: skor KPI periode yang baru selesai di bawah batas -> usulan SP untuk ditinjau HR.
Schedule::command('hrd:kpi-sp')->dailyAt('07:10')->withoutOverlapping();
