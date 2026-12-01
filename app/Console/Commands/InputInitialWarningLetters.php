<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\WarningLetter;
use App\Services\WarningLetterService;
use Illuminate\Console\Command;

/**
 * Data SP pertama dari HRD (Desember 2026). Karyawan dicari dengan nama persis;
 * bila tidak ada atau lebih dari satu, dilewati dan dilaporkan. Aman dijalankan
 * ulang: nomor surat yang sudah ada tidak dibuat lagi. PDF diunggah kemudian
 * dari profil karyawan.
 */
class InputInitialWarningLetters extends Command
{
    protected $signature = 'hrd:input-sp-awal {--dry-run : Hanya tampilkan, tidak menyimpan}';

    protected $description = 'Input SP pertama: 021 dan 022/SP1/HRG/HRGA/XII/2026';

    private const REASON = 'Tidak menjalankan SOP Lead Roller, tidak memakai sistem selama 1 bulan setelah diwajibkan.';

    /** @var array<int, array{number: string, name: string, date: string, type: string}> */
    private const LETTERS = [
        ['number' => '021/SP1/HRG/HRGA/XII/2026', 'name' => 'Putri Salsabila', 'date' => '2026-12-01', 'type' => 'SP1'],
        ['number' => '022/SP1/HRG/HRGA/XII/2026', 'name' => 'Aura Jasmina', 'date' => '2026-12-01', 'type' => 'SP1'],
    ];

    public function handle(WarningLetterService $service): int
    {
        $dry = (bool) $this->option('dry-run');
        $rows = [];
        $failed = false;

        foreach (self::LETTERS as $item) {
            if (WarningLetter::where('letter_number', $item['number'])->exists()) {
                $rows[] = [$item['number'], $item['name'], 'sudah ada, dilewati'];
                continue;
            }
            $matches = User::whereRaw('lower(trim(name)) = ?', [mb_strtolower($item['name'])])->get();
            if ($matches->count() !== 1) {
                $failed = true;
                $rows[] = [$item['number'], $item['name'], $matches->isEmpty() ? 'GAGAL: nama tidak ditemukan' : 'GAGAL: nama ganda (' . $matches->count() . '), input manual dari profil'];
                continue;
            }
            if (! $dry) {
                $service->create($matches->first(), [
                    'type' => $item['type'],
                    'letter_number' => $item['number'],
                    'letter_date' => $item['date'],
                    'reason' => self::REASON,
                ], null, null);
            }
            $rows[] = [$item['number'], $item['name'] . ' (ID ' . $matches->first()->id . ')', $dry ? 'akan dibuat' : 'dibuat, berlaku s.d. 1 Jun 2027'];
        }

        $this->table(['Nomor', 'Karyawan', 'Hasil'], $rows);
        if (! $dry) {
            $this->line('Unggah PDF masing-masing SP dari profil karyawan (Dokumen Kepegawaian, Surat Peringatan).');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
