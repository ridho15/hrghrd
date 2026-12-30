@extends('layouts.app')
@section('title', 'Ekspor & Impor Jadwal Shift')

@php
    $input = 'w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600';
    $label = 'block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1';
    $period = \App\Support\PayrollPeriod::range(\App\Support\PayrollPeriod::current());
@endphp

@section('content')
<div class="space-y-6 max-w-5xl">
    <div class="pb-2 border-b border-slate-200/80">
        <a href="{{ route('shifts') }}" class="text-xs font-bold text-emerald-700 hover:underline">&larr; Jadwal Shift</a>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight mt-1">Ekspor &amp; Impor Jadwal Shift</h1>
        <p class="text-sm text-slate-500 mt-1">Unduh jadwal ke Excel, atau isi jadwal banyak karyawan sekaligus di Excel lalu unggah di sini.</p>
    </div>

    <section class="bg-white rounded-2xl border border-slate-200 p-4 space-y-3" aria-labelledby="exp-title">
        <h2 id="exp-title" class="text-base font-bold text-slate-900 m-0">Ekspor</h2>
        <form method="get" action="{{ route('shifts.export') }}" class="grid grid-cols-1 sm:grid-cols-5 gap-3 items-end">
            <div>
                <label for="exp-branch" class="{{ $label }}">Cabang</label>
                <select id="exp-branch" name="branch_id" class="{{ $input }}">
                    @if(\App\Support\Access::listBranchIds() === null || count(\App\Support\Access::listBranchIds()) > 1)
                        <option value="">Semua cabang</option>
                    @endif
                    @foreach($branches as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="exp-from" class="{{ $label }}">Dari</label>
                <input id="exp-from" type="date" name="date_from" value="{{ $period['start']->toDateString() }}" required class="{{ $input }}">
            </div>
            <div>
                <label for="exp-to" class="{{ $label }}">Sampai</label>
                <input id="exp-to" type="date" name="date_to" value="{{ $period['end']->toDateString() }}" required class="{{ $input }}">
            </div>
            <div>
                <label for="exp-format" class="{{ $label }}">Format</label>
                <select id="exp-format" name="format" class="{{ $input }}">
                    <option value="xlsx">Excel (.xlsx)</option>
                    <option value="csv">CSV</option>
                </select>
            </div>
            <button type="submit" class="h-9 px-4 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold">Unduh Jadwal</button>
        </form>
        <p class="text-[11px] text-slate-500 m-0">Bawaan: periode payroll berjalan. Maksimal {{ number_format(\App\Services\ShiftTransferService::MAX_EXPORT, 0, ',', '.') }} baris.</p>
    </section>

    <section class="bg-white rounded-2xl border border-slate-200 p-4 space-y-3" aria-labelledby="imp-title">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="imp-title" class="text-base font-bold text-slate-900 m-0">Impor</h2>
            <a href="{{ route('shifts.import.template') }}" class="h-8 inline-flex items-center px-3 rounded-lg bg-white border border-slate-300 text-[11px] font-bold">Unduh Template</a>
        </div>
        <ol class="text-xs text-slate-700 list-decimal pl-5 space-y-1 m-0">
            <li>Isi satu baris per shift: <strong>Tanggal</strong> (2027-01-05 atau 05/01/2027), <strong>Jam Mulai</strong> dan <strong>Jam Selesai</strong> (08:00), <strong>Email/Username Karyawan</strong>, dan <strong>Kode Cabang</strong> (boleh kosong = cabang karyawan).</li>
            <li>Shift malam yang lewat tengah malam cukup ditulis apa adanya, misalnya 22:00 sampai 06:00.</li>
            <li>File hasil ekspor juga bisa langsung diunggah lagi setelah tanggalnya diganti; kolom lain diabaikan.</li>
            <li>Setelah unggah, sistem menampilkan pratinjau. Belum ada yang tersimpan sebelum Anda menekan <strong>Simpan</strong>.</li>
        </ol>
        <form method="post" action="{{ route('shifts.import.preview') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">
            @csrf
            <div>
                <label for="imp-file" class="{{ $label }}">File .xlsx / .csv (maks 2 MB, {{ \App\Services\ShiftTransferService::MAX_ROWS }} baris)</label>
                <input id="imp-file" type="file" name="file" required accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" class="text-xs">
            </div>
            <button type="submit" class="h-9 px-4 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold">Periksa File</button>
        </form>
        @error('file')<p class="text-xs font-bold text-rose-700 m-0" role="alert">{{ $message }}</p>@enderror
    </section>

    @isset($result)
        <section class="bg-white rounded-2xl border border-slate-200 p-4 space-y-3" aria-labelledby="prev-title">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 id="prev-title" class="text-base font-bold text-slate-900 m-0">Pratinjau: {{ $fileName }}</h2>
                    <p class="text-xs text-slate-600 m-0 mt-1">
                        <span class="font-bold text-emerald-700">{{ $result['ok'] }} siap disimpan</span> ·
                        <span class="font-bold text-amber-700">{{ $result['skip'] }} dilewati</span> ·
                        <span class="font-bold text-rose-700">{{ $result['error'] }} bermasalah</span>
                    </p>
                </div>
                @if($result['ok'] > 0)
                    <form method="post" action="{{ route('shifts.import.commit') }}" class="flex flex-wrap items-center gap-3">
                        @csrf
                        @if(\App\Support\Access::admin())
                            <label class="inline-flex items-center gap-2 text-xs font-semibold text-slate-700">
                                <input type="checkbox" name="auto_approve" value="1" class="rounded border-slate-300"> Langsung disetujui
                            </label>
                        @endif
                        <button type="submit" class="h-9 px-4 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold">Simpan {{ $result['ok'] }} jadwal</button>
                    </form>
                @endif
            </div>
            @if($result['error'] > 0)
                <p class="text-xs text-rose-800 bg-rose-50 border border-rose-200 rounded-lg px-3 py-2 m-0">Baris bermasalah tidak akan disimpan. Perbaiki di file lalu unggah ulang, atau simpan dulu yang sudah benar.</p>
            @endif
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs text-slate-700">
                    <thead class="bg-slate-50 text-[11px] font-extrabold uppercase tracking-wider text-slate-500">
                        <tr>
                            <th scope="col" class="py-2 px-3">Baris</th>
                            <th scope="col" class="py-2 px-3">Karyawan</th>
                            <th scope="col" class="py-2 px-3">Cabang</th>
                            <th scope="col" class="py-2 px-3">Tanggal</th>
                            <th scope="col" class="py-2 px-3">Jam</th>
                            <th scope="col" class="py-2 px-3">Hasil</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($result['items'] as $it)
                            <tr class="align-top">
                                <td class="py-2 px-3 tabular-nums">{{ $it['line'] }}</td>
                                <td class="py-2 px-3">{{ $it['name'] ?? $it['employee'] }}@if($it['name'])<span class="block text-[11px] text-slate-500">{{ $it['employee'] }}</span>@endif</td>
                                <td class="py-2 px-3">{{ $it['branch'] ?: '-' }}</td>
                                <td class="py-2 px-3 whitespace-nowrap tabular-nums">{{ $it['date'] ? \Carbon\Carbon::parse($it['date'])->translatedFormat('D, j M Y') : '-' }}</td>
                                <td class="py-2 px-3 whitespace-nowrap tabular-nums">{{ $it['start'] && $it['end'] ? $it['start'] . '–' . $it['end'] : '-' }}</td>
                                <td class="py-2 px-3">
                                    @if($it['state'] === 'ok')
                                        <span class="px-2 py-0.5 rounded-md text-[11px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200">Siap</span>
                                    @elseif($it['state'] === 'skip')
                                        <span class="px-2 py-0.5 rounded-md text-[11px] font-bold bg-amber-50 text-amber-800 border border-amber-200">Dilewati</span>
                                        <span class="block text-[11px] text-slate-600 mt-1">{{ $it['message'] }}</span>
                                    @else
                                        <span class="px-2 py-0.5 rounded-md text-[11px] font-bold bg-rose-50 text-rose-800 border border-rose-200">Bermasalah</span>
                                        <span class="block text-[11px] text-rose-800 mt-1">{{ $it['message'] }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endisset
</div>
@endsection
