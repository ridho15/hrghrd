@extends('layouts.app')
@section('title', 'KPI')

@php
    $input = 'w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-sm font-semibold text-slate-900 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600';
    $label = 'block text-xs font-bold text-slate-800 mb-1';
    $toneLabel = fn ($v) => $v === null ? 'belum ada data' : ($v >= 85 ? 'baik' : ($v >= 70 ? 'cukup' : 'perlu perhatian'));
    $fmt = fn ($v) => $v === null ? '–' : number_format((float) $v, 1, ',', '.');
    $tone = fn ($v) => $v === null ? 'bg-slate-100 text-slate-500' : ($v >= 85 ? 'bg-emerald-100 text-emerald-800' : ($v >= 70 ? 'bg-amber-100 text-amber-800' : 'bg-rose-100 text-rose-800'));
@endphp

@section('content')
<div class="flex flex-col gap-6">
    <div class="pb-2 border-b border-slate-200/80">
        <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">KPI {{ $staff ? 'Karyawan' : 'Saya' }}</h1>
        <p class="text-sm text-slate-600 mt-1">Periode <strong>{{ $periodLabel }}</strong></p>
        @unless($result['tracker'])
            <p class="mt-2 text-xs font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-3 py-2">Data aktivitas komputer belum tersedia (server Time Tracking belum tersambung). Skor saat ini hanya dari presensi.</p>
        @endunless
    </div>

    <form method="get" action="{{ route('kpi.index') }}" class="{{ $staff ? '' : 'order-last' }} grid grid-cols-1 sm:flex sm:flex-wrap items-end gap-3 bg-white rounded-2xl border border-slate-200 p-4">
        @if($headOffice)
            <div class="min-w-[180px]">
                <x-searchable-select
                    name="brand_id"
                    id="kpi-brand"
                    label="Brand"
                    :value="$brandId ?: ''"
                    :options="$brands->map(fn($b) => ['value' => (string)$b->id, 'label' => $b->name, 'sublabel' => $b->code ?? ''])"
                    :asyncUrl="route('lookups.brands')"
                    clearValue="0"
                    placeholder="Semua brand"
                    searchPlaceholder="Cari brand..."
                />
            </div>
        @endif
        @if($staff && $branches->count() > 1)
            <div class="min-w-[220px]">
                <x-searchable-select
                    name="branch_id"
                    id="kpi-branch"
                    label="Cabang"
                    :value="$branchId ?: ''"
                    :options="$branches->map(fn($b) => ['value' => (string)$b->id, 'label' => $b->name, 'sublabel' => $b->brand?->name ?? ($b->code ?? '')])"
                    :asyncUrl="route('lookups.branches', ['exclude_test' => 1])"
                    clearValue="0"
                    placeholder="Semua cabang"
                    searchPlaceholder="Cari cabang..."
                />
            </div>
        @endif
        <div>
            <label for="kpi-month" class="{{ $label }}">Periode</label>
            <input id="kpi-month" type="month" name="month" value="{{ $month }}" class="{{ $input }}">
        </div>
        <button type="submit" class="h-10 px-4 rounded-xl bg-white hover:bg-slate-50 active:bg-slate-100 text-slate-800 text-sm font-bold border border-slate-300">Tampilkan</button>
    </form>

    @if(! $staff)
        @php $me = $result['rows'][0] ?? null; @endphp
        @if($me)
            <section aria-labelledby="kpi-me" class="bg-white rounded-2xl border border-slate-200 p-5 space-y-5">
                <div class="flex items-end justify-between gap-4">
                    <div>
                        <h2 id="kpi-me" class="text-sm font-bold text-slate-700 m-0">Skor periode ini</h2>
                        <p class="text-5xl font-extrabold text-slate-900 tabular-nums leading-none mt-2">{{ $fmt($me['score']) }}</p>
                    </div>
                    <span class="px-2.5 py-1 rounded-lg text-sm font-bold {{ $tone($me['score']) }}">{{ $toneLabel($me['score']) }}</span>
                </div>
                <dl class="space-y-3">
                    @php
                        $computerDetail = $me['active_hours'] !== null
                            ? implode(' · ', array_filter([
                                $fmt($me['active_hours']) . ' jam aktif',
                                $me['productive_pct'] !== null ? $fmt($me['productive_pct']) . '% produktif' : null,
                                $me['keystrokes'] !== null ? number_format($me['keystrokes'], 0, ',', '.') . ' ketikan' : null,
                                $me['mouse_moves'] !== null ? number_format($me['mouse_moves'], 0, ',', '.') . ' gerak mouse' : null,
                            ]))
                            : 'tidak dipakai';
                    @endphp
                    @foreach([['attendance', 'Kehadiran', $me['present'] . ' masuk, ' . $me['alfa'] . ' alfa'], ['punctuality', 'Tepat waktu', $me['late'] . ' kali telat'], ['computer', 'Aktivitas komputer', $computerDetail]] as [$key, $name, $detail])
                        <div>
                            <div class="flex items-baseline justify-between gap-3 text-sm">
                                <dt class="font-bold text-slate-900">{{ $name }} <span class="font-medium text-slate-600">({{ $weights[$key] }}%)</span></dt>
                                <dd class="font-bold tabular-nums text-slate-900 m-0">{{ $fmt($me['parts'][$key]) }}</dd>
                            </div>
                            <div class="mt-1.5 h-2 rounded-full bg-slate-100 overflow-hidden" aria-hidden="true">
                                <div class="h-full rounded-full bg-emerald-700" style="width: {{ (int) round($me['parts'][$key] ?? 0) }}%"></div>
                            </div>
                            <p class="text-xs text-slate-600 mt-1 m-0">{{ $detail }}</p>
                            @if($key === 'computer' && ! empty($me['top_apps']))
                                <div class="mt-1.5 flex flex-wrap gap-1.5">
                                    @foreach(array_slice($me['top_apps'], 0, 3) as $app)
                                        @php
                                            $appBadge = match ($app['category']) {
                                                'productive' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
                                                'unproductive' => 'bg-rose-50 text-rose-800 border-rose-200',
                                                default => 'bg-slate-100 text-slate-700 border-slate-200',
                                            };
                                        @endphp
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-md border text-[11px] font-semibold {{ $appBadge }}">{{ $app['app_name'] }}</span>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endforeach
                </dl>
                <p class="text-xs text-slate-600 leading-relaxed m-0">Lembur {{ $fmt($me['overtime_hours']) }} jam, izin/sakit/cuti {{ $me['leave'] }} hari (tidak mengurangi skor). Komponen tanpa data tidak dihitung dan bobotnya dibagi ke komponen lain.</p>
            </section>
        @else
            <p class="bg-white rounded-2xl border border-slate-200 p-6 text-center text-sm text-slate-600">Belum ada jadwal di periode ini, jadi skor belum bisa dihitung.</p>
        @endif
    @else
    <p class="text-sm text-slate-600 -mt-2">Skor 0-100 = kehadiran {{ $weights['attendance'] }}% + tepat waktu {{ $weights['punctuality'] }}% + aktivitas komputer {{ $weights['computer'] }}%. Komponen tanpa data tidak dihitung dan bobotnya dibagi ke komponen lain.</p>

    @if($staff)
        @foreach([['Per brand', $result['brands']], ['Per cabang', $result['branches']]] as [$title, $groups])
            @if(count($groups) > 1 || $title === 'Per cabang')
                <section>
                    <h2 class="text-sm font-extrabold text-slate-800 mb-2">{{ $title }}</h2>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach($groups as $g)
                            <div class="bg-white rounded-2xl border border-slate-200 p-4">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="font-bold text-slate-900 text-sm">{{ $g['name'] }}</div>
                                    <span class="px-2 py-0.5 rounded-lg text-sm font-extrabold tabular-nums {{ $tone($g['score']) }}">{{ $fmt($g['score']) }}</span>
                                </div>
                                <div class="mt-2 text-[11px] text-slate-600 tabular-nums">
                                    {{ $g['employees'] }} karyawan · {{ $g['present'] }} hari masuk · {{ $g['alfa'] }} alfa · {{ $g['late'] }} telat · {{ $fmt($g['overtime_hours']) }} jam lembur · {{ $fmt($g['active_hours']) }} jam aktif komputer
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
        @endforeach
    @endif

    <div class="bg-white rounded-2xl border border-slate-200 overflow-x-auto">
        <table class="table-stack w-full text-left text-sm text-slate-700">
            <thead class="bg-slate-50 text-xs font-bold text-slate-600">
                <tr>
                    <th scope="col" class="py-2 px-3">Nama</th>
                    <th scope="col" class="py-2 px-3">Cabang</th>
                    <th scope="col" class="py-2 px-3 text-right">Masuk</th>
                    <th scope="col" class="py-2 px-3 text-right">Alfa</th>
                    <th scope="col" class="py-2 px-3 text-right">Telat</th>
                    <th scope="col" class="py-2 px-3 text-right">I/S/C</th>
                    <th scope="col" class="py-2 px-3 text-right">Lembur (jam)</th>
                    <th scope="col" class="py-2 px-3 text-right">Aktif komputer (jam)</th>
                    <th scope="col" class="py-2 px-3 text-right">Kehadiran</th>
                    <th scope="col" class="py-2 px-3 text-right">Tepat waktu</th>
                    <th scope="col" class="py-2 px-3 text-right">Komputer</th>
                    <th scope="col" class="py-2 px-3 text-right">Skor</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($result['rows'] as $r)
                    <tr>
                        <td class="py-2 px-3 font-semibold text-slate-900 stack-title"><span class="flex items-baseline justify-between gap-3"><span>{{ $r['name'] }}@if($r['position'])<span class="block text-xs font-medium text-slate-600">{{ $r['position'] }} &middot; {{ $r['branch_name'] }}</span>@endif<span class="sm:hidden block text-xs font-medium text-slate-700 tabular-nums mt-0.5">{{ $r['present'] }} masuk &middot; <span class="{{ $r['alfa'] ? 'text-rose-700 font-bold' : '' }}">{{ $r['alfa'] }} alfa</span> &middot; {{ $r['late'] }} telat @if($r['active_hours'] !== null)&middot; {{ $fmt($r['active_hours']) }} jam komputer @if($r['productive_pct'] !== null)<span>({{ $fmt($r['productive_pct']) }}% produktif)</span>@endif @endif</span></span><span class="sm:hidden px-2 py-0.5 rounded-lg font-extrabold tabular-nums {{ $tone($r['score']) }}">{{ $fmt($r['score']) }}</span></span></td>
                        <td class="hidden sm:table-cell py-2 px-3" data-label="Cabang"><span>{{ $r['branch_name'] }}<span class="block text-xs text-slate-600">{{ $r['brand_name'] }}</span></span></td>
                        <td class="hidden sm:table-cell py-2 px-3 text-right tabular-nums" data-label="Masuk">{{ $r['present'] }}</td>
                        <td class="hidden sm:table-cell py-2 px-3 text-right tabular-nums {{ $r['alfa'] ? 'text-rose-700 font-bold' : '' }}" data-label="Alfa">{{ $r['alfa'] }}</td>
                        <td class="hidden sm:table-cell py-2 px-3 text-right tabular-nums" data-label="Telat">{{ $r['late'] }}</td>
                        <td class="hidden sm:table-cell py-2 px-3 text-right tabular-nums" data-label="Izin/sakit/cuti">{{ $r['leave'] }}</td>
                        <td class="hidden sm:table-cell py-2 px-3 text-right tabular-nums" data-label="Lembur (jam)">{{ $fmt($r['overtime_hours']) }}</td>
                        <td class="hidden sm:table-cell py-2 px-3 text-right tabular-nums" data-label="Aktif komputer (jam)">
                            <span>{{ $fmt($r['active_hours']) }}</span>
                            @if($r['active_hours'] !== null && ($r['productive_pct'] !== null || $r['keystrokes'] !== null))
                                <span class="block text-[11px] font-medium text-slate-500">
                                    @if($r['productive_pct'] !== null)
                                        {{ $fmt($r['productive_pct']) }}% produktif
                                    @endif
                                    @if($r['keystrokes'] !== null)
                                        · {{ number_format($r['keystrokes'], 0, ',', '.') }} ketikan
                                    @endif
                                </span>
                            @endif
                            @if(! empty($r['top_apps']))
                                <span class="block text-[11px] text-slate-500 truncate max-w-[160px] ml-auto" title="{{ implode(', ', array_column($r['top_apps'], 'app_name')) }}">
                                    {{ implode(', ', array_column(array_slice($r['top_apps'], 0, 2), 'app_name')) }}
                                </span>
                            @endif
                        </td>
                        <td class="hidden sm:table-cell py-2 px-3 text-right tabular-nums" data-label="Kehadiran">{{ $fmt($r['parts']['attendance']) }}</td>
                        <td class="hidden sm:table-cell py-2 px-3 text-right tabular-nums" data-label="Tepat waktu">{{ $fmt($r['parts']['punctuality']) }}</td>
                        <td class="hidden sm:table-cell py-2 px-3 text-right tabular-nums" data-label="Komputer">{{ $fmt($r['parts']['computer']) }}</td>
                        <td class="hidden sm:table-cell py-2 px-3 text-right"><span class="px-2 py-0.5 rounded-lg font-extrabold tabular-nums {{ $tone($r['score']) }}">{{ $fmt($r['score']) }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="12" class="stack-full py-6 px-3 text-center text-slate-600">Belum ada data KPI untuk periode ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @endif
</div>
@endsection
