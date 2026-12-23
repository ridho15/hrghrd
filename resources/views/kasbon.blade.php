@extends('layouts.app')
@section('title', 'Kasbon')

@php
    $input = 'w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-sm font-semibold text-slate-900 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600';
    $label = 'block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1';
    $rp = fn ($n) => 'Rp' . number_format((int) $n, 0, ',', '.');
@endphp

@section('content')
<div class="space-y-6">
    <div class="pb-2 border-b border-slate-200/80">
        <p class="text-xs font-bold uppercase tracking-wider text-emerald-700 m-0">Payroll</p>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">Kasbon</h1>
        <p class="text-sm text-slate-600 mt-1">
            Kasbon dipotong penuh dari gaji periode {{ $periodLabel }}.
            @if($maxPct > 0) Batas total per karyawan {{ $maxPct }}% gaji pokok per periode. @endif
        </p>
    </div>

    <form method="get" action="{{ route('kasbon.index') }}" class="flex flex-wrap items-end gap-3 bg-white rounded-2xl border border-slate-200 p-4">
        <div>
            <label for="kb-month" class="{{ $label }}">Periode</label>
            <select id="kb-month" name="month" class="{{ $input }}">
                @foreach($months as $m)
                    <option value="{{ $m }}" @selected($m === $month)>{{ \App\Support\PayrollPeriod::label($m) }}</option>
                @endforeach
            </select>
        </div>
        @if($manage)
            <div class="min-w-[210px]">
                <x-searchable-select
                    name="branch_id"
                    id="kb-branch"
                    label="Cabang"
                    size="sm"
                    :value="$branchId ?: null"
                    :options="$branches->map(fn($b) => ['value' => (string)$b->id, 'label' => $b->name, 'sublabel' => $b->code ?? ''])"
                    :asyncUrl="route('lookups.branches')"
                    placeholder="Semua cabang"
                    searchPlaceholder="Cari cabang..."
                />
            </div>
        @endif
        <button type="submit" class="h-10 px-4 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 text-sm font-bold border border-slate-200">Tampilkan</button>
    </form>

    @if($mine)
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div class="p-4 rounded-2xl bg-white border border-slate-200">
                <span class="text-xs font-bold text-slate-600 block">Kasbon periode ini</span>
                <span class="text-xl font-black text-slate-900 tabular-nums">{{ $rp($mine['used']) }}</span>
            </div>
            <div class="p-4 rounded-2xl bg-white border border-slate-200">
                <span class="text-xs font-bold text-slate-600 block">Batas kasbon</span>
                <span class="text-xl font-black text-slate-900 tabular-nums">{{ $mine['limit'] === null ? 'Tanpa batas' : $rp($mine['limit']) }}</span>
            </div>
            <div class="p-4 rounded-2xl bg-white border border-slate-200">
                <span class="text-xs font-bold text-slate-600 block">Sisa yang masih bisa dikasbon</span>
                <span class="text-xl font-black text-emerald-700 tabular-nums">{{ $mine['left'] === null ? '-' : $rp($mine['left']) }}</span>
            </div>
        </div>
        <p class="text-xs text-slate-600 -mt-3">Kasbon dicatat oleh HR. Hubungi HR untuk mengajukan.</p>
    @endif

    @if($canRecord)
        <form method="post" action="{{ route('kasbon.store') }}" class="bg-white rounded-2xl border border-slate-200 p-4 sm:p-5 space-y-4">
            @csrf
            <input type="hidden" name="branch_id" value="{{ $branchId ?: '' }}">
            <h2 class="text-sm font-bold text-slate-900 m-0">Catat kasbon</h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <div>
                    <x-searchable-select
                        name="user_id"
                        id="kb-user"
                        label="Karyawan"
                        :value="old('user_id')"
                        :asyncUrl="route('lookups.employees', ['exclude_candidate' => 1])"
                        placeholder="Pilih karyawan"
                        searchPlaceholder="Ketik nama..."
                        required
                    />
                </div>
                <div>
                    <label for="kb-date" class="{{ $label }}">Tanggal kasbon</label>
                    <input id="kb-date" type="date" name="given_at" value="{{ old('given_at', now('Asia/Jakarta')->toDateString()) }}" max="{{ now('Asia/Jakarta')->toDateString() }}" required class="{{ $input }}">
                </div>
                <div>
                    <label for="kb-amount" class="{{ $label }}">Jumlah (Rp)</label>
                    <input id="kb-amount" type="number" inputmode="numeric" min="1000" step="1000" name="amount" value="{{ old('amount') }}" required class="{{ $input }} tabular-nums">
                </div>
                <div>
                    <label for="kb-reason" class="{{ $label }}">Keperluan</label>
                    <input id="kb-reason" type="text" name="reason" maxlength="255" value="{{ old('reason') }}" required class="{{ $input }}" placeholder="Misal: biaya berobat anak">
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" class="h-11 px-5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-sm font-bold">Simpan kasbon</button>
                <span class="text-xs text-slate-600">Periode potongan mengikuti tanggal kasbon (cut-off tanggal 20).</span>
            </div>
        </form>
    @endif

    @if($manage && $perEmployee->isNotEmpty())
        <div class="bg-white rounded-2xl border border-slate-200 overflow-x-auto">
            <div class="px-4 py-3 border-b border-slate-100 flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="text-sm font-bold text-slate-900 m-0">Rekap per karyawan</h2>
                <span class="text-sm font-bold text-slate-900 tabular-nums">Total kasbon {{ $rp($total) }}</span>
            </div>
            <table class="w-full text-left text-sm text-slate-700">
                <thead class="bg-slate-50 text-[11px] font-extrabold uppercase tracking-wider text-slate-600">
                    <tr>
                        <th scope="col" class="py-2.5 px-4">Karyawan</th>
                        <th scope="col" class="py-2.5 px-3 text-right">Kasbon</th>
                        <th scope="col" class="py-2.5 px-3 text-right">Batas</th>
                        <th scope="col" class="py-2.5 px-3 text-right">Sisa batas</th>
                        <th scope="col" class="py-2.5 px-3 text-right">Slip gaji</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($perEmployee as $row)
                        <tr>
                            <td class="py-2.5 px-4">
                                <span class="font-bold text-slate-900">{{ $row['employee']?->name }}</span>
                                <span class="block text-[11px] text-slate-600">{{ $row['employee']?->branch?->name ?? '-' }}</span>
                            </td>
                            <td class="py-2.5 px-3 text-right tabular-nums font-bold text-rose-700">{{ $rp($row['used']) }}</td>
                            <td class="py-2.5 px-3 text-right tabular-nums">{{ $row['limit'] === null ? 'Tanpa batas' : $rp($row['limit']) }}</td>
                            <td class="py-2.5 px-3 text-right tabular-nums">{{ $row['left'] === null ? '-' : $rp($row['left']) }}</td>
                            <td class="py-2.5 px-3 text-right whitespace-nowrap">
                                @if($row['employee'])
                                    <a href="{{ route('payroll.slip', ['userId' => $row['employee']->id, 'branch_id' => $row['employee']->branch_id, 'month' => $month]) }}" class="text-xs font-bold text-emerald-800 hover:underline">Lihat sisa gaji</a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="bg-white rounded-2xl border border-slate-200 overflow-x-auto">
        <div class="px-4 py-3 border-b border-slate-100">
            <h2 class="text-sm font-bold text-slate-900 m-0">Riwayat kasbon</h2>
        </div>
        <table class="w-full text-left text-sm text-slate-700">
            <thead class="bg-slate-50 text-[11px] font-extrabold uppercase tracking-wider text-slate-600">
                <tr>
                    <th scope="col" class="py-2.5 px-4">Tanggal</th>
                    @if($manage)<th scope="col" class="py-2.5 px-3">Karyawan</th>@endif
                    <th scope="col" class="py-2.5 px-3 text-right">Jumlah</th>
                    <th scope="col" class="py-2.5 px-3">Keperluan</th>
                    <th scope="col" class="py-2.5 px-3">Status</th>
                    @if($canRecord)<th scope="col" class="py-2.5 px-3 text-right">Tindakan</th>@endif
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($advances as $ca)
                    <tr class="align-top">
                        <td class="py-2.5 px-4 whitespace-nowrap tabular-nums">{{ $ca->given_at->translatedFormat('j M Y') }}</td>
                        @if($manage)
                            <td class="py-2.5 px-3 whitespace-nowrap">
                                <span class="font-bold text-slate-900">{{ $ca->user?->name }}</span>
                                <span class="block text-[11px] text-slate-600">{{ $ca->user?->branch?->name ?? '-' }}</span>
                            </td>
                        @endif
                        <td class="py-2.5 px-3 text-right tabular-nums font-bold {{ $ca->status === 'active' ? 'text-rose-700' : 'text-slate-400 line-through' }}">{{ $rp($ca->amount) }}</td>
                        <td class="py-2.5 px-3 min-w-48">
                            {{ $ca->reason }}
                            <span class="block text-[11px] text-slate-600">Dicatat {{ $ca->recorder?->name ?? '-' }}</span>
                        </td>
                        <td class="py-2.5 px-3 whitespace-nowrap">
                            @if($ca->status === 'active')
                                <span class="px-2 py-0.5 rounded-md text-[11px] font-bold bg-amber-50 text-amber-900 border border-amber-200">Dipotong dari gaji</span>
                            @else
                                <span class="px-2 py-0.5 rounded-md text-[11px] font-bold bg-slate-100 text-slate-700 border border-slate-200">Dibatalkan</span>
                                <span class="block text-[11px] text-slate-600 mt-1 whitespace-normal max-w-48">{{ $ca->cancel_reason }}</span>
                            @endif
                        </td>
                        @if($canRecord)
                            <td class="py-2.5 px-3 text-right">
                                @if($ca->status === 'active')
                                    <details class="inline-block text-left">
                                        <summary class="cursor-pointer text-xs font-bold text-rose-700 hover:underline list-none">Batalkan</summary>
                                        <form method="post" action="{{ route('kasbon.cancel', $ca->id) }}" class="mt-2 flex flex-col gap-2 w-56">
                                            @csrf
                                            <label for="kb-cancel-{{ $ca->id }}" class="sr-only">Alasan pembatalan</label>
                                            <input id="kb-cancel-{{ $ca->id }}" type="text" name="cancel_reason" maxlength="255" required placeholder="Alasan, misal: salah input" class="{{ $input }}">
                                            <button type="submit" class="h-10 px-3 rounded-xl bg-rose-700 hover:bg-rose-800 text-white text-xs font-bold">Batalkan kasbon</button>
                                        </form>
                                    </details>
                                @endif
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="6" class="py-10 text-center text-slate-600">Belum ada kasbon di periode ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
