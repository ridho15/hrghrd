@extends('layouts.app')
@section('title', 'Kalkulasi & Rekap Payroll')

@section('content')
<div class="space-y-6">
    {{-- Header Modul & Status Siklus --}}
    <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-4 pb-4 border-b border-slate-200/80">
        <div>
            <div class="inline-flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-emerald-700 bg-emerald-50 px-2.5 py-1 rounded-md mb-2 border border-emerald-200/60">
                <svg class="w-3.5 h-3.5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                <span>Otomasi Penggajian & Audit</span>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">
                Kalkulasi & Rekap Payroll
            </h1>
            <p class="text-sm text-slate-500 mt-1">
                Rekapitulasi gaji dan remunerasi cabang <strong>{{ $branch->name }}</strong> untuk periode <strong>{{ $periodLabel }}</strong>.
            </p>
        </div>

        {{-- Status Siklus Penggajian --}}
        <div>
            @php
                $statusConfig = match($run?->status) {
                    'locked' => ['label' => 'TERKUNCI PERMANEN', 'class' => 'bg-emerald-50 text-emerald-800 border-emerald-300 ring-2 ring-emerald-500/20', 'dot' => 'bg-emerald-500'],
                    'approved' => ['label' => 'DISETUJUI (APPROVED)', 'class' => 'bg-emerald-50 text-emerald-800 border-emerald-300', 'dot' => 'bg-emerald-500'],
                    'draft' => ['label' => 'DRAF TERSIMPAN', 'class' => 'bg-amber-50 text-amber-800 border-amber-300', 'dot' => 'bg-amber-500 animate-pulse'],
                    default => ['label' => 'BELUM ADA DRAF', 'class' => 'bg-slate-100 text-slate-600 border-slate-200', 'dot' => 'bg-slate-400']
                };
            @endphp
            <span class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-xl text-xs font-extrabold uppercase tracking-wider border {{ $statusConfig['class'] }}">
                <span class="w-2 h-2 rounded-full {{ $statusConfig['dot'] }}"></span>
                <span>STATUS: {{ $statusConfig['label'] }}</span>
            </span>
        </div>
    </div>

    {{-- Kartu Ringkasan Finansial Eksekutif (4 Metrik Utama) --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        {{-- Total Kas Bersih (Net Pay) --}}
        <div class="p-5 rounded-2xl bg-slate-900 border border-slate-800 text-white shadow-xs">
            <span class="text-xs uppercase font-bold tracking-wider text-emerald-400 block">Sisa yang harus ditransfer</span>
            <span class="text-2xl font-black tracking-tight text-white block mt-1 tabular-nums">
                Rp{{ number_format($summary['total_net'], 0, ',', '.') }}
            </span>
            <span class="text-[11px] text-slate-300 mt-1 block">
                Ke {{ $summary['employee_count'] }} karyawan
                @if(($summary['total_cash_advance'] ?? 0) > 0) &middot; setelah dikurangi kasbon Rp{{ number_format($summary['total_cash_advance'], 0, ',', '.') }} yang sudah dibayar (<a href="{{ route('kasbon.index', ['branch_id' => $branchId, 'month' => $month]) }}" class="underline text-emerald-300">lihat kasbon</a>)@endif
            </span>
        </div>

        {{-- Total Gaji Pokok Prorata --}}
        <div class="p-5 rounded-2xl bg-white border border-slate-200 shadow-xs">
            <span class="text-xs uppercase font-bold tracking-wider text-slate-500 block">Gaji Pokok Prorata</span>
            <span class="text-xl font-black tracking-tight text-slate-900 block mt-1 tabular-nums">
                Rp{{ number_format($summary['total_base'], 0, ',', '.') }}
            </span>
            <span class="text-[11px] text-slate-400 mt-1 block">
                Dasar upah terhitung bulan ini
            </span>
        </div>

        {{-- Total Tunjangan Lembur --}}
        <div class="p-5 rounded-2xl bg-white border border-slate-200 shadow-xs">
            <span class="text-xs uppercase font-bold tracking-wider text-emerald-700 block">Tunjangan Lembur Sah</span>
            <span class="text-xl font-black tracking-tight text-emerald-800 block mt-1 tabular-nums">
                + Rp{{ number_format($summary['total_overtime'], 0, ',', '.') }}
            </span>
            <span class="text-[11px] text-slate-400 mt-1 block">
                Kompensasi lembur disetujui
            </span>
        </div>

        {{-- Total Potongan --}}
        <div class="p-5 rounded-2xl bg-white border border-slate-200 shadow-xs">
            <span class="text-xs uppercase font-bold tracking-wider text-rose-700 block">Potongan Disiplin & Alfa</span>
            <span class="text-xl font-black tracking-tight text-rose-700 block mt-1 tabular-nums">
                − Rp{{ number_format($summary['total_deductions'], 0, ',', '.') }}
            </span>
            <span class="text-[11px] text-slate-400 mt-1 block">
                Potongan mangkir & denda terlambat
            </span>
        </div>
    </div>

    {{-- Filter Periode & Bilah Aksi Utama --}}
    <section class="bg-white rounded-2xl border border-slate-200 shadow-xs p-5 sm:p-6 space-y-5">
        <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4 pb-4 border-b border-slate-100">
            {{-- Form Seleksi Cabang & Bulan --}}
            <form method="get" action="{{ route('payroll.index') }}" class="flex flex-wrap items-end gap-3">
                <div class="w-56 sm:w-64">
                    <x-searchable-select
                        name="branch_id"
                        id="payroll-branch-select"
                        label="Cabang Operasional"
                        :value="$branchId"
                        :options="$branches->map(fn($b) => ['value' => $b->id, 'label' => $b->name, 'sublabel' => $b->code])"
                        placeholder="Pilih Cabang..."
                        searchPlaceholder="Cari cabang..."
                    />
                </div>

                <div>
                    <label for="payroll-month" class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">
                        Periode Bulan
                    </label>
                    <input id="payroll-month" type="month" name="month" value="{{ $month }}" required aria-describedby="payroll-month-range" class="h-10 px-3.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-semibold text-slate-900 focus:bg-white focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600 tabular-nums">
                    <span id="payroll-month-range" class="text-[11px] text-slate-500 mt-0.5 block">{{ $periodLabel }}</span>
                </div>

                <button type="submit" class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold uppercase tracking-wider border border-slate-200 transition-colors cursor-pointer h-10">
                    Muat Data
                </button>
            </form>

            {{-- Tombol Aksi Siklus Penggajian --}}
            <div class="flex flex-wrap items-center gap-2">
                @if(!$run || $run->status === 'draft')
                    <form method="post" action="{{ route('payroll.generate') }}">
                        @csrf
                        <input type="hidden" name="branch_id" value="{{ $branchId }}">
                        <input type="hidden" name="month" value="{{ $month }}">
                        <button type="submit" title="Simpan Draf Payroll" class="px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold uppercase tracking-wider shadow-sm transition-colors cursor-pointer flex items-center gap-1.5 h-10">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path></svg>
                            <span>{{ $run ? 'Hitung Ulang Draf' : 'Simpan Draf Payroll' }}</span>
                        </button>
                    </form>
                @endif

                @if($run && $run->status === 'draft')
                    <form method="post" action="{{ route('payroll.approve') }}">
                        @csrf
                        <input type="hidden" name="branch_id" value="{{ $branchId }}">
                        <input type="hidden" name="month" value="{{ $month }}">
                        <button
                            type="submit"
                            data-confirm="Setujui seluruh kalkulasi penggajian periode {{ $month }} untuk cabang terpilih? Pastikan seluruh prasyarat dan jam kerja telah diverifikasi."
                            data-confirm-title="Persetujuan Penggajian"
                            data-confirm-variant="primary"
                            data-confirm-btn="Ya, Setujui"
                            class="px-4 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold uppercase tracking-wider shadow-sm transition-colors cursor-pointer flex items-center gap-1.5 h-10"
                        >
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                            <span>Setujui Periode</span>
                        </button>
                    </form>
                @endif

                @if($run && $run->status === 'approved')
                    <form method="post" action="{{ route('payroll.lock') }}">
                        @csrf
                        <input type="hidden" name="branch_id" value="{{ $branchId }}">
                        <input type="hidden" name="month" value="{{ $month }}">
                        <button
                            type="submit"
                            data-confirm="Kunci penggajian periode {{ $month }} secara permanen? Data yang telah dikunci tidak dapat diubah, disesuaikan, atau dihitung ulang lagi demi kepatuhan audit."
                            data-confirm-title="Kunci Permanen Penggajian"
                            data-confirm-variant="warning"
                            data-confirm-btn="Ya, Kunci Permanen"
                            class="px-4 py-2.5 rounded-xl bg-rose-700 hover:bg-rose-800 text-white text-xs font-bold uppercase tracking-wider shadow-sm transition-colors cursor-pointer flex items-center gap-1.5 h-10"
                        >
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path></svg>
                            <span>Kunci Periode Permanen</span>
                        </button>
                    </form>
                @endif

                @if($run && $run->status !== 'locked' && auth()->user()->role === 'admin')
                    <form method="post" action="{{ route('payroll.reset') }}">
                        @csrf
                        <input type="hidden" name="branch_id" value="{{ $branchId }}">
                        <input type="hidden" name="month" value="{{ $month }}">
                        <button
                            type="submit"
                            data-confirm="Reset seluruh draf penggajian periode {{ $month }} cabang ini? Semua kalkulasi tersimpan dan penyesuaian manual akan dihapus sehingga data absensi dihitung ulang secara dinamis."
                            data-confirm-title="Reset Draf Penggajian"
                            data-confirm-variant="danger"
                            data-confirm-btn="Ya, Reset Draf"
                            class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-rose-50 text-slate-700 hover:text-rose-700 text-xs font-bold uppercase tracking-wider border border-slate-200 hover:border-rose-200 transition-colors shadow-2xs cursor-pointer flex items-center gap-1.5 h-10"
                            title="Hapus draf dan reset kalkulasi penggajian"
                        >
                            <svg class="w-4 h-4 text-rose-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                            <span>Reset Draf</span>
                        </button>
                    </form>
                @endif

                @if($run && in_array($run->status, ['approved', 'locked']))
                    <a href="{{ route('payroll.export', ['branch_id' => $branchId, 'month' => $month]) }}" class="px-4 py-2.5 rounded-xl bg-emerald-50 hover:bg-emerald-100 text-emerald-800 text-xs font-bold uppercase tracking-wider border border-emerald-200 transition-colors shadow-2xs flex items-center gap-1.5 h-10">
                        <svg class="w-4 h-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path></svg>
                        <span>Ekspor CSV</span>
                    </a>
                @endif
            </div>
        </div>

        @if(!empty($excludedNotes))
            <div class="rounded-2xl bg-slate-50 border border-slate-200 p-4 text-xs text-slate-700" role="note">
                <strong class="block text-slate-900 mb-1">Tidak ikut payroll cabang ini:</strong>
                {{ implode('; ', $excludedNotes) }}.
            </div>
        @endif

        {{-- Banner Peringatan 7-Gate Blockers --}}
        @if($blockers)
            <div class="rounded-2xl bg-amber-50/90 border border-amber-200/90 p-4 text-amber-900 flex items-start gap-3 shadow-xs">
                <svg class="w-5 h-5 text-amber-600 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                <div class="text-xs sm:text-sm">
                    <strong class="font-bold block text-amber-950 mb-1">Prasyarat Persetujuan Belum Terpenuhi:</strong>
                    <p class="m-0 text-amber-800 leading-relaxed">
                        Sebelum periode ini dapat disetujui, harap selesaikan kendala presensi/perizinan berikut terlebih dahulu: <strong>{{ implode(', ', $blockers) }}</strong>.
                    </p>
                </div>
            </div>
        @endif
    </section>

    {{-- Form Koreksi Finansial Manual (Collapsible Drawer agar tidak mengganggu) --}}
    @if(!$run || $run->status === 'draft')
        <div class="bg-white rounded-2xl border border-slate-200 shadow-xs p-5 sm:p-6">
            <details class="group">
                <summary class="flex items-center justify-between cursor-pointer list-none select-none">
                    <div class="flex items-center gap-3">
                        <span class="w-8 h-8 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold text-sm">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"></path></svg>
                        </span>
                        <div>
                            <h2 class="text-sm font-bold text-slate-900 tracking-tight m-0">Tambah Koreksi Finansial Manual (Bonus / Potongan)</h2>
                            <p class="text-xs text-slate-500 m-0">Klik untuk membuka formulir penyesuaian upah non-rutin. Kasbon dicatat di menu Kasbon.</p>
                        </div>
                    </div>
                    <span class="text-xs font-bold text-emerald-700 group-open:rotate-180 transition-transform">
                        ▼
                    </span>
                </summary>

                <form method="post" action="{{ route('payroll.adjustment') }}" class="grid grid-cols-1 sm:grid-cols-3 gap-4 items-end mt-4 pt-4 border-t border-slate-100">
                    @csrf
                    <input type="hidden" name="month" value="{{ $month }}">

                    <div>
                        <x-searchable-select
                            name="user_id"
                            id="adjustment-user"
                            label="Pilih Karyawan"
                            required
                            :options="collect($allBranchEmployees ?? [])->map(fn($emp) => ['value' => $emp->id, 'label' => $emp->name, 'sublabel' => ($emp->username ? '@'.$emp->username.' • ' : '') . ($emp->position?->name ?? 'Staf')])"
                            :asyncUrl="route('lookups.employees', ['branch_id' => $branchId])"
                            placeholder="Pilih Karyawan..."
                            searchPlaceholder="Cari nama karyawan..."
                        />
                    </div>

                    <div>
                        <label for="adj-category" class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1.5">Kategori</label>
                        <select id="adj-category" name="category" class="w-full h-11 px-3.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-900">
                            @foreach(\App\Support\AdjustmentCategory::LABELS as $key => $text)
                                <option value="{{ $key }}" @selected(old('category', 'lainnya') === $key)>{{ $text }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <x-searchable-select
                            name="branch_id"
                            id="adj-branch"
                            label="Cabang tujuan (untuk backup)"
                            :value="old('branch_id')"
                            :options="$branches->filter(fn($b) => $b->id !== $branchId)->map(fn($b) => ['value' => (string)$b->id, 'label' => $b->name, 'sublabel' => $b->code ?? ''])"
                            :asyncUrl="route('lookups.branches')"
                            placeholder="Pilih cabang tujuan (opsional)..."
                            searchPlaceholder="Cari cabang..."
                        />
                    </div>

                    <div>
                        <label for="adj-date" class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1.5">Tanggal kejadian</label>
                        <input id="adj-date" type="date" name="event_date" value="{{ old('event_date') }}" class="w-full h-11 px-3.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-900">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1.5">Jumlah (+ / − Rp)</label>
                        <input type="number" name="amount" required placeholder="Contoh: 150000 atau -50000" class="w-full h-11 px-3.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold tabular-nums text-slate-900 focus:bg-white focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1.5">Alasan Penyesuaian (Min. 10 Karakter)</label>
                        <input name="reason" required minlength="10" placeholder="Contoh: Insentif performa shift malam..." class="w-full h-11 px-3.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-900 focus:bg-white focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600">
                    </div>

                    <div class="sm:col-span-3 pt-1">
                        <button type="submit" class="w-full sm:w-auto px-6 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold uppercase tracking-wider transition-colors shadow-2xs cursor-pointer">
                            Simpan Koreksi Manual
                        </button>
                    </div>
                </form>
            </details>
        </div>
    @endif

    {{-- Tabel Rekapitulasi Gaji Karyawan Full-Width --}}
    <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
        {{-- Toolbar Pencarian Karyawan Payroll --}}
        <x-table-toolbar :action="route('payroll.index')" search-placeholder="Cari nama karyawan...">
            <input type="hidden" name="branch_id" value="{{ $branchId }}">
            <input type="hidden" name="month" value="{{ $month }}">
        </x-table-toolbar>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs sm:text-sm">
                <thead>
                    <tr class="bg-slate-50/80 border-b border-slate-200 text-slate-500 uppercase tracking-wider text-[11px] font-bold">
                        <th class="py-3.5 px-4 sm:px-6">Karyawan</th>
                        <th class="py-3.5 px-4">Gaji Prorata</th>
                        <th class="py-3.5 px-4">Lembur (+)</th>
                        <th class="py-3.5 px-4">Potongan (−)</th>
                        <th class="py-3.5 px-4">Koreksi</th>
                        <th class="py-3.5 px-4">Gaji Bersih (Net)</th>
                        <th class="py-3.5 px-4 sm:px-6 text-right">Tindakan</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($lines as $line)
                        @php
                            $d = $line['detail'];
                            $emp = $line['employee'];
                            $unpaidAndLate = $d['unpaid_deduction'] + $d['late_deduction'];
                        @endphp
                        <tr class="hover:bg-slate-50/60 transition-colors">
                            {{-- Nama Karyawan --}}
                            <td class="py-4 px-4 sm:px-6 whitespace-nowrap">
                                <div class="flex items-center gap-3">
                                    <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-700 font-bold flex items-center justify-center shrink-0 border border-emerald-200/60 text-xs">
                                        {{ strtoupper(substr($emp->name, 0, 2)) }}
                                    </div>
                                    <div>
                                        <a href="{{ route('payroll.slip', ['userId' => $emp->id, 'branch_id' => $branchId, 'month' => $month]) }}" class="font-bold text-slate-900 hover:text-emerald-700 hover:underline block">
                                            {{ $emp->name }}
                                        </a>
                                        <span class="text-[11px] text-slate-400 block">
                                            {{ $emp->position?->name ?? 'Staf' }} &middot; {{ $d['employed_days'] }}/{{ $d['period_days'] ?? $d['calendar_days'] }} Hari
                                        </span>
                                        @if(!empty($d['training']))
                                            <span class="inline-block mt-0.5 px-1.5 py-0.5 rounded text-[10px] font-bold bg-teal-50 text-teal-800 border border-teal-200">Training: Rp{{ number_format($d['training']['allowance'], 0, ',', '.') }} {{ $d['training']['basis'] === 'per_day' ? '/hari masuk' : 'flat' }}</span>
                                        @endif
                                        @if(isset($d['late_penalty_enabled']) && ! $d['late_penalty_enabled'] && ($d['late_units'] ?? 0) > 0)
                                            <span class="block text-[10px] text-slate-400">Denda telat dimatikan untuk cabang ini</span>
                                        @endif
                                        @if(empty($emp->bank_account_number))
                                            <div class="mt-0.5">
                                                <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-rose-50 text-rose-700 border border-rose-200" title="Nomor rekening bank belum diisi di profil karyawan">
                                                    ⚠️ Rekening Belum Diisi
                                                </span>
                                            </div>
                                        @endif
                                        @if(($d['total_shifts'] ?? 0) === 0 && $emp->role === 'employee')
                                            <div class="mt-1">
                                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200" title="Karyawan tidak memiliki jadwal shift atau rekaman kehadiran di bulan ini">
                                                    ⚠️ 0 Shift Terjadwal
                                                </span>
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            </td>

                            {{-- Gaji Prorata --}}
                            <td class="py-4 px-4 whitespace-nowrap font-medium text-slate-700 tabular-nums">
                                <span class="font-bold text-slate-900 block">Rp{{ number_format($d['prorated_base'], 0, ',', '.') }}</span>
                                <span class="text-[11px] text-slate-400">Dasar: Rp{{ number_format($d['monthly_salary'], 0, ',', '.') }}</span>
                            </td>

                            {{-- Lembur (+) --}}
                            <td class="py-4 px-4 whitespace-nowrap tabular-nums">
                                @if($d['overtime_pay'] > 0)
                                    <span class="font-bold text-emerald-700 block">+ Rp{{ number_format($d['overtime_pay'], 0, ',', '.') }}</span>
                                    <span class="text-[11px] text-emerald-600 font-medium block">
                                        {{ $d['overtime_minutes'] }} Menit
                                        @if(($d['overtime_units'] ?? 0) > 0 && ($d['overtime_scheme'] ?? '') === 'fixed_amount')
                                            &middot; {{ $d['overtime_units'] }} Unit
                                        @endif
                                    </span>
                                    @if(($d['overtime_deposit_out'] ?? 0) > 0)
                                        <span class="text-[10px] text-slate-500 block">Deposit: {{ $d['overtime_deposit_out'] }} mnt</span>
                                    @endif
                                @else
                                    <span class="text-slate-400">Rp0</span>
                                @endif
                            </td>

                            {{-- Potongan (−) --}}
                            <td class="py-4 px-4 whitespace-nowrap tabular-nums">
                                @if($unpaidAndLate > 0)
                                    <span class="font-bold text-rose-700 block">− Rp{{ number_format($unpaidAndLate, 0, ',', '.') }}</span>
                                    <span class="text-[11px] text-rose-500">Alfa: {{ count($d['unpaid_dates']) }} hr &middot; Telat: {{ $d['late_units'] }} unit</span>
                                    @if(!empty($d['office_no_record_dates']))
                                        <span class="text-[11px] font-bold text-amber-700 block whitespace-normal max-w-48" title="{{ implode(', ', $d['office_no_record_dates']) }}">Cek: {{ count($d['office_no_record_dates']) }} hari kerja tanpa absen (belum dipotong)</span>
                                    @endif
                                @else
                                    <span class="text-slate-400">Rp0</span>
                                @endif
                            </td>

                            {{-- Koreksi Manual --}}
                            <td class="py-4 px-4 whitespace-nowrap tabular-nums">
                                @if($d['manual_total'] != 0)
                                    <span class="font-bold {{ $d['manual_total'] > 0 ? 'text-emerald-700' : 'text-rose-700' }} block">
                                        {{ $d['manual_total'] > 0 ? '+' : '−' }} Rp{{ number_format(abs($d['manual_total']), 0, ',', '.') }}
                                    </span>
                                @else
                                    <span class="text-slate-400">Rp0</span>
                                @endif
                            </td>

                            {{-- Gaji Bersih (Net Pay) --}}
                            <td class="py-4 px-4 whitespace-nowrap tabular-nums">
                                <span class="text-base font-extrabold text-slate-900 block">
                                    Rp{{ number_format($d['net'], 0, ',', '.') }}
                                </span>
                                @if(($d['cash_advance_total'] ?? 0) > 0)
                                    <span class="text-[11px] text-rose-700 block">Kasbon − Rp{{ number_format($d['cash_advance_total'], 0, ',', '.') }} dari Rp{{ number_format($d['gross_before_advance'], 0, ',', '.') }}</span>
                                @endif
                                @if(($d['net'] ?? 0) < 0)
                                    <span class="text-[11px] font-bold text-rose-700 block whitespace-normal max-w-48">Gaji minus: potongan lebih besar dari gaji. Kurangi kasbon/potongan atau bawa ke periode berikutnya.</span>
                                @endif
                                @if(!empty($d['paid_outside']))
                                    <span class="text-[10px] font-bold text-sky-800 uppercase tracking-wider block">Dibayar di luar sistem</span>
                                    <span class="text-[11px] text-slate-500 block whitespace-normal max-w-48">{{ $d['paid_outside']['reason'] }}@if($d['paid_outside']['amount_paid'] !== null), Rp{{ number_format($d['paid_outside']['amount_paid'], 0, ',', '.') }}@endif</span>
                                @else
                                    <span class="text-[10px] font-bold text-emerald-700 uppercase tracking-wider">
                                        Take Home Pay
                                    </span>
                                @endif
                            </td>

                            {{-- Tindakan Buka Slip Resmi --}}
                            <td class="py-4 px-4 sm:px-6 text-right whitespace-nowrap">
                                <a
                                    href="{{ route('payroll.slip', ['userId' => $emp->id, 'branch_id' => $branchId, 'month' => $month]) }}"
                                    class="px-3 py-1.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 text-xs font-bold border border-emerald-200/80 transition-colors inline-flex items-center gap-1.5 shadow-2xs"
                                    title="Buka lembar slip gaji resmi dan cetak dokumen"
                                >
                                    <svg class="w-3.5 h-3.5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                                    <span>Buka Slip Resmi</span>
                                    <svg class="w-2.5 h-2.5 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" /></svg>
                                </a>
                                @if(!$run || $run->status === 'draft')
                                    <details class="mt-2 text-left">
                                        <summary class="cursor-pointer text-[11px] font-bold text-slate-600 hover:text-slate-900">{{ !empty($d['paid_outside']) ? 'Batalkan tanda bayar luar' : 'Sudah dibayar di luar sistem?' }}</summary>
                                        <form method="post" action="{{ route('payroll.paid-outside') }}" class="mt-2 space-y-1.5 w-56">
                                            @csrf
                                            <input type="hidden" name="user_id" value="{{ $emp->id }}">
                                            <input type="hidden" name="month" value="{{ $month }}">
                                            @if(!empty($d['paid_outside']))
                                                <input type="hidden" name="undo" value="1">
                                                <button type="submit" class="w-full px-2.5 py-1.5 rounded-lg border border-slate-300 bg-white text-[11px] font-bold">Hitung lagi di sistem</button>
                                            @else
                                                <label class="sr-only" for="po-reason-{{ $emp->id }}">Keterangan</label>
                                                <input id="po-reason-{{ $emp->id }}" type="text" name="reason" required minlength="3" maxlength="500" placeholder="Keterangan, misal transfer 25 Nov" class="w-full px-2 py-1.5 border border-slate-300 rounded-lg text-[11px]">
                                                <label class="sr-only" for="po-amount-{{ $emp->id }}">Nominal dibayar</label>
                                                <input id="po-amount-{{ $emp->id }}" type="number" name="amount_paid" min="0" placeholder="Nominal (opsional)" class="w-full px-2 py-1.5 border border-slate-300 rounded-lg text-[11px]">
                                                <button type="submit" class="w-full px-2.5 py-1.5 rounded-lg bg-sky-700 text-white text-[11px] font-bold">Tandai sudah dibayar</button>
                                            @endif
                                        </form>
                                    </details>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="py-10 text-center text-slate-400">
                                <p class="text-xs font-semibold text-slate-500 m-0">Tidak ada data karyawan aktif untuk cabang dan periode bulan ini.</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <x-pagination :paginator="$paginatedEmployees" />
    </div>

    {{-- Glosarium Finansial & Panduan Ramah Pengguna Awam --}}
    <section class="bg-white rounded-2xl border border-slate-200 shadow-xs p-6 space-y-4">
        <div class="flex items-center gap-3 pb-3 border-b border-slate-100">
            <div class="w-8 h-8 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center">
                <svg class="w-4 h-4 text-emerald-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z" />
                </svg>
            </div>
            <div>
                <h2 class="text-base font-bold text-slate-900">Glosarium & Panduan Perhitungan Gaji</h2>
                <p class="text-xs text-slate-500">Penjelasan istilah akuntansi dan rumus remunerasi yang mudah dipahami.</p>
            </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 text-xs">
            <div class="p-3.5 bg-slate-50 rounded-2xl border border-slate-200 space-y-1">
                <strong class="text-slate-900 block font-bold">1. Prorata Gaji Pokok</strong>
                <p class="text-slate-600 m-0 leading-relaxed">
                    Gaji pokok yang disesuaikan secara proporsional jika karyawan baru mulai bekerja di pertengahan bulan kalender.
                </p>
            </div>

            <div class="p-3.5 bg-slate-50 rounded-2xl border border-slate-200 space-y-1">
                <strong class="text-slate-900 block font-bold">2. Hari Unpaid (Mangkir/Alfa)</strong>
                <p class="text-slate-600 m-0 leading-relaxed">
                    Hari saat karyawan tidak hadir dan tidak memiliki izin berbayar resmi, sehingga gajinya dipotong sesuai tarif harian.
                </p>
            </div>

            <div class="p-3.5 bg-slate-50 rounded-2xl border border-slate-200 space-y-1">
                <strong class="text-slate-900 block font-bold">3. Denda Keterlambatan</strong>
                <p class="text-slate-600 m-0 leading-relaxed">
                    Pemotongan per kelipatan menit keterlambatan (unit denda) setelah melewati batas dispensasi waktu toleransi hadir.
                </p>
            </div>

            <div class="p-3.5 bg-slate-50 rounded-2xl border border-slate-200 space-y-1">
                <strong class="text-slate-900 block font-bold">4. Upah Lembur Sah</strong>
                <p class="text-slate-600 m-0 leading-relaxed">
                    Kompensasi resmi untuk kehadiran kerja yang melebihi durasi jam shift dan telah disetujui oleh manajer cabang.
                </p>
            </div>

            <div class="p-3.5 bg-slate-50 rounded-2xl border border-slate-200 space-y-1">
                <strong class="text-slate-900 block font-bold">5. Tarif Satuan Upah</strong>
                <p class="text-slate-600 m-0 leading-relaxed">
                    Tarif harian dihitung dari Gaji Pokok &divide; Hari Kalender. Tarif per jam dihitung dari Tarif Harian &divide; Jam Kerja Harian.
                </p>
            </div>

            <div class="p-3.5 bg-slate-50 rounded-2xl border border-slate-200 space-y-1">
                <strong class="text-slate-900 block font-bold">6. Gaji Bersih (Net Pay)</strong>
                <p class="text-slate-600 m-0 leading-relaxed">
                    Jumlah akhir uang yang diterima karyawan: <strong>(Gaji Prorata + Lembur + Bonus) − (Potongan Unpaid + Denda Telat + Kasbon)</strong>.
                </p>
            </div>
        </div>
    </section>
</div>
@endsection
