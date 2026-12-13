@extends('layouts.app')
@section('title', 'KPI')

@php
    $input = 'w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600';
    $label = 'block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1';
    $fmt = fn ($v) => $v === null ? '–' : number_format((float) $v, 1, ',', '.');
    $tone = fn ($v) => $v === null ? 'bg-slate-100 text-slate-500' : ($v >= 85 ? 'bg-emerald-100 text-emerald-800' : ($v >= 70 ? 'bg-amber-100 text-amber-800' : 'bg-rose-100 text-rose-800'));
@endphp

@section('content')
<div class="space-y-6">
    <div class="pb-2 border-b border-slate-200/80">
        <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">KPI {{ $staff ? 'Karyawan' : 'Saya' }}</h1>
        <p class="text-sm text-slate-500 mt-1">
            Periode <strong>{{ $periodLabel }}</strong>. Skor 0-100 =
            kehadiran {{ $weights['attendance'] }}% + ketepatan waktu {{ $weights['punctuality'] }}% + aktivitas komputer {{ $weights['computer'] }}%.
            Komponen tanpa data tidak dihitung dan bobotnya dibagi ke komponen lain.
        </p>
        @unless($result['tracker'])
            <p class="mt-2 text-xs font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-3 py-2">Data aktivitas komputer belum tersedia (server Time Tracking belum tersambung). Skor saat ini hanya dari presensi.</p>
        @endunless
    </div>

    <form method="get" action="{{ route('kpi.index') }}" class="flex flex-wrap items-end gap-3 bg-white rounded-2xl border border-slate-200 p-4">
        @if($headOffice)
            <div>
                <label for="kpi-brand" class="{{ $label }}">Brand</label>
                <select id="kpi-brand" name="brand_id" class="{{ $input }}">
                    <option value="0">Semua brand</option>
                    @foreach($brands as $b)
                        <option value="{{ $b->id }}" @selected($b->id === $brandId)>{{ $b->name }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        @if($staff && $branches->count() > 1)
            <div>
                <label for="kpi-branch" class="{{ $label }}">Cabang</label>
                <select id="kpi-branch" name="branch_id" class="{{ $input }}">
                    <option value="0">Semua cabang</option>
                    @foreach($branches as $b)
                        <option value="{{ $b->id }}" @selected($b->id === $branchId)>{{ $b->name }}{{ $b->brand ? ' · ' . $b->brand->name : '' }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        <div>
            <label for="kpi-month" class="{{ $label }}">Periode</label>
            <input id="kpi-month" type="month" name="month" value="{{ $month }}" class="{{ $input }}">
        </div>
        <button type="submit" class="h-9 px-4 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold border border-slate-200">Tampilkan</button>
    </form>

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
        <table class="w-full text-left text-xs text-slate-700">
            <thead class="bg-slate-50 text-[10px] font-extrabold uppercase text-slate-500">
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
                        <td class="py-2 px-3 font-semibold text-slate-900">{{ $r['name'] }}@if($r['position'])<div class="text-[10px] font-medium text-slate-500">{{ $r['position'] }}</div>@endif</td>
                        <td class="py-2 px-3">{{ $r['branch_name'] }}<div class="text-[10px] text-slate-500">{{ $r['brand_name'] }}</div></td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $r['present'] }}</td>
                        <td class="py-2 px-3 text-right tabular-nums {{ $r['alfa'] ? 'text-rose-700 font-bold' : '' }}">{{ $r['alfa'] }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $r['late'] }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $r['leave'] }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $fmt($r['overtime_hours']) }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $fmt($r['active_hours']) }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $fmt($r['parts']['attendance']) }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $fmt($r['parts']['punctuality']) }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ $fmt($r['parts']['computer']) }}</td>
                        <td class="py-2 px-3 text-right"><span class="px-2 py-0.5 rounded-lg font-extrabold tabular-nums {{ $tone($r['score']) }}">{{ $fmt($r['score']) }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="12" class="py-6 px-3 text-center text-slate-500">Belum ada data KPI untuk periode ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
