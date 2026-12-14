<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Aturan lembur yang berlaku untuk cabang + jabatan tertentu.
 *
 * Urutan: cabang + jabatan, jabatan saja, cabang saja, lalu pengaturan umum.
 * Pada aturan khusus, kolom kosong (null) mengikuti pengaturan umum, dan batas
 * harian 0 berarti tanpa batas (untuk longshift).
 */
final class OvertimePolicy
{
    /**
     * @return array{rate_per_hour: int|null, threshold_minutes: int, max_daily_minutes: int, rule_id: int|null, source: string}
     */
    public static function for(?int $branchId, ?int $positionId): array
    {
        $rule = null;
        $candidates = [];
        if ($branchId && $positionId) {
            $candidates[] = [$branchId, $positionId, 'cabang + jabatan'];
        }
        if ($positionId) {
            $candidates[] = [null, $positionId, 'jabatan'];
        }
        if ($branchId) {
            $candidates[] = [$branchId, null, 'cabang'];
        }
        foreach ($candidates as [$b, $p, $label]) {
            $rule = self::rules()[($b ?? 0) . ':' . ($p ?? 0)] ?? null;
            if ($rule) {
                $rule = clone $rule;
                $rule->source = $label;
                break;
            }
        }

        return [
            // null = pakai skema umum (Rules::calculateOvertimePay)
            'rate_per_hour' => $rule ? (int) $rule->rate_per_hour : null,
            'threshold_minutes' => $rule && $rule->threshold_minutes !== null ? (int) $rule->threshold_minutes : Rules::int('overtime_threshold_minutes'),
            'max_daily_minutes' => $rule && $rule->max_daily_minutes !== null ? (int) $rule->max_daily_minutes : Rules::int('overtime_max_daily_minutes'),
            'rule_id' => $rule ? (int) $rule->id : null,
            'source' => $rule ? $rule->source : 'pengaturan umum',
        ];
    }

    /**
     * Semua aturan lembur, dimuat sekali per request (payroll menghitung banyak karyawan).
     *
     * @return array<string, object>
     */
    private static function rules(): array
    {
        $cached = request()->attributes->get('overtime_rules');
        if ($cached === null) {
            $cached = [];
            foreach (DB::table('overtime_rules')->get() as $r) {
                $cached[($r->branch_id ?? 0) . ':' . ($r->position_id ?? 0)] = $r;
            }
            request()->attributes->set('overtime_rules', $cached);
        }

        return $cached;
    }

    public static function forget(): void
    {
        request()->attributes->remove('overtime_rules');
    }

    /**
     * Menit lembur setelah batas harian (0 = tanpa batas).
     */
    public static function cap(int $minutes, int $maxDaily): int
    {
        return $maxDaily > 0 ? min($minutes, $maxDaily) : $minutes;
    }

    /**
     * Upah lembur untuk sejumlah menit menurut aturan yang berlaku.
     *
     * @param  array{rate_per_hour: int|null}  $policy
     * @return array{pay: int, units: int, weighted_hours: float, description: string}
     */
    public static function pay(int $minutes, float $baseSalary, array $policy): array
    {
        if ($policy['rate_per_hour'] === null) {
            $calc = Rules::calculateOvertimePay($minutes, $baseSalary);

            return ['pay' => $calc['pay'], 'units' => $calc['units'], 'weighted_hours' => $calc['weighted_hours'], 'description' => $calc['description']];
        }

        $hours = match (Rules::get('overtime_rounding_mode')) {
            'ceil' => (int) ceil($minutes / 60),
            'round' => (int) round($minutes / 60),
            default => intdiv($minutes, 60),
        };
        $rate = $policy['rate_per_hour'];

        return [
            'pay' => $hours * $rate,
            'units' => $hours,
            'weighted_hours' => 0.0,
            'description' => "{$hours} jam ({$minutes} mnt) x Rp " . number_format($rate, 0, ',', '.'),
        ];
    }
}
