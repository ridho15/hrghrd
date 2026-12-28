@extends('layouts.app')
@section('title', 'Detail KPI & Log Aktivitas · ' . $person->name)

@php
    $fmt = fn ($v) => $v === null ? '–' : number_format((float) $v, 1, ',', '.');
    $dur = function (int $seconds): string {
        if ($seconds <= 0) {
            return '0 mnt';
        }
        $hours = intdiv($seconds, 3600);
        $mins = intdiv($seconds % 3600, 60);
        if ($hours > 0) {
            return "{$hours} jam {$mins} mnt";
        }
        return max(1, $mins) . ' mnt';
    };
    $tone = fn ($v) => $v === null ? 'bg-slate-100 text-slate-600' : ($v >= 85 ? 'bg-emerald-100 text-emerald-800' : ($v >= 70 ? 'bg-amber-100 text-amber-800' : 'bg-rose-100 text-rose-800'));
    $toneLabel = fn ($v) => $v === null ? 'Belum Ada Data' : ($v >= 85 ? 'Baik' : ($v >= 70 ? 'Cukup' : 'Perlu Perhatian'));
    $catBadge = fn (string $c) => match ($c) {
        'productive' => ['Produktif', 'bg-emerald-50 text-emerald-800 border-emerald-200'],
        'unproductive' => ['Non-produktif', 'bg-rose-50 text-rose-800 border-rose-200'],
        default => ['Netral', 'bg-slate-100 text-slate-700 border-slate-200'],
    };
    $r = $detail['row'];
    $agent = $detail['agent'];
    $agentState = $agent['state'] ?? 'none';
    [$agentText, $agentClass] = match (true) {
        $agentState === 'online' => ['Agent Online', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
        $agentState === 'paused' => ['Pelacakan Dijeda', 'bg-amber-50 text-amber-800 border-amber-200'],
        $agentState === 'offline' => ['Agent Offline', 'bg-rose-50 text-rose-700 border-rose-200'],
        ! ($r['tracks_pc'] ?? true) => ['Non-PC (Tanpa Komputer)', 'bg-slate-100 text-slate-600 border-slate-200'],
        default => ['Agent Belum Terpasang', 'bg-slate-100 text-slate-600 border-slate-200'],
    };
@endphp

@section('content')
<div class="space-y-6">

    {{-- Header --}}
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 pb-4 border-b border-slate-200/80">
        <div class="space-y-1">
            <a href="{{ route('kpi.index', ['month' => $month]) }}" class="inline-flex items-center gap-1.5 text-xs font-bold text-emerald-700 hover:underline mb-1">
                &larr; Kembali ke Daftar KPI
            </a>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">{{ $person->name }}</h1>
            <p class="text-sm text-slate-600 m-0">
                {{ $person->position?->name ?? 'Staf' }} &middot; {{ $person->branch?->name ?? 'Tanpa Cabang' }} &middot; Periode <strong>{{ $periodLabel }}</strong>
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <span class="px-3 py-1 rounded-full border text-xs font-bold {{ $agentClass }}">
                {{ $agentText }}
                @if(! empty($agent['hostname']))
                    ({{ $agent['hostname'] }})
                @endif
            </span>
            @if(! empty($agent['last_seen']))
                <span class="text-xs text-slate-500 font-medium">Lapor terakhir: {{ $agent['last_seen'] }}</span>
            @endif
        </div>
    </div>

    @unless($detail['tracker_connected'])
        <div class="p-4 rounded-xl bg-amber-50 border border-amber-200 text-xs font-semibold text-amber-900">
            Layanan Time Tracking sedang tidak dapat dihubungi. Rincian presensi HRIS tetap ditampilkan di bawah.
        </div>
    @endunless

    {{-- Filter Periode & Ringkasan Skor --}}
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {{-- Kartu Skor Gabungan --}}
        <section class="bg-white rounded-2xl border border-slate-200 shadow-xs p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h2 class="text-xs font-bold uppercase tracking-wider text-slate-500 m-0">Skor KPI Gabungan</h2>
                    <p class="text-4xl font-black text-slate-900 tabular-nums mt-1 mb-0">{{ $fmt($r['score']) }}</p>
                </div>
                <span class="px-2.5 py-1 rounded-lg text-xs font-bold {{ $tone($r['score']) }}">{{ $toneLabel($r['score']) }}</span>
            </div>

            <div class="space-y-3 pt-2 border-t border-slate-100">
                @foreach([
                    ['attendance', 'Kehadiran', "{$r['present']} hari masuk · {$r['alfa']} alfa · {$r['leave']} I/S/C"],
                    ['punctuality', 'Ketepatan Waktu', "{$r['late']} kali telat dari {$r['present']} masuk"],
                    ['computer', 'Aktivitas Komputer', $r['active_hours'] !== null ? ($fmt($r['active_hours']) . ' jam aktif · ' . $fmt($r['productive_pct']) . '% produktif') : 'Belum ada aktivitas terekam'],
                    ['social', 'Balas Chat Cepat', ($r['social_replies'] ?? null) ? ($r['social_replies'] . ' balasan · ' . $r['social_points'] . ' poin · ' . $r['social_fast'] . ' dibalas <= 5 menit' . ($r['social_bonus'] > 0 ? ' · bonus +' . $fmt($r['social_bonus']) : '')) : 'Belum ada balasan chat dari LRMsmm'],
                ] as [$key, $title, $desc])
                    <div>
                        <div class="flex items-center justify-between text-xs">
                            <span class="font-bold text-slate-800">{{ $title }} ({{ $weights[$key] }}%)</span>
                            <span class="font-extrabold tabular-nums text-slate-900">{{ $fmt($r['parts'][$key]) }}</span>
                        </div>
                        <div class="mt-1 h-2 rounded-full bg-slate-100 overflow-hidden">
                            <div class="h-full rounded-full bg-emerald-600" style="width: {{ (int) round($r['parts'][$key] ?? 0) }}%"></div>
                        </div>
                        <p class="text-[11px] text-slate-500 mt-1 mb-0">{{ $desc }}</p>
                    </div>
                @endforeach
                @if(($r['store_escalations'] ?? 0) > 0)
                    <p class="text-xs font-semibold text-rose-800 m-0">Buka/tutup tempat usaha: {{ $r['store_escalations'] }} anomali tidak dibuktikan, skor −{{ $fmt($r['store_penalty']) }}.</p>
                @endif
            </div>
        </section>

        {{-- Kartu Metrik Komputer & Produktivitas --}}
        <section class="lg:col-span-2 bg-white rounded-2xl border border-slate-200 shadow-xs p-5 sm:p-6 space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-3 border-b border-slate-100">
                <div>
                    <h2 class="text-base font-extrabold text-slate-900 m-0">Ringkasan Pelacakan Komputer</h2>
                    <p class="text-xs text-slate-500 mt-0.5 m-0">Sumber langsung dari server Time Tracking rentang {{ $detail['range']['start'] }} s.d. {{ $detail['range']['end'] }}</p>
                </div>
                <form method="get" action="{{ route('kpi.show', $person->id) }}" class="flex items-center gap-2">
                    <input type="month" name="month" value="{{ $month }}" aria-label="Pilih periode" class="h-9 px-3 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-800">
                    <button type="submit" class="h-9 px-3.5 rounded-xl bg-white hover:bg-slate-50 text-slate-800 border border-slate-300 text-xs font-bold cursor-pointer">Ganti Periode</button>
                </form>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200/70">
                    <div class="text-[11px] font-bold text-slate-500 uppercase">Jam Aktif / Idle</div>
                    <div class="text-lg font-black text-slate-900 tabular-nums mt-1">{{ $fmt($r['active_hours']) }} <span class="text-xs font-semibold text-slate-500">/ {{ $fmt($detail['summary_raw']['idle_hours']) }} jam</span></div>
                </div>
                <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200/70">
                    <div class="text-[11px] font-bold text-slate-500 uppercase">Rasio Aktif</div>
                    <div class="text-lg font-black text-slate-900 tabular-nums mt-1">{{ $fmt($r['activity_pct']) }}%</div>
                </div>
                <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200/70">
                    <div class="text-[11px] font-bold text-slate-500 uppercase">Ketikan &amp; Mouse</div>
                    <div class="text-sm font-black text-slate-900 tabular-nums mt-1">{{ $r['keystrokes'] !== null ? number_format($r['keystrokes'], 0, ',', '.') : '–' }} / {{ $r['mouse_moves'] !== null ? number_format($r['mouse_moves'], 0, ',', '.') : '–' }}</div>
                </div>
                <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200/70">
                    <div class="text-[11px] font-bold text-slate-500 uppercase">Hari Aktif / Target</div>
                    <div class="text-lg font-black text-slate-900 tabular-nums mt-1">{{ $detail['summary_raw']['active_days'] }} <span class="text-xs font-semibold text-slate-500">/ {{ $detail['summary_raw']['expected_days'] }} hari</span></div>
                </div>
            </div>

            @php
                $prod = $r['productivity'] ?? ['productive' => 0, 'neutral' => 0, 'unproductive' => 0];
                $prodTotal = max(1, (int) $prod['productive'] + (int) $prod['neutral'] + (int) $prod['unproductive']);
            @endphp
            <div class="space-y-2 pt-2">
                <div class="flex items-center justify-between text-xs font-bold text-slate-700">
                    <span>Distribusi Kategori Aplikasi &amp; Website</span>
                    <span class="tabular-nums">{{ $fmt($r['productive_pct']) }}% Produktif</span>
                </div>
                <div class="h-3 rounded-full bg-slate-100 overflow-hidden flex">
                    <div class="bg-emerald-600 h-full" style="width: {{ round($prod['productive'] / $prodTotal * 100, 1) }}%" title="Produktif"></div>
                    <div class="bg-slate-400 h-full" style="width: {{ round($prod['neutral'] / $prodTotal * 100, 1) }}%" title="Netral"></div>
                    <div class="bg-rose-500 h-full" style="width: {{ round($prod['unproductive'] / $prodTotal * 100, 1) }}%" title="Non-produktif"></div>
                </div>
                <div class="flex flex-wrap gap-4 text-[11px] font-semibold text-slate-600 tabular-nums">
                    <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-emerald-600"></span> Produktif: {{ $dur((int) $prod['productive']) }}</span>
                    <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-slate-400"></span> Netral: {{ $dur((int) $prod['neutral']) }}</span>
                    <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-rose-500"></span> Non-produktif: {{ $dur((int) $prod['unproductive']) }}</span>
                </div>
            </div>
        </section>
    </div>

    {{-- Daftar Aplikasi & Website --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <section class="bg-white rounded-2xl border border-slate-200 shadow-xs p-5 sm:p-6 space-y-3">
            <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                <h2 class="text-base font-extrabold text-slate-900 m-0">Aplikasi Terpakai</h2>
                @if($headOffice)
                    <a href="{{ route('kpi.categories') }}" class="text-xs font-bold text-emerald-700 hover:underline">Atur Kategori &rarr;</a>
                @endif
            </div>
            @if(! empty($r['top_apps']))
                <ul class="divide-y divide-slate-100 text-xs">
                    @foreach($r['top_apps'] as $app)
                        @php [$lbl, $cls] = $catBadge($app['category']); @endphp
                        <li class="py-2.5 flex items-center justify-between gap-3">
                            <span class="font-bold text-slate-900 truncate">{{ $app['app_name'] }}</span>
                            <div class="flex items-center gap-2 shrink-0">
                                <span class="px-2 py-0.5 rounded-md border text-[10px] font-bold {{ $cls }}">{{ $lbl }}</span>
                                <span class="font-mono font-bold text-slate-700 tabular-nums">{{ $dur((int) $app['active_seconds']) }}</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="text-xs text-slate-500 py-4 text-center m-0">Belum ada catatan aplikasi pada periode ini.</p>
            @endif
        </section>

        <section class="bg-white rounded-2xl border border-slate-200 shadow-xs p-5 sm:p-6 space-y-3">
            <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                <h2 class="text-base font-extrabold text-slate-900 m-0">Website / Situs Terpakai</h2>
                @if($headOffice)
                    <a href="{{ route('kpi.categories') }}" class="text-xs font-bold text-emerald-700 hover:underline">Atur Kategori &rarr;</a>
                @endif
            </div>
            @if(! empty($r['top_websites']))
                <ul class="divide-y divide-slate-100 text-xs">
                    @foreach($r['top_websites'] as $site)
                        @php [$lbl, $cls] = $catBadge($site['category']); @endphp
                        <li class="py-2.5 flex items-center justify-between gap-3">
                            <span class="font-bold text-slate-900 truncate font-mono">{{ $site['domain'] }}</span>
                            <div class="flex items-center gap-2 shrink-0">
                                <span class="px-2 py-0.5 rounded-md border text-[10px] font-bold {{ $cls }}">{{ $lbl }}</span>
                                <span class="font-mono font-bold text-slate-700 tabular-nums">{{ $dur((int) $site['active_seconds']) }}</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="text-xs text-slate-500 py-4 text-center m-0">Belum ada data domain website tercatat (memerlukan aktivitas browser pada agent versi terbaru).</p>
            @endif
        </section>
    </div>

    {{-- Sesi Komputer Bersama Cabang --}}
    @if(! empty($detail['device_sessions']))
        <section class="bg-white rounded-2xl border border-slate-200 shadow-xs p-5 sm:p-6 space-y-3">
            <h2 class="text-base font-extrabold text-slate-900 m-0">Riwayat Pemakaian PC Bersama Cabang (QR)</h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                @foreach($detail['device_sessions'] as $sess)
                    <div class="p-3.5 rounded-xl border border-slate-200 bg-slate-50/70 text-xs space-y-1">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-bold text-slate-900">{{ $sess['device_label'] }}</span>
                            <span class="px-2 py-0.5 rounded bg-slate-200/70 font-mono text-[10px] font-bold">{{ $sess['device_code'] }}</span>
                        </div>
                        <div class="text-slate-600">Mulai: {{ $sess['started_at'] }}</div>
                        <div class="{{ $sess['active'] ? 'text-emerald-700 font-bold' : 'text-slate-600' }}">Selesai: {{ $sess['ended_at'] }}</div>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    {{-- Log Aktivitas Tracking (Timeline Interval) --}}
    <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
        <div class="p-4 sm:p-5 border-b border-slate-100 bg-slate-50/40 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
            <div>
                <h2 class="text-base font-extrabold text-slate-900 m-0">Log Aktivitas Tracking (Interval)</h2>
                <p class="text-xs text-slate-500 mt-0.5 m-0">Setiap baris adalah satu laporan interval aktivitas yang dikirim agent tracker (WIB).</p>
            </div>

            <form method="get" action="{{ route('kpi.show', $person->id) }}" class="flex flex-wrap items-center gap-2">
                <input type="hidden" name="month" value="{{ $month }}">
                <input
                    type="search"
                    name="q"
                    value="{{ $activityQuery }}"
                    placeholder="Filter nama app / website..."
                    data-table-search
                    class="h-9 px-3 bg-white border border-slate-200 rounded-xl text-xs font-medium text-slate-900 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600"
                >
                <input
                    type="date"
                    name="date"
                    value="{{ $dateFilter }}"
                    min="{{ $detail['range']['start'] }}"
                    max="{{ $detail['range']['end'] }}"
                    aria-label="Filter tanggal"
                    class="h-9 px-3 bg-white border border-slate-200 rounded-xl text-xs font-semibold text-slate-800"
                >
                <button type="submit" class="h-9 px-3.5 rounded-xl bg-white hover:bg-slate-50 text-slate-800 border border-slate-300 text-xs font-bold cursor-pointer">Filter</button>
                @if($dateFilter !== '' || $activityQuery !== '')
                    <a href="{{ route('kpi.show', ['userId' => $person->id, 'month' => $month]) }}" class="h-9 px-3 rounded-xl bg-white hover:bg-slate-100 text-slate-600 border border-slate-200 text-xs font-semibold inline-flex items-center">Reset</a>
                @endif
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs text-slate-700">
                <thead class="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-500 border-b border-slate-100">
                    <tr>
                        <th class="py-3 px-4">Tanggal</th>
                        <th class="py-3 px-4">Rentang Waktu (WIB)</th>
                        <th class="py-3 px-4">Aplikasi Utama</th>
                        <th class="py-3 px-4">Website / Situs</th>
                        <th class="py-3 px-4">Kategori</th>
                        <th class="py-3 px-4 text-right">Aktif / Idle</th>
                        <th class="py-3 px-4 text-right">Ketikan / Mouse</th>
                        <th class="py-3 px-4">Perangkat</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($timelinePaginator as $iv)
                        @php [$ivCatText, $ivCatClass] = $catBadge($iv['category']); @endphp
                        <tr class="hover:bg-slate-50/70">
                            <td class="py-2.5 px-4 font-semibold text-slate-900 whitespace-nowrap">{{ $iv['date_label'] }}</td>
                            <td class="py-2.5 px-4 font-mono text-slate-800 whitespace-nowrap">{{ $iv['start_time'] }} – {{ $iv['end_time'] }}</td>
                            <td class="py-2.5 px-4 font-bold text-slate-900">{{ $iv['foreground_app'] }}</td>
                            <td class="py-2.5 px-4 font-mono text-slate-700">{{ $iv['website_domain'] ?? '–' }}</td>
                            <td class="py-2.5 px-4">
                                <span class="px-2 py-0.5 rounded-md border text-[10px] font-bold {{ $ivCatClass }}">{{ $ivCatText }}</span>
                            </td>
                            <td class="py-2.5 px-4 text-right tabular-nums whitespace-nowrap">
                                <span class="font-bold text-slate-900">{{ $dur($iv['active_seconds']) }}</span>
                                <span class="text-slate-400">/ {{ $dur($iv['idle_seconds']) }}</span>
                                <span class="block text-[10px] text-emerald-700 font-semibold">{{ $iv['active_pct'] }}% aktif</span>
                            </td>
                            <td class="py-2.5 px-4 text-right tabular-nums whitespace-nowrap">
                                {{ number_format($iv['keystrokes'], 0, ',', '.') }} / {{ number_format($iv['mouse_moves'], 0, ',', '.') }}
                            </td>
                            <td class="py-2.5 px-4 font-mono text-slate-500">{{ $iv['hostname'] }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="py-8 px-4 text-center text-slate-500">
                                Belum ada log interval aktivitas yang tercatat pada rentang/filter ini.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$timelinePaginator" />
    </div>

</div>
@endsection