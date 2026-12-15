<?php

namespace App\Services;

use App\Models\Branch;
use Illuminate\Support\Collection;

/**
 * KPI gabungan per karyawan, cabang, dan brand untuk satu periode payroll.
 *
 * Skor (0-100), bobot transparan:
 * - Kehadiran 50%: hari masuk / (hari masuk + alfa).
 * - Ketepatan waktu 20%: 1 - (jumlah telat / hari masuk).
 * - Aktivitas komputer 30%: skor KPI dari aplikasi Time Tracking.
 * Komponen yang datanya tidak ada (misal karyawan tanpa komputer) tidak dihitung,
 * dan bobotnya dibagi ke komponen lain.
 */
class KpiService
{
    public const WEIGHTS = ['attendance' => 50, 'punctuality' => 20, 'computer' => 30];

    public function __construct(
        private AttendanceRecapService $recap,
        private TimeTrackingKpiClient $tracker,
    ) {}

    /**
     * @param  Collection<int, Branch>  $branches
     * @return array{rows: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, brands: array<int, array<string, mixed>>, tracker: bool}
     */
    public function build(Collection $branches, string $month, ?int $onlyUserId = null): array
    {
        $rows = [];
        $trackerOk = false;
        $trackedByRange = [];
        foreach ($branches as $branch) {
            $recap = $this->recap->build((int) $branch->id, $month);
            $from = $recap['range']['start']->toDateString();
            $to = $recap['range']['end']->toDateString();
            $rangeKey = "{$from}:{$to}";
            if (! array_key_exists($rangeKey, $trackedByRange)) {
                $trackedByRange[$rangeKey] = $this->tracker->forRangeBundle($from, $to);
            }
            $tracked = $trackedByRange[$rangeKey];
            $trackerOk = $trackerOk || $tracked !== null;
            foreach ($recap['rows'] as $r) {
                $emp = $r['employee'];
                if ($onlyUserId !== null && (int) $emp->id !== $onlyUserId) {
                    continue;
                }
                $empTracked = null;
                if ($tracked !== null) {
                    $empEmail = $emp->email ? strtolower(trim((string) $emp->email)) : '';
                    $empTracked = $tracked['by_id'][(int) $emp->id]
                        ?? ($empEmail !== '' ? ($tracked['by_email'][$empEmail] ?? null) : null);
                }
                $rows[] = $this->row($r, $branch, $empTracked);
            }
        }

        usort($rows, fn ($a, $b) => [$b['score'] ?? -1, $a['name']] <=> [$a['score'] ?? -1, $b['name']]);

        return [
            'rows' => $rows,
            'branches' => $this->group($rows, 'branch_id', 'branch_name'),
            'brands' => $this->group($rows, 'brand_id', 'brand_name'),
            'tracker' => $trackerOk,
        ];
    }

    /**
     * @param  array<string, mixed>  $r
     * @param  array<string, mixed>|null  $t
     * @return array<string, mixed>
     */
    private function row(array $r, Branch $branch, ?array $t): array
    {
        $present = (int) $r['present_total'];
        $alfa = (int) $r['counts']['A'];
        $parts = [
            'attendance' => ($present + $alfa) > 0 ? $present / ($present + $alfa) * 100 : null,
            'punctuality' => $present > 0 ? max(0, 1 - $r['late_count'] / $present) * 100 : null,
            'computer' => $t !== null && (int) ($t['active_seconds'] ?? 0) > 0 ? (float) $t['score'] : null,
        ];
        $weight = 0;
        $sum = 0.0;
        foreach ($parts as $k => $v) {
            if ($v !== null) {
                $weight += self::WEIGHTS[$k];
                $sum += self::WEIGHTS[$k] * $v;
            }
        }

        return [
            'user_id' => (int) $r['employee']->id,
            'name' => (string) $r['employee']->name,
            'position' => $r['employee']->position->name ?? null,
            'branch_id' => (int) $branch->id,
            'branch_name' => (string) $branch->name,
            'brand_id' => $branch->brand_id ? (int) $branch->brand_id : 0,
            'brand_name' => $branch->brand->name ?? 'Tanpa brand',
            'present' => $present,
            'alfa' => $alfa,
            'late' => (int) $r['late_count'],
            'leave' => (int) ($r['counts']['I'] + $r['counts']['S'] + $r['counts']['C']),
            'overtime_hours' => (float) $r['overtime_hours'],
            'active_hours' => $t !== null ? round(((int) ($t['active_seconds'] ?? 0)) / 3600, 1) : null,
            'productive_pct' => $t !== null && isset($t['productive_pct']) ? round((float) $t['productive_pct'], 1) : null,
            'activity_pct' => $t !== null && isset($t['activity_pct']) ? round((float) $t['activity_pct'], 1) : null,
            'keystrokes' => $t !== null && isset($t['keystrokes']) ? (int) $t['keystrokes'] : null,
            'mouse_moves' => $t !== null && isset($t['mouse_moves']) ? (int) $t['mouse_moves'] : null,
            'top_apps' => $t !== null && is_array($t['top_apps'] ?? null)
                ? array_values(array_filter(array_map(static function (mixed $app): ?array {
                    if (! is_array($app) || ! is_string($app['app_name'] ?? null) || trim($app['app_name']) === '') {
                        return null;
                    }

                    return [
                        'app_name' => trim($app['app_name']),
                        'category' => is_string($app['category'] ?? null) ? $app['category'] : 'neutral',
                        'active_seconds' => (int) ($app['active_seconds'] ?? 0),
                    ];
                }, $t['top_apps'])))
                : [],
            'parts' => array_map(fn ($v) => $v === null ? null : round($v, 1), $parts),
            'score' => $weight > 0 ? round($sum / $weight, 1) : null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function group(array $rows, string $idKey, string $nameKey): array
    {
        $out = [];
        foreach ($rows as $r) {
            $g = &$out[$r[$idKey]];
            $g ??= ['id' => $r[$idKey], 'name' => $r[$nameKey], 'employees' => 0, 'scored' => 0, 'score_sum' => 0.0,
                'present' => 0, 'alfa' => 0, 'late' => 0, 'overtime_hours' => 0.0, 'active_hours' => 0.0];
            $g['employees']++;
            $g['present'] += $r['present'];
            $g['alfa'] += $r['alfa'];
            $g['late'] += $r['late'];
            $g['overtime_hours'] += $r['overtime_hours'];
            $g['active_hours'] += $r['active_hours'] ?? 0;
            if ($r['score'] !== null) {
                $g['scored']++;
                $g['score_sum'] += $r['score'];
            }
            unset($g);
        }
        foreach ($out as &$g) {
            $g['score'] = $g['scored'] > 0 ? round($g['score_sum'] / $g['scored'], 1) : null;
            $g['overtime_hours'] = round($g['overtime_hours'], 1);
            $g['active_hours'] = round($g['active_hours'], 1);
        }
        unset($g);
        $out = array_values($out);
        usort($out, fn ($a, $b) => [$b['score'] ?? -1, $a['name']] <=> [$a['score'] ?? -1, $b['name']]);

        return $out;
    }
}
