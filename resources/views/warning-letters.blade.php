@extends('layouts.app')
@section('title', 'Surat Peringatan')

@php
    $input = 'w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600';
    $label = 'block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1';
@endphp

@section('content')
<div class="space-y-6">
    <div class="pb-2 border-b border-slate-200/80">
        <p class="text-xs font-bold uppercase tracking-wider text-emerald-700 m-0">Hubungan Industrial</p>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">Surat Peringatan</h1>
        <p class="text-sm text-slate-500 mt-1">Unggah SP baru dari profil karyawan (Dokumen Kepegawaian). SP aktif sampai tanggal berlakunya, default 6 bulan.</p>
    </div>

    <section id="usulan-kpi" class="bg-white rounded-2xl border border-amber-200 p-4 space-y-4" aria-labelledby="usulan-kpi-title">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 id="usulan-kpi-title" class="text-base font-bold text-slate-900 m-0">Usulan SP dari KPI</h2>
                <p class="text-xs text-slate-600 mt-1 max-w-2xl">
                    @if($threshold > 0)
                        Skor KPI satu periode di bawah {{ rtrim(rtrim(number_format($threshold, 1, ',', '.'), '0'), ',') }} otomatis membuat usulan SP (setiap pagi untuk periode yang baru selesai). Jenisnya naik bertahap: SP1, lalu SP2 bila SP1 masih aktif, lalu SP3.
                        Sebelum menerbitkan, cek dulu absensi yang error karena sistem dan koreksi lewat Koreksi Massal. Saat diterbitkan skor dihitung ulang.
                    @else
                        SP otomatis dari KPI nonaktif. Isi batas KPI di Aturan &amp; Kebijakan untuk menyalakan.
                    @endif
                </p>
            </div>
            @if($threshold > 0 && (\App\Support\Access::admin() || \App\Support\Access::hr()))
                <form method="POST" action="{{ route('warning-letters.kpi-propose') }}" class="flex flex-wrap items-end gap-2">
                    @csrf
                    <div>
                        <label for="kpi-sp-month" class="{{ $label }}">Periode</label>
                        <input id="kpi-sp-month" type="month" name="month" value="{{ $lastMonth }}" required class="{{ $input }}">
                    </div>
                    <button type="submit" class="h-9 px-4 rounded-xl bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold">Buat usulan dari KPI</button>
                </form>
            @endif
        </div>
        @error('issue')<p class="text-xs font-bold text-rose-700 m-0" role="alert">{{ $message }}</p>@enderror

        @if($drafts->isEmpty())
            <p class="text-xs text-slate-500 m-0">Tidak ada usulan SP yang menunggu.</p>
        @else
            <div class="space-y-3">
                @foreach($drafts as $d)
                    <div class="rounded-xl border border-slate-200 p-3 space-y-2">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <p class="text-sm font-bold text-slate-900 m-0">{{ $d->employee?->name }} <span class="ml-1 px-2 py-0.5 rounded-md text-[11px] font-bold bg-amber-50 text-amber-800 border border-amber-200">Usulan {{ $d->type }}</span></p>
                                <p class="text-[11px] text-slate-500 m-0">{{ $d->employee?->branch?->name ?? '-' }}{{ $d->employee?->position ? ' · ' . $d->employee->position->name : '' }} · Periode {{ \App\Support\PayrollPeriod::label($d->kpi_month) }}</p>
                            </div>
                            <p class="text-2xl font-extrabold text-rose-700 tabular-nums m-0">{{ rtrim(rtrim(number_format((float) $d->kpi_score, 1, ',', '.'), '0'), ',') }}</p>
                        </div>
                        <p class="text-xs text-slate-700 m-0" style="white-space:pre-line">{{ $d->reason }}</p>
                        <div class="flex flex-wrap items-end gap-2 pt-1">
                            <a href="{{ route('warning-letters.letter', $d->id) }}" target="_blank" rel="noopener" class="h-8 inline-flex items-center px-3 rounded-lg bg-white border border-slate-300 text-[11px] font-bold">Lihat draf surat</a>
                            <form method="POST" action="{{ route('warning-letters.issue', $d->id) }}" class="flex flex-wrap items-end gap-2">
                                @csrf
                                <div>
                                    <label for="issue-num-{{ $d->id }}" class="{{ $label }}">Nomor surat</label>
                                    <input id="issue-num-{{ $d->id }}" name="letter_number" placeholder="Kosongkan = nomor otomatis" class="{{ $input }} min-w-56">
                                </div>
                                <div>
                                    <label for="issue-date-{{ $d->id }}" class="{{ $label }}">Tanggal</label>
                                    <input id="issue-date-{{ $d->id }}" type="date" name="letter_date" value="{{ now('Asia/Jakarta')->toDateString() }}" required class="{{ $input }}">
                                </div>
                                <button type="submit" class="h-9 px-3 rounded-xl bg-rose-700 hover:bg-rose-800 text-white text-xs font-bold">Terbitkan {{ $d->type }}</button>
                            </form>
                            <form method="POST" action="{{ route('warning-letters.cancel', $d->id) }}" class="flex flex-wrap items-end gap-2">
                                @csrf
                                <div>
                                    <label for="cancel-{{ $d->id }}" class="{{ $label }}">Alasan batal</label>
                                    <input id="cancel-{{ $d->id }}" name="cancel_reason" required minlength="5" placeholder="Mis. absen error sistem 28 Des" class="{{ $input }} min-w-56">
                                </div>
                                <button type="submit" class="h-9 px-3 rounded-xl bg-white border border-slate-300 text-slate-800 text-xs font-bold">Batalkan</button>
                            </form>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    <form method="get" action="{{ route('warning-letters.index') }}" class="flex flex-wrap items-end gap-3 bg-white rounded-2xl border border-slate-200 p-4">
        <div class="min-w-[210px]">
            <x-searchable-select
                name="branch_id"
                id="wl-branch"
                label="Cabang"
                size="sm"
                :value="$branchId"
                :options="$branches->map(fn($b) => ['value' => (string)$b->id, 'label' => $b->name, 'sublabel' => $b->code ?? ''])"
                :asyncUrl="route('lookups.branches')"
                placeholder="Semua cabang"
                searchPlaceholder="Cari cabang..."
            />
        </div>
        <div>
            <label for="wl-type" class="{{ $label }}">Jenis</label>
            <select id="wl-type" name="type" class="{{ $input }}">
                <option value="">Semua jenis</option>
                @foreach(\App\Models\WarningLetter::TYPES as $t)
                    <option value="{{ $t }}" @selected($type === $t)>{{ $t }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="wl-status" class="{{ $label }}">Status</label>
            <select id="wl-status" name="status" class="{{ $input }}">
                <option value="">Semua status</option>
                <option value="active" @selected($status === 'active')>Aktif</option>
                <option value="expired" @selected($status === 'expired')>Kedaluwarsa</option>
            </select>
        </div>
        <button type="submit" class="h-9 px-4 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold border border-slate-200">Tampilkan</button>
    </form>

    <div class="bg-white rounded-2xl border border-slate-200 overflow-x-auto">
        <table class="w-full text-left text-xs text-slate-700">
            <thead class="bg-slate-50 text-[11px] font-extrabold uppercase tracking-wider text-slate-500">
                <tr>
                    <th scope="col" class="py-3 px-4">Nomor</th>
                    <th scope="col" class="py-3 px-3">Karyawan</th>
                    <th scope="col" class="py-3 px-3">Jenis</th>
                    <th scope="col" class="py-3 px-3">Tanggal</th>
                    <th scope="col" class="py-3 px-3">Status</th>
                    <th scope="col" class="py-3 px-3">Alasan</th>
                    <th scope="col" class="py-3 px-3 text-right">Berkas</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($letters as $sp)
                    <tr class="align-top">
                        <td class="py-3 px-4 font-bold text-slate-900 whitespace-nowrap">{{ $sp->letter_number }}</td>
                        <td class="py-3 px-3 whitespace-nowrap">
                            <a href="{{ route('people.show', $sp->employee_id) }}#surat-peringatan" class="font-bold text-slate-900 hover:text-emerald-700 hover:underline">{{ $sp->employee?->name }}</a>
                            <span class="block text-[11px] text-slate-500">{{ $sp->employee?->branch?->name ?? '-' }}{{ $sp->employee?->position ? ' · ' . $sp->employee->position->name : '' }}</span>
                        </td>
                        <td class="py-3 px-3 font-bold">{{ $sp->type }}</td>
                        <td class="py-3 px-3 whitespace-nowrap tabular-nums">{{ $sp->letter_date->translatedFormat('j M Y') }}</td>
                        <td class="py-3 px-3 whitespace-nowrap">
                            @if($sp->isActive())
                                <span class="px-2 py-0.5 rounded-md text-[11px] font-bold bg-rose-50 text-rose-800 border border-rose-200">Aktif</span>
                            @else
                                <span class="px-2 py-0.5 rounded-md text-[11px] font-bold bg-slate-100 text-slate-600 border border-slate-200">Kedaluwarsa</span>
                            @endif
                            <span class="block text-[11px] text-slate-500 mt-1 tabular-nums">s.d. {{ $sp->valid_until->translatedFormat('j M Y') }}</span>
                        </td>
                        <td class="py-3 px-3 min-w-56"><span style="white-space:pre-line">{{ $sp->reason }}</span>
                            @if($sp->isFromKpi())
                                <a href="{{ route('warning-letters.letter', $sp->id) }}" target="_blank" rel="noopener" class="block mt-1 text-[11px] font-bold text-emerald-700 hover:underline">Lihat surat (rincian KPI)</a>
                            @endif
                        </td>
                        <td class="py-3 px-3 text-right whitespace-nowrap">
                            @if($sp->file_path)
                                <a href="{{ route('warning-letters.file', ['id' => $sp->id, 'inline' => 1]) }}" target="_blank" rel="noopener" class="px-2.5 py-1.5 rounded-lg bg-white border border-slate-300 text-[11px] font-bold">Lihat</a>
                                <a href="{{ route('warning-letters.file', $sp->id) }}" class="px-2.5 py-1.5 rounded-lg bg-white border border-slate-300 text-[11px] font-bold">Unduh</a>
                            @else
                                <a href="{{ route('people.show', $sp->employee_id) }}#surat-peringatan" class="text-[11px] font-bold text-amber-700 hover:underline">PDF belum diunggah</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="py-10 text-center text-slate-500">Tidak ada surat peringatan untuk filter ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $letters->links() }}
</div>
@endsection
