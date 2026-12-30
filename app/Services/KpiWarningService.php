<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use App\Models\WarningLetter;
use App\Support\AdminNotifier;
use App\Support\Audit;
use App\Support\PayrollPeriod;
use App\Support\Rules;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * SP otomatis dari KPI. Skor KPI satu periode di bawah batas (default 60) membuat
 * usulan SP (draft) berisi rincian penyebabnya. HR meninjau lalu menerbitkan atau
 * membatalkan; saat diterbitkan skor dihitung ulang, jadi koreksi absensi (misalnya
 * gangguan sistem) yang dilakukan setelah usulan dibuat ikut diperhitungkan.
 */
class KpiWarningService
{
    private const LABELS = [
        'attendance' => 'Kehadiran',
        'punctuality' => 'Ketepatan waktu',
        'computer' => 'Aktivitas komputer',
        'social' => 'Balas chat cepat',
    ];

    public function __construct(private KpiService $kpi) {}

    public static function threshold(): float
    {
        return (float) max(0, Rules::int('kpi_sp_threshold'));
    }

    /**
     * Buat usulan SP untuk semua karyawan dengan skor KPI di bawah batas pada periode $month.
     *
     * @return array{created: int, skipped: int}
     */
    public function propose(string $month, ?User $actor = null): array
    {
        $threshold = self::threshold();
        if ($threshold <= 0) {
            return ['created' => 0, 'skipped' => 0];
        }

        $branches = Branch::where('active', true)->where('is_test', false)->with('brand')->get();
        $rows = $branches->isEmpty() ? [] : $this->kpi->build($branches, $month)['rows'];
        $created = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            if ($row['score'] === null || $row['score'] >= $threshold) {
                continue;
            }
            $employee = User::find($row['user_id']);
            if (! $employee || ! $employee->active || $employee->is_test) {
                $skipped++;

                continue;
            }
            $exists = WarningLetter::where('employee_id', $employee->id)
                ->where('source', WarningLetter::SOURCE_KPI)->where('kpi_month', $month)->exists();
            if ($exists) {
                $skipped++;

                continue;
            }

            $type = self::nextType($employee->id);
            $letter = WarningLetter::create([
                'employee_id' => $employee->id,
                'type' => $type,
                'status' => WarningLetter::STATUS_DRAFT,
                'source' => WarningLetter::SOURCE_KPI,
                'kpi_month' => $month,
                'kpi_score' => $row['score'],
                'kpi_detail' => self::detail($row),
                'letter_number' => "USULAN-KPI-{$month}-{$employee->id}",
                'letter_date' => now('Asia/Jakarta')->toDateString(),
                'valid_until' => now('Asia/Jakarta')->addMonthsNoOverflow(WarningLetter::DEFAULT_VALID_MONTHS)->toDateString(),
                'reason' => self::reasonText($row, $month),
                'created_by' => $actor?->id,
            ]);
            Audit::record('warning_letter', $letter->id, 'kpi_propose',
                "Usulan {$type} untuk {$employee->name}: KPI {$row['score']} pada periode " . PayrollPeriod::label($month), null,
                ['employee_id' => $employee->id, 'type' => $type, 'kpi_month' => $month, 'kpi_score' => $row['score']]);
            $created++;
        }

        if ($created > 0) {
            AdminNotifier::push('kpi_sp', "kpi-sp:{$month}", null, null,
                "{$created} usulan SP dari KPI",
                "Skor KPI periode " . PayrollPeriod::label($month) . " di bawah {$threshold}. Tinjau lalu terbitkan atau batalkan.",
                route('warning-letters.index') . '#usulan-kpi');
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * Terbitkan usulan: hitung ulang skor, isi nomor dan tanggal surat.
     */
    public function issue(WarningLetter $letter, ?string $number, string $date, ?User $actor): WarningLetter
    {
        abort_unless($letter->isDraft() && $letter->isFromKpi(), 422, 'Hanya usulan SP dari KPI yang bisa diterbitkan di sini.');
        $employee = $letter->employee()->with('branch.brand')->firstOrFail();
        $row = $employee->branch
            ? ($this->kpi->build(collect([$employee->branch]), $letter->kpi_month, (int) $employee->id)['rows'][0] ?? null)
            : null;
        $threshold = self::threshold();
        if ($row !== null && $row['score'] !== null && $row['score'] >= $threshold) {
            throw ValidationException::withMessages(['issue' => "Skor KPI {$employee->name} sekarang {$row['score']} (tidak lagi di bawah {$threshold}), mungkin karena koreksi absensi. Batalkan usulan ini."]);
        }

        $letterDate = Carbon::parse($date, 'Asia/Jakarta');
        $type = self::nextType($employee->id, $letter->id);
        $number = trim((string) $number) !== '' ? trim((string) $number) : self::nextNumber($type, $letterDate);
        if (WarningLetter::where('letter_number', $number)->where('id', '!=', $letter->id)->exists()) {
            throw ValidationException::withMessages(['issue' => "Nomor surat {$number} sudah dipakai."]);
        }

        return DB::transaction(function () use ($letter, $employee, $row, $type, $number, $letterDate, $actor) {
            $before = ['status' => $letter->status, 'type' => $letter->type, 'kpi_score' => $letter->kpi_score];
            $fields = [
                'status' => WarningLetter::STATUS_ISSUED,
                'type' => $type,
                'letter_number' => $number,
                'letter_date' => $letterDate,
                'valid_until' => $letterDate->copy()->addMonthsNoOverflow(WarningLetter::DEFAULT_VALID_MONTHS),
            ];
            if ($row !== null && $row['score'] !== null) {
                $fields += ['kpi_score' => $row['score'], 'kpi_detail' => self::detail($row), 'reason' => self::reasonText($row, $letter->kpi_month)];
            }
            $letter->update($fields);
            Audit::record('warning_letter', $letter->id, 'kpi_issue',
                "{$type} {$number} diterbitkan untuk {$employee->name} (KPI {$letter->kpi_score})", $before,
                ['status' => $letter->status, 'type' => $type, 'letter_number' => $number, 'issued_by' => $actor?->id]);

            return $letter;
        });
    }

    public function cancel(WarningLetter $letter, string $reason): void
    {
        abort_unless($letter->isDraft(), 422, 'SP yang sudah terbit dihapus lewat tombol Hapus.');
        DB::transaction(function () use ($letter, $reason) {
            Audit::record('warning_letter', $letter->id, 'kpi_cancel', $reason,
                ['employee_id' => $letter->employee_id, 'type' => $letter->type, 'kpi_month' => $letter->kpi_month, 'kpi_score' => $letter->kpi_score]);
            // Disimpan sebagai "cancelled" (tidak tampil di mana pun) supaya periode ini tidak diusulkan ulang.
            $letter->update(['status' => WarningLetter::STATUS_CANCELLED]);
        });
    }

    /**
     * SP berikutnya: SP1 bila tidak ada SP aktif, naik satu tingkat dari SP aktif tertinggi, maksimal SP3.
     */
    public static function nextType(int $employeeId, ?int $exceptId = null): string
    {
        $active = WarningLetter::active()->where('employee_id', $employeeId)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->pluck('type')->all();
        $level = 0;
        foreach ($active as $t) {
            $level = max($level, (int) substr((string) $t, 2));
        }

        return 'SP' . min(3, $level + 1);
    }

    /**
     * Nomor urut per tahun, format seperti SP manual: 023/SP1/HRG/HRGA/XII/2026.
     */
    public static function nextNumber(string $type, Carbon $date): string
    {
        $roman = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'][$date->month - 1];
        $seq = WarningLetter::issued()->whereYear('letter_date', $date->year)->count() + 1;
        do {
            $number = sprintf('%03d/%s/HRG/HRGA/%s/%d', $seq++, $type, $roman, $date->year);
        } while (WarningLetter::where('letter_number', $number)->exists());

        return $number;
    }

    /**
     * Rincian per komponen untuk surat dan tampilan.
     *
     * @param  array<string, mixed>  $row
     * @return array<int, array{key: string, label: string, score: float|null, weight: int, note: string}>
     */
    public static function detail(array $row): array
    {
        $parts = $row['parts'] ?? [];
        $out = [];
        foreach (self::LABELS as $key => $label) {
            $score = $parts[$key] ?? null;
            $note = match ($key) {
                'attendance' => "masuk {$row['present']} hari, alfa {$row['alfa']} hari",
                'punctuality' => "terlambat {$row['late']} kali dari {$row['present']} hari masuk",
                'computer' => $score === null ? 'tidak dihitung (tidak ada data komputer)' : 'aktif ' . self::num($row['active_hours'] ?? 0) . ' jam di komputer',
                'social' => $score === null ? 'tidak dihitung (tidak ada balasan chat yang dinilai)'
                    : ((int) ($row['social_replies'] ?? 0)) . ' balasan chat, ' . ((int) ($row['social_points'] ?? 0)) . ' poin',
            };
            $out[] = ['key' => $key, 'label' => $label, 'score' => $score === null ? null : (float) $score,
                'weight' => KpiService::WEIGHTS[$key], 'note' => $note];
        }

        return $out;
    }

    /**
     * Teks alasan SP: skor, rincian tiap komponen, pengurang, dan komponen terlemah.
     *
     * @param  array<string, mixed>  $row
     */
    public static function reasonText(array $row, string $month): string
    {
        $threshold = self::num(self::threshold());
        $lines = ['Skor KPI periode ' . PayrollPeriod::label($month) . ' adalah ' . self::num($row['score']) . ", di bawah batas minimal {$threshold}. Rincian:"];
        $scored = [];
        foreach (self::detail($row) as $d) {
            if ($d['score'] === null) {
                $lines[] = "- {$d['label']}: {$d['note']}.";

                continue;
            }
            $scored[$d['label']] = $d['score'];
            $lines[] = "- {$d['label']} " . self::num($d['score']) . "/100 (bobot {$d['weight']}): {$d['note']}.";
        }
        if (($row['social_bonus'] ?? 0) > 0) {
            $lines[] = '- Bonus balas chat cepat: +' . self::num($row['social_bonus']) . ' poin.';
        }
        if (($row['store_escalations'] ?? 0) > 0) {
            $lines[] = "- Laporan buka/tutup tempat usaha tidak dibuktikan {$row['store_escalations']} kali: -" . self::num($row['store_penalty']) . ' poin.';
        }
        if ($scored !== []) {
            asort($scored);
            $lines[] = 'Komponen terendah: ' . array_key_first($scored) . ' (' . self::num(reset($scored)) . '/100).';
        }

        return mb_substr(implode("\n", $lines), 0, 2000);
    }

    private static function num(float|int|null $v): string
    {
        $v = (float) $v;

        return floor($v) == $v ? number_format($v, 0, ',', '.') : number_format($v, 1, ',', '.');
    }
}
