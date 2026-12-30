<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;
use App\Support\PayrollPeriod;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * KPI gabungan per karyawan, cabang, dan brand untuk satu periode payroll.
 *
 * Skor (0-100), bobot transparan:
 * - Kehadiran 50%: hari masuk / (hari masuk + alfa).
 * - Ketepatan waktu 20%: 1 - (jumlah telat / hari masuk).
 * - Aktivitas komputer 30%: skor KPI dari aplikasi Time Tracking.
 * - Balas chat cepat 30%: rata-rata poin balasan DM/komentar Instagram di LRMsmm
 *   (10 poin bila dibalas <= 5 menit ... 0 poin bila > 24 jam), dikali 10.
 * Bonus balas cepat: +1 skor per 20 poin balasan, maksimal +10. Skor akhir maksimal 100.
 * Komponen yang datanya tidak ada (misal karyawan tanpa komputer) tidak dihitung,
 * dan bobotnya dibagi ke komponen lain.
 */
class KpiService
{
    public const WEIGHTS = ['attendance' => 50, 'punctuality' => 20, 'computer' => 30, 'social' => 30];

    public const SOCIAL_BONUS_MAX = 10.0;

    /** Pengurangan maksimal skor KPI dari anomali buka/tutup tempat usaha yang tidak dibuktikan. */

    private const STORE_PENALTY_MAX = 20;

    public const SOCIAL_POINTS_PER_BONUS = 20;

    public function __construct(
        private AttendanceRecapService $recap,
        private TimeTrackingKpiClient $tracker,
        private SocialReplyKpiClient $social,
    ) {}

    /**
     * @param  Collection<int, Branch>  $branches
     * @param  array{search?: string, score_band?: string, tracker_status?: string, sort?: string}  $filters
     * @return array{rows: array<int, array<string, mixed>>, branches: array<int, array<string, mixed>>, brands: array<int, array<string, mixed>>, tracker: bool}
     */
    public function build(Collection $branches, string $month, ?int $onlyUserId = null, array $filters = [], bool $forceRefresh = false): array
    {
        $rows = [];
        $trackerOk = false;
        $trackedByRange = [];
        $socialByRange = [];
        $storeByRange = [];
        foreach ($branches as $branch) {
            $recap = $this->recap->build((int) $branch->id, $month);
            $from = $recap['range']['start']->toDateString();
            $to = $recap['range']['end']->toDateString();
            $rangeKey = "{$from}:{$to}";
            if (! array_key_exists($rangeKey, $trackedByRange)) {
                $trackedByRange[$rangeKey] = $this->tracker->forRangeBundle($from, $to, $forceRefresh);
            }
            $tracked = $trackedByRange[$rangeKey];
            if (! array_key_exists($rangeKey, $socialByRange)) {
                $socialByRange[$rangeKey] = $this->social->forRange($from, $to, $forceRefresh);
            }
            $trackerOk = $trackerOk || $tracked !== null;
            if (! array_key_exists($rangeKey, $storeByRange)) {
                $storeByRange[$rangeKey] = $this->storeEscalations($from, $to);
            }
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
                $rows[] = $this->row($r, $branch, $empTracked, SocialReplyKpiClient::pick($socialByRange[$rangeKey], (int) $emp->id, $emp->email), $storeByRange[$rangeKey][(int) $emp->id] ?? 0);
            }
        }

        $branchGroups = $this->group($rows, 'branch_id', 'branch_name');
        $brandGroups = $this->group($rows, 'brand_id', 'brand_name');

        $filteredRows = $this->applyFiltersAndSort($rows, $filters);

        return [
            'rows' => $filteredRows,
            'total_all' => count($rows),
            'branches' => $branchGroups,
            'brands' => $brandGroups,
            'tracker' => $trackerOk,
        ];
    }

    /**
     * Mengambil rincian KPI & log aktivitas tracking satu karyawan pada periode tertentu.
     *
     * @return array<string, mixed>
     */
    public function detail(User $employee, Branch $branch, string $month, ?string $dateFilter = null, ?string $activityQuery = null): array
    {
        $recap = $this->recap->build((int) $branch->id, $month);
        $from = $recap['range']['start']->toDateString();
        $to = $recap['range']['end']->toDateString();

        $empRecap = collect($recap['rows'])->first(fn (array $item) => (int) $item['employee']->id === (int) $employee->id);
        if (! $empRecap) {
            $empRecap = [
                'employee' => $employee,
                'present_total' => 0,
                'counts' => array_fill_keys(AttendanceRecapService::CODES, 0),
                'late_count' => 0,
                'overtime_hours' => 0.0,
            ];
        }

        $bundle = $this->tracker->forEmployeeDetail((int) $employee->id, $employee->email, $from, $to);
        $trackerConnected = $bundle !== null;
        $summary = is_array($bundle['summary'] ?? null) ? $bundle['summary'] : null;

        $trackedForRow = null;
        if ($summary !== null) {
            $trackedForRow = [
                'active_seconds' => $summary['active_seconds'] ?? 0,
                'productive_pct' => $summary['kpi']['productivePct'] ?? null,
                'activity_pct' => $summary['kpi']['activityPct'] ?? null,
                'keystrokes' => $summary['keystrokes'] ?? null,
                'mouse_moves' => $summary['mouse_moves'] ?? null,
                'score' => $summary['kpi']['score'] ?? null,
                'top_apps' => $summary['top_apps'] ?? [],
                'top_websites' => $summary['top_websites'] ?? [],
                'productivity' => $summary['productivity'] ?? null,
                'agent_state' => $bundle['agent']['state'] ?? 'none',
                'last_seen' => $bundle['agent']['last_seen'] ?? null,
            ];
        }

        $social = SocialReplyKpiClient::pick($this->social->forRange($from, $to), (int) $employee->id, $employee->email);
        $kpiRow = $this->row($empRecap, $branch, $trackedForRow, $social, $this->storeEscalations($from, $to)[(int) $employee->id] ?? 0);

        $timeline = [];
        $qLow = strtolower(trim((string) $activityQuery));
        foreach ((array) ($bundle['timeline'] ?? []) as $iv) {
            if (! is_array($iv) || empty($iv['started_at']) || empty($iv['ended_at'])) {
                continue;
            }
            $startWib = Carbon::parse((string) $iv['started_at'])->setTimezone(PayrollPeriod::TZ);
            $endWib = Carbon::parse((string) $iv['ended_at'])->setTimezone(PayrollPeriod::TZ);
            $localDate = $startWib->toDateString();

            if ($dateFilter !== null && $dateFilter !== '' && $localDate !== $dateFilter) {
                continue;
            }

            $appName = (string) ($iv['foreground_app'] ?? '');
            $siteDomain = (string) ($iv['website_domain'] ?? '');
            $breakdown = is_array($iv['app_breakdown'] ?? null) ? $iv['app_breakdown'] : [];

            if ($qLow !== '') {
                $haystack = strtolower($appName . ' ' . $siteDomain . ' ' . json_encode($breakdown));
                if (! str_contains($haystack, $qLow)) {
                    continue;
                }
            }

            $activeSec = (int) ($iv['active_seconds'] ?? 0);
            $idleSec = (int) ($iv['idle_seconds'] ?? 0);
            $totalSec = max($activeSec + $idleSec, 1);

            $timeline[] = [
                'date' => $localDate,
                'date_label' => $startWib->copy()->locale('id')->translatedFormat('D, j M Y'),
                'start_time' => $startWib->format('H:i'),
                'end_time' => $endWib->format('H:i'),
                'active_seconds' => $activeSec,
                'idle_seconds' => $idleSec,
                'active_pct' => (int) round($activeSec / $totalSec * 100),
                'keystrokes' => (int) ($iv['keystrokes'] ?? 0),
                'mouse_moves' => (int) ($iv['mouse_moves'] ?? 0),
                'foreground_app' => $appName !== '' ? $appName : 'Tidak tercatat',
                'website_domain' => $siteDomain !== '' ? $siteDomain : null,
                'category' => (string) ($iv['category'] ?? 'neutral'),
                'hostname' => (string) ($iv['hostname'] ?? '-'),
                'app_breakdown' => $breakdown,
            ];
        }

        $sessions = [];
        foreach ((array) ($bundle['device_sessions'] ?? []) as $s) {
            if (! is_array($s) || empty($s['started_at'])) {
                continue;
            }
            $sStart = Carbon::parse((string) $s['started_at'])->setTimezone(PayrollPeriod::TZ);
            $sEnd = ! empty($s['ended_at']) ? Carbon::parse((string) $s['ended_at'])->setTimezone(PayrollPeriod::TZ) : null;
            $sessions[] = [
                'device_label' => (string) ($s['device_label'] ?? 'PC Cabang'),
                'device_code' => (string) ($s['device_code'] ?? '-'),
                'branch_code' => (string) ($s['branch_code'] ?? '-'),
                'started_at' => $sStart->locale('id')->translatedFormat('j M Y, H:i') . ' WIB',
                'ended_at' => $sEnd ? ($sEnd->locale('id')->translatedFormat('j M Y, H:i') . ' WIB') : 'Masih aktif',
                'active' => $sEnd === null,
            ];
        }

        return [
            'tracker_connected' => $trackerConnected,
            'tracker_found' => (bool) ($bundle['found'] ?? false),
            'range' => ['start' => $from, 'end' => $to],
            'row' => $kpiRow,
            'agent' => [
                'state' => (string) ($bundle['agent']['state'] ?? 'none'),
                'hostname' => $bundle['agent']['hostname'] ?? null,
                'last_seen' => ! empty($bundle['agent']['last_seen'])
                    ? Carbon::parse((string) $bundle['agent']['last_seen'])->setTimezone(PayrollPeriod::TZ)->locale('id')->translatedFormat('j M Y, H:i') . ' WIB'
                    : null,
                'offline_minutes' => $bundle['agent']['offline_minutes'] ?? null,
            ],
            'summary_raw' => [
                'idle_hours' => $summary !== null ? round(((int) ($summary['idle_seconds'] ?? 0)) / 3600, 1) : null,
                'active_days' => $summary['active_days'] ?? 0,
                'expected_days' => $summary['days'] ?? 0,
                'target_hours' => $summary['employee']['target_hours'] ?? 8,
            ],
            'timeline' => $timeline,
            'device_sessions' => $sessions,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array{search?: string, score_band?: string, tracker_status?: string, sort?: string}  $filters
     * @return array<int, array<string, mixed>>
     */
    private function applyFiltersAndSort(array $rows, array $filters): array
    {
        $search = strtolower(trim((string) ($filters['search'] ?? '')));
        $band = (string) ($filters['score_band'] ?? 'all');
        $tracker = (string) ($filters['tracker_status'] ?? 'all');
        $sort = (string) ($filters['sort'] ?? 'score_desc');

        $filtered = array_values(array_filter($rows, static function (array $r) use ($search, $band, $tracker): bool {
            if ($search !== '') {
                $hay = strtolower(implode(' ', array_filter([
                    $r['name'] ?? '',
                    $r['position'] ?? '',
                    $r['branch_name'] ?? '',
                    $r['brand_name'] ?? '',
                ])));
                if (! str_contains($hay, $search)) {
                    return false;
                }
            }

            if ($band !== '' && $band !== 'all') {
                $sc = $r['score'];
                if ($band === 'good' && ($sc === null || $sc < 85)) {
                    return false;
                }
                if ($band === 'fair' && ($sc === null || $sc < 70 || $sc >= 85)) {
                    return false;
                }
                if ($band === 'attention' && ($sc === null || $sc >= 70)) {
                    return false;
                }
                if ($band === 'unscored' && $sc !== null) {
                    return false;
                }
            }

            if ($tracker !== '' && $tracker !== 'all') {
                $hasActive = ($r['active_hours'] ?? 0) > 0;
                $agentState = (string) ($r['agent_state'] ?? 'none');
                if ($tracker === 'tracked' && ! $hasActive) {
                    return false;
                }
                if ($tracker === 'untracked' && $hasActive) {
                    return false;
                }
                if ($tracker === 'online' && $agentState !== 'online') {
                    return false;
                }
                if ($tracker === 'offline' && ! in_array($agentState, ['offline', 'none'], true)) {
                    return false;
                }
            }

            return true;
        }));

        usort($filtered, static function (array $a, array $b) use ($sort): int {
            return match ($sort) {
                'score_asc' => [$a['score'] ?? 999, $a['name']] <=> [$b['score'] ?? 999, $b['name']],
                'active_desc' => [$b['active_hours'] ?? -1, $b['score'] ?? -1, $a['name']] <=> [$a['active_hours'] ?? -1, $a['score'] ?? -1, $b['name']],
                'name_asc' => strcmp($a['name'], $b['name']),
                default => [$b['score'] ?? -1, $a['name']] <=> [$a['score'] ?? -1, $b['name']],
            };
        });

        return $filtered;
    }

    /**
     * @param  array<string, mixed>  $r
     * @param  array<string, mixed>|null  $t
     * @return array<string, mixed>
     */
    /**
     * Anomali buka/tutup tempat usaha yang tidak dibuktikan sampai batas waktu, per karyawan bertugas.
     *
     * @return array<int, int>
     */
    private function storeEscalations(string $from, string $to): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('store_checks')) {
            return [];
        }
        return app(\App\Services\StoreCheck\StoreCheckService::class)->escalationsByUser(null, $from, $to);
    }

    private function row(array $r, Branch $branch, ?array $t, ?array $s = null, int $storeEscalations = 0): array
    {
        $storePenalty = min(self::STORE_PENALTY_MAX, $storeEscalations * max(0, \App\Support\Rules::int('store_check_kpi_penalty')));
        $socialScored = $s !== null && (int) ($s['scored_replies'] ?? 0) > 0;
        $socialPoints = $s !== null ? (int) ($s['kpi_points'] ?? 0) : 0;
        $bonus = $socialScored ? min(self::SOCIAL_BONUS_MAX, round($socialPoints / self::SOCIAL_POINTS_PER_BONUS, 1)) : 0.0;
        $present = (int) $r['present_total'];
        $alfa = (int) $r['counts']['A'];
        $parts = [
            'attendance' => ($present + $alfa) > 0 ? $present / ($present + $alfa) * 100 : null,
            'punctuality' => $present > 0 ? max(0, 1 - $r['late_count'] / $present) * 100 : null,
            'computer' => $t !== null && (int) ($t['active_seconds'] ?? 0) > 0 ? (float) $t['score'] : null,
            'social' => $socialScored && is_numeric($s['score'] ?? null) ? (float) $s['score'] : null,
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
            'tracks_pc' => method_exists($r['employee'], 'tracksPc') ? $r['employee']->tracksPc() : true,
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
            'top_websites' => $t !== null && is_array($t['top_websites'] ?? null)
                ? array_values(array_filter(array_map(static function (mixed $site): ?array {
                    if (! is_array($site) || ! is_string($site['domain'] ?? null) || trim($site['domain']) === '') {
                        return null;
                    }

                    return [
                        'domain' => trim($site['domain']),
                        'category' => is_string($site['category'] ?? null) ? $site['category'] : 'neutral',
                        'active_seconds' => (int) ($site['active_seconds'] ?? 0),
                    ];
                }, $t['top_websites'])))
                : [],
            'productivity' => $t !== null && is_array($t['productivity'] ?? null) ? [
                'productive' => (int) ($t['productivity']['productive'] ?? 0),
                'neutral' => (int) ($t['productivity']['neutral'] ?? 0),
                'unproductive' => (int) ($t['productivity']['unproductive'] ?? 0),
            ] : null,
            'agent_state' => $t !== null && is_string($t['agent_state'] ?? null) ? $t['agent_state'] : 'none',
            'last_seen' => $t['last_seen'] ?? null,
            'social_replies' => $s !== null ? (int) ($s['replies'] ?? 0) : null,
            'social_points' => $s !== null ? $socialPoints : null,
            'social_fast' => $s !== null ? (int) ($s['within_5_minutes'] ?? 0) : null,
            'social_median_seconds' => $s !== null && is_numeric($s['median_response_seconds'] ?? null) ? (int) $s['median_response_seconds'] : null,
            'social_bonus' => $bonus,
            'parts' => array_map(fn ($v) => $v === null ? null : round($v, 1), $parts),
            'store_escalations' => $storeEscalations,
            'store_penalty' => (float) $storePenalty,
            'score' => $weight > 0 ? max(0.0, min(100.0, round($sum / $weight + $bonus - $storePenalty, 1))) : null,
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
