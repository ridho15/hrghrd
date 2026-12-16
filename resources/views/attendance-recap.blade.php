@extends('layouts.app')
@section('title', 'Rekap Presensi')

@php
    $input = 'w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600';
    $label = 'block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1';
    $tone = ['H' => 'text-emerald-800', 'T' => 'text-teal-800', 'A' => 'bg-rose-100 text-rose-800 font-bold', 'I' => 'bg-amber-50 text-amber-800', 'S' => 'bg-violet-50 text-violet-800', 'C' => 'bg-blue-50 text-blue-800', 'L' => 'text-slate-400'];
@endphp

@section('content')
<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3 pb-2 border-b border-slate-200/80">
        <div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">Rekap Presensi</h1>
            <p class="text-sm text-slate-500 mt-1">Periode <strong>{{ $periodLabel }}</strong>. Kode: H masuk, T training, A alfa, I izin, S sakit (surat), C cuti, L libur.</p>
        </div>
        <a href="{{ route('attendance.recap.export', ['branch_id' => $branchId, 'month' => $month]) }}" class="px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold">Export Excel</a>
    </div>

    <form method="get" action="{{ route('attendance.recap') }}" class="flex flex-wrap items-end gap-3 bg-white rounded-2xl border border-slate-200 p-4">
        <div class="min-w-[220px]">
            <x-searchable-select
                name="branch_id"
                id="rc-branch"
                label="Cabang"
                size="sm"
                :value="$branchId"
                :options="$branches->map(fn($b) => ['value' => (string)$b->id, 'label' => $b->name, 'sublabel' => $b->code ?? ''])"
                :asyncUrl="route('lookups.branches', ['exclude_test' => 1])"
                :clearable="false"
                placeholder="Pilih cabang..."
                searchPlaceholder="Cari cabang..."
            />
        </div>
        <div>
            <label for="rc-month" class="{{ $label }}">Periode</label>
            <input id="rc-month" type="month" name="month" value="{{ $month }}" class="{{ $input }}">
        </div>
        <button type="submit" class="h-9 px-4 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold border border-slate-200">Tampilkan</button>
    </form>

    <div class="bg-white rounded-2xl border border-slate-200 overflow-x-auto">
        <table class="w-full text-left text-[11px] text-slate-700 border-collapse">
            <thead class="bg-slate-50 font-extrabold uppercase text-slate-500">
                <tr>
                    <th scope="col" class="py-2 px-3 sticky left-0 bg-slate-50">Nama</th>
                    @foreach($recap['dates'] as $date)
                        <th scope="col" class="py-2 px-1 text-center tabular-nums" title="{{ $date }}">{{ (int) substr($date, 8, 2) }}</th>
                    @endforeach
                    <th scope="col" class="py-2 px-2 text-center">Masuk</th>
                    <th scope="col" class="py-2 px-2 text-center">A</th>
                    <th scope="col" class="py-2 px-2 text-center">I</th>
                    <th scope="col" class="py-2 px-2 text-center">S</th>
                    <th scope="col" class="py-2 px-2 text-center">C</th>
                    <th scope="col" class="py-2 px-2 text-center">Telat</th>
                    <th scope="col" class="py-2 px-2 text-center">Lembur (jam)</th>
                    <th scope="col" class="py-2 px-3">Keterangan</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($recap['rows'] as $row)
                    <tr>
                        <th scope="row" class="py-2 px-3 font-bold text-slate-900 whitespace-nowrap sticky left-0 bg-white">{{ $row['employee']->name }}</th>
                        @foreach($recap['dates'] as $date)
                            @php $code = $row['days'][$date] ?? ''; @endphp
                            <td class="py-2 px-1 text-center {{ $tone[$code] ?? '' }}">{{ $code }}</td>
                        @endforeach
                        <td class="py-2 px-2 text-center font-bold tabular-nums">{{ $row['present_total'] }}</td>
                        <td class="py-2 px-2 text-center tabular-nums">{{ $row['counts']['A'] }}</td>
                        <td class="py-2 px-2 text-center tabular-nums">{{ $row['counts']['I'] }}</td>
                        <td class="py-2 px-2 text-center tabular-nums">{{ $row['counts']['S'] }}</td>
                        <td class="py-2 px-2 text-center tabular-nums">{{ $row['counts']['C'] }}</td>
                        <td class="py-2 px-2 text-center tabular-nums">{{ $row['late_count'] }}</td>
                        <td class="py-2 px-2 text-center tabular-nums">{{ $row['overtime_hours'] }}</td>
                        <td class="py-2 px-3 min-w-56">{{ $row['notes'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="{{ count($recap['dates']) + 9 }}" class="py-10 text-center text-slate-500">Tidak ada karyawan di cabang ini untuk periode tersebut.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if(!empty($recap['backups']))
        <div class="bg-white rounded-2xl border border-slate-200 overflow-x-auto" aria-labelledby="backup-title">
            <h2 id="backup-title" class="text-base font-bold text-slate-900 m-0 px-4 pt-4">Backup dari cabang lain</h2>
            <p class="text-xs text-slate-500 px-4 mt-1">Dicatat untuk cabang ini; gajinya dibayar lewat payroll cabang asal.</p>
            <table class="w-full text-left text-xs text-slate-700 mt-2">
                <thead class="bg-slate-50 text-[11px] font-extrabold uppercase text-slate-500">
                    <tr><th scope="col" class="py-2 px-4">Nama</th><th scope="col" class="py-2 px-3">Cabang asal</th><th scope="col" class="py-2 px-3 text-center">Hari masuk di sini</th><th scope="col" class="py-2 px-3 text-center">Lembur (jam)</th><th scope="col" class="py-2 px-3 text-right">Tunjangan backup</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($recap['backups'] as $b)
                        <tr>
                            <th scope="row" class="py-2 px-4 font-bold text-slate-900">{{ $b['name'] }}</th>
                            <td class="py-2 px-3">{{ $b['home_branch'] }}</td>
                            <td class="py-2 px-3 text-center tabular-nums">{{ $b['days'] }}</td>
                            <td class="py-2 px-3 text-center tabular-nums">{{ $b['overtime_hours'] }}</td>
                            <td class="py-2 px-3 text-right tabular-nums">Rp{{ number_format($b['allowance'], 0, ',', '.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
