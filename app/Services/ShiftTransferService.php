<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Shift;
use App\Models\User;
use App\Support\Access;
use App\Support\Audit;
use App\Support\Period;
use App\Support\ShiftWindow;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Ekspor dan impor jadwal shift (CSV/XLSX). Impor memakai aturan yang sama dengan
 * form Buat Jadwal: hak cabang, karyawan aktif, jam shift wajar, periode payroll
 * terkunci, dan tidak bertumpang tindih (dengan data lama maupun baris lain di file).
 */
class ShiftTransferService
{
    public const MAX_ROWS = 2000;

    public const MAX_EXPORT = 10000;

    public const HEADERS = ['Tanggal', 'Jam Mulai', 'Jam Selesai', 'Email/Username Karyawan', 'Kode Cabang', 'Nama Karyawan', 'Jabatan', 'Status', 'Absensi', 'ID Shift'];

    /** Nama kolom yang diterima saat impor (huruf kecil, tanpa spasi ganda). */
    private const ALIASES = [
        'date' => ['tanggal', 'date', 'tgl'],
        'start' => ['jam mulai', 'mulai', 'start', 'start time', 'jam masuk'],
        'end' => ['jam selesai', 'selesai', 'end', 'end time', 'jam pulang'],
        'employee' => ['email/username karyawan', 'email', 'email karyawan', 'username', 'karyawan', 'email/username'],
        'branch' => ['kode cabang', 'cabang', 'branch', 'branch code'],
    ];

    public function __construct(private ShiftService $shifts) {}

    /**
     * @return array<int, array<int, string|int|float|null>>
     */
    public function exportRows(?int $branchId, string $from, string $to, ?string $status = null): array
    {
        $scope = Access::listBranchIds();
        $rows = [self::HEADERS];
        Shift::with(['user.position', 'branch', 'attendance'])
            ->when($scope !== null, fn ($q) => $q->whereIn('branch_id', $scope ?: [-1]))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->whereDate('start_at', '>=', $from)->whereDate('start_at', '<=', $to)
            ->orderBy('start_at')->orderBy('branch_id')
            ->limit(self::MAX_EXPORT)
            ->chunk(500, function ($chunk) use (&$rows) {
                foreach ($chunk as $s) {
                    $rows[] = [
                        $s->start_at->format('Y-m-d'),
                        $s->start_at->format('H:i'),
                        $s->end_at->format('H:i'),
                        $s->user?->email ?: ($s->user?->username ?? ''),
                        $s->branch?->code ?? '',
                        $s->user?->name ?? 'Slot terbuka',
                        $s->user?->position?->name ?? '',
                        $s->status,
                        $s->attendance ? ($s->attendance->checkout_at ? 'Masuk & pulang' : 'Masuk') : '',
                        $s->id,
                    ];
                }
            });

        return $rows;
    }

    public static function csv(array $rows): string
    {
        $h = fopen('php://temp', 'r+');
        fwrite($h, "\xEF\xBB\xBF"); // agar Excel membaca UTF-8
        foreach ($rows as $row) {
            // Cegah formula injection saat dibuka di Excel.
            fputcsv($h, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v, $row), ',', '"', '');
        }
        rewind($h);
        $out = stream_get_contents($h);
        fclose($h);

        return $out;
    }

    /**
     * Periksa semua baris tanpa menyimpan apa pun.
     *
     * @param  array<int, array<int, string>>  $rows  Baris pertama = judul kolom
     * @return array{columns: array<string, int>, items: array<int, array<string, mixed>>, ok: int, skip: int, error: int}
     */
    public function check(array $rows): array
    {
        $columns = $this->columns($rows[0] ?? []);
        $missing = array_diff(['date', 'start', 'end', 'employee'], array_keys($columns));
        if ($missing) {
            throw new \RuntimeException('Kolom wajib tidak ditemukan: ' . implode(', ', array_map(fn ($k) => [
                'date' => 'Tanggal', 'start' => 'Jam Mulai', 'end' => 'Jam Selesai', 'employee' => 'Email/Username Karyawan',
            ][$k], $missing)) . '. Pakai template dari tombol "Unduh Template".');
        }

        $users = [];
        $branches = Branch::all()->keyBy(fn ($b) => mb_strtolower((string) $b->code));
        $planned = []; // user_id => [[start, end], ...] dari baris sebelumnya di file ini
        $items = [];
        $counts = ['ok' => 0, 'skip' => 0, 'error' => 0];

        foreach (array_slice($rows, 1) as $i => $row) {
            $line = $i + 2;
            if (! array_filter($row, fn ($v) => trim((string) $v) !== '') || str_starts_with(trim((string) ($row[0] ?? '')), '#')) {
                continue;
            }
            $get = fn (string $k) => isset($columns[$k]) ? trim((string) ($row[$columns[$k]] ?? '')) : '';
            $item = ['line' => $line, 'employee' => $get('employee'), 'name' => null, 'branch' => $get('branch'),
                'date' => null, 'start' => null, 'end' => null, 'state' => 'ok', 'message' => ''];

            try {
                $date = self::parseDate($get('date'));
                $start = self::parseTime($get('start'));
                $end = self::parseTime($get('end'));
                if (! $date) {
                    throw new \RuntimeException('Tanggal tidak dikenali (pakai format 2026-12-31 atau 31/12/2026).');
                }
                if (! $start || ! $end) {
                    throw new \RuntimeException('Jam tidak dikenali (pakai format 08:00).');
                }
                $item['date'] = $date;
                $item['start'] = $start;
                $item['end'] = $end;

                $key = mb_strtolower($item['employee']);
                if ($key === '') {
                    throw new \RuntimeException('Email/username karyawan kosong.');
                }
                $user = $users[$key] ??= User::where('email', $key)->orWhere('username', ltrim($key, '@'))->first();
                if (! $user) {
                    throw new \RuntimeException("Karyawan \"{$item['employee']}\" tidak ditemukan.");
                }
                $item['user_id'] = $user->id;

                $branch = $item['branch'] !== '' ? $branches->get(mb_strtolower($item['branch'])) : $user->branch;
                if (! $branch) {
                    throw new \RuntimeException($item['branch'] !== '' ? "Kode cabang \"{$item['branch']}\" tidak ditemukan." : 'Karyawan belum punya cabang; isi kolom Kode Cabang.');
                }
                $item['branch'] = $branch->code;
                $item['branch_id'] = $branch->id;
                if (! Access::branch((int) $branch->id)) {
                    throw new \RuntimeException("Anda tidak punya akses ke cabang {$branch->code}.");
                }
                $item['name'] = $user->name;
                if (! $user->active || ! $user->isEmployedOn($date)) {
                    throw new \RuntimeException('Karyawan tidak aktif bekerja pada tanggal tersebut (nonaktif atau sudah berhenti).');
                }

                [$s, $e] = ShiftWindow::resolve($date, $start, $end);
                Period::writable((int) $branch->id, $date);

                $overlap = Shift::where('user_id', $user->id)->where('start_at', '<', $e)->where('end_at', '>', $s)->first();
                if ($overlap) {
                    $same = $overlap->start_at->eq($s) && $overlap->end_at->eq($e);
                    $item['state'] = 'skip';
                    $item['message'] = $same ? 'Shift yang sama sudah ada, dilewati.' : 'Bertumpang tindih dengan shift ' . $overlap->start_at->format('d/m H:i') . '–' . $overlap->end_at->format('H:i') . ', dilewati.';
                } else {
                    foreach ($planned[$user->id] ?? [] as [$ps, $pe]) {
                        if ($ps < $e && $pe > $s) {
                            throw new \RuntimeException('Bertumpang tindih dengan baris lain di file ini.');
                        }
                    }
                    $planned[$user->id][] = [$s, $e];
                }
            } catch (HttpExceptionInterface $ex) {
                $item['state'] = 'error';
                $item['message'] = $ex->getMessage() ?: 'Tidak valid.';
            } catch (\RuntimeException $ex) {
                $item['state'] = 'error';
                $item['message'] = $ex->getMessage();
            }
            $counts[$item['state']]++;
            $items[] = $item;
        }

        return ['columns' => $columns] + ['items' => $items] + $counts;
    }

    /**
     * Simpan baris yang lolos pemeriksaan. Setiap baris diperiksa ulang tepat sebelum disimpan.
     *
     * @return array{created: int, failed: array<int, string>}
     */
    public function commit(array $rows, bool $autoApprove, User $actor): array
    {
        $checked = $this->check($rows);
        $created = 0;
        $failed = [];
        foreach ($checked['items'] as $item) {
            if ($item['state'] !== 'ok') {
                continue;
            }
            try {
                [$s, $e] = ShiftWindow::resolve($item['date'], $item['start'], $item['end']);
                if (Shift::where('user_id', $item['user_id'])->where('start_at', '<', $e)->where('end_at', '>', $s)->exists()) {
                    $failed[] = "Baris {$item['line']}: bertumpang tindih.";

                    continue;
                }
                $this->shifts->create([
                    'user_id' => $item['user_id'], 'branch_id' => $item['branch_id'], 'date' => $item['date'],
                    'start_time' => $item['start'], 'end_time' => $item['end'], 'auto_approve' => $autoApprove,
                ], $actor);
                $created++;
            } catch (HttpExceptionInterface $ex) {
                $failed[] = "Baris {$item['line']}: " . ($ex->getMessage() ?: 'tidak valid');
            }
        }
        Audit::record('shift_import', 0, 'complete', null, null, [
            'created' => $created, 'skipped' => $checked['skip'], 'errors' => $checked['error'] + count($failed), 'auto_approve' => $autoApprove,
        ]);

        return ['created' => $created, 'failed' => $failed];
    }

    /**
     * @param  array<int, string>  $header
     * @return array<string, int>
     */
    private function columns(array $header): array
    {
        $map = [];
        foreach ($header as $idx => $name) {
            $n = trim(preg_replace('/\s+/', ' ', mb_strtolower(trim((string) $name, " \t\n\r\0\x0B\xEF\xBB\xBF"))));
            foreach (self::ALIASES as $key => $aliases) {
                if (! isset($map[$key]) && in_array($n, $aliases, true)) {
                    $map[$key] = (int) $idx;
                }
            }
        }

        return $map;
    }

    public static function parseDate(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        if (is_numeric($v) && (float) $v > 20000 && (float) $v < 80000) { // nomor seri tanggal Excel
            return Carbon::create(1899, 12, 30)->addDays((int) floor((float) $v))->toDateString();
        }
        $v = preg_replace('/\s.*$/', '', $v); // buang jam bila ada
        foreach (['!Y-m-d', '!d/m/Y', '!d-m-Y', '!d.m.Y', '!Y/m/d', '!d/m/y'] as $fmt) {
            $d = \DateTime::createFromFormat($fmt, $v);
            $errors = \DateTime::getLastErrors();
            if ($d && (! $errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $d->format('Y-m-d');
            }
        }

        return null;
    }

    public static function parseTime(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        if (is_numeric($v) && (float) $v >= 0 && (float) $v < 1) { // pecahan hari dari Excel
            $minutes = (int) round((float) $v * 1440) % 1440;

            return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
        }
        if (preg_match('/^(\d{1,2})[:.](\d{2})(?::\d{2})?$/', $v, $m) && (int) $m[1] < 24 && (int) $m[2] < 60) {
            return sprintf('%02d:%02d', $m[1], $m[2]);
        }
        if (preg_match('/^(\d{1,2})$/', $v, $m) && (int) $m[1] < 24) {
            return sprintf('%02d:00', $m[1]);
        }

        return null;
    }

    public static function branchesForExport(): Collection
    {
        return Access::listBranches();
    }
}
