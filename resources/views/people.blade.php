@extends('layouts.app')
@section('title', 'Direktori Karyawan')

@section('content')
<div class="space-y-6">
    {{-- Header Administrasi & Aksi Cepat --}}
    <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-4 pb-4 border-b border-slate-200/80">
        <div>
            <div class="inline-flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-emerald-800 bg-emerald-50 px-2.5 py-1 rounded-md mb-2 border border-emerald-200/60">
                <svg class="w-3.5 h-3.5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                <span>Administrasi Organisasi</span>
            </div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">
                Direktori Karyawan
            </h1>
            <p class="text-sm text-slate-500 mt-1">
                Kelola data personel, penugasan cabang, status keaktifan akun, dan kompensasi kerja.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5">
            <a href="{{ route('people.create') }}" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold shadow-xs transition-colors cursor-pointer">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"></path></svg>
                <span>+ Tambah Karyawan Baru</span>
            </a>
            <a href="{{ route('branches.index') }}" class="inline-flex items-center gap-1.5 px-3.5 py-2.5 rounded-xl bg-white hover:bg-slate-50 text-slate-700 text-xs font-bold border border-slate-200 shadow-xs transition-colors">
                <span>Cabang →</span>
            </a>
            <a href="{{ route('positions.index') }}" class="inline-flex items-center gap-1.5 px-3.5 py-2.5 rounded-xl bg-white hover:bg-slate-50 text-slate-700 text-xs font-bold border border-slate-200 shadow-xs transition-colors">
                <span>Jabatan →</span>
            </a>
            <a href="{{ route('import') }}" class="inline-flex items-center gap-2 px-3.5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold border border-slate-200 transition-colors shadow-xs">
                <svg class="w-4 h-4 text-slate-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12"></path></svg>
                <span>Impor Data</span>
            </a>
            @if(\App\Support\Access::admin())
                <form method="POST" action="{{ route('people.sync_time_tracking') }}" class="inline">
                    @csrf
                    <button type="submit" class="inline-flex items-center gap-2 px-3.5 py-2.5 rounded-xl bg-emerald-50 hover:bg-emerald-100 text-emerald-800 text-xs font-bold border border-emerald-200 transition-colors shadow-xs cursor-pointer">
                        <span>Sinkronkan Time Tracking</span>
                    </button>
                </form>
            @endif
        </div>
    </div>

    {{-- Toolbar Filter & Pencarian Karyawan --}}
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-xs p-5 space-y-4">
        <form method="get" action="{{ route('people') }}" class="space-y-4">
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3.5">
                {{-- Pencarian Kata Kunci --}}
                <div class="lg:col-span-2">
                    <label class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">
                        Pencarian Nama / Email / Username
                    </label>
                    <div class="relative">
                        <span class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-slate-400">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                        </span>
                        <input 
                            name="search" 
                            value="{{ request('search') }}" 
                            placeholder="Ketik nama staf, username, atau email..." 
                            class="w-full pl-9 pr-3.5 py-2 bg-slate-50 border border-slate-200 rounded-xl text-slate-900 text-xs font-medium focus:bg-white focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600"
                        >
                    </div>
                </div>

                {{-- Filter Cabang --}}
                <div>
                    <x-searchable-select
                        name="branch_id"
                        id="filter-people-branch"
                        label="Filter Cabang"
                        :options="collect([['value' => '', 'label' => 'Semua Cabang', 'sublabel' => 'Semua Lokasi']])->concat(
                            $branches->map(fn($b) => ['value' => $b->id, 'label' => $b->name, 'sublabel' => $b->code])
                        )"
                        :value="request('branch_id', '')"
                        :asyncUrl="route('lookups.branches')"
                        placeholder="Semua Cabang"
                        searchPlaceholder="Cari cabang..."
                    />
                </div>

                {{-- Filter Jabatan --}}
                <div>
                    <x-searchable-select
                        name="position_id"
                        id="filter-people-position"
                        label="Filter Jabatan"
                        :options="collect([['value' => '', 'label' => 'Semua Jabatan', 'sublabel' => 'Semua Posisi']])->concat(
                            $positions->map(fn($p) => ['value' => $p->id, 'label' => $p->name, 'sublabel' => 'ID #'.$p->id])
                        )"
                        :value="request('position_id', '')"
                        :asyncUrl="route('lookups.positions')"
                        placeholder="Semua Jabatan"
                        searchPlaceholder="Cari jabatan..."
                    />
                </div>

                {{-- Filter Peran & Status --}}
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">
                            Peran
                        </label>
                        <select name="role" class="w-full px-2.5 py-2 bg-slate-50 border border-slate-200 rounded-xl text-slate-900 text-xs font-semibold focus:bg-white focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600">
                            <option value="">Semua</option>
                            <option value="employee" @selected(request('role') === 'employee')>Karyawan</option>
                            <option value="manager" @selected(request('role') === 'manager')>Manager</option>
                            <option value="admin" @selected(request('role') === 'admin')>Admin</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">
                            Status
                        </label>
                        <select name="status" class="w-full px-2.5 py-2 bg-slate-50 border border-slate-200 rounded-xl text-slate-900 text-xs font-semibold focus:bg-white focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600">
                            <option value="">Semua</option>
                            <option value="1" @selected(request('status') === '1')>Aktif</option>
                            <option value="0" @selected(request('status') === '0')>Nonaktif</option>
                        </select>
                    </div>
                </div>
            </div>

            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pt-2 border-t border-slate-100">
                <span class="text-xs text-slate-500 font-medium">
                    Menampilkan <strong>{{ $people->total() }}</strong> total data karyawan
                </span>
                <div class="flex items-center gap-2">
                    @if(request()->hasAny(['search', 'branch_id', 'position_id', 'role', 'status']))
                        <a href="{{ route('people') }}" class="px-3 py-1.5 rounded-lg border border-slate-200 text-slate-600 hover:bg-slate-50 text-xs font-semibold transition-colors">
                            Reset Filter
                        </a>
                    @endif
                    <button type="submit" class="px-4 py-1.5 rounded-lg bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold transition-colors shadow-2xs cursor-pointer">
                        Terapkan Filter
                    </button>
                </div>
            </div>

            {{-- Active Filter Chips --}}
            @if(request()->filled('search') || request()->filled('branch_id') || request()->filled('position_id') || request()->filled('role') || request()->filled('status'))
                <div class="flex flex-wrap items-center gap-1.5 pt-2 border-t border-slate-100 text-xs">
                    <span class="text-slate-500 font-semibold mr-1">Filter Aktif:</span>

                    @if(request()->filled('search'))
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-emerald-50 text-emerald-800 border border-emerald-200/60 font-medium">
                            <span>Pencarian: "<strong>{{ request('search') }}</strong>"</span>
                            <a href="{{ route('people', request()->except('search', 'page')) }}" class="hover:text-emerald-950 p-0.5 inline-flex items-center" title="Hapus filter pencarian">✕</a>
                        </span>
                    @endif

                    @if(request()->filled('branch_id'))
                        @php
                            $activeBranch = $branches->firstWhere('id', request('branch_id'));
                        @endphp
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-sky-50 text-sky-800 border border-sky-200/60 font-medium">
                            <span>Cabang: <strong>{{ $activeBranch?->name ?? 'ID #'.request('branch_id') }}</strong></span>
                            <a href="{{ route('people', request()->except('branch_id', 'page')) }}" class="hover:text-sky-950 p-0.5 inline-flex items-center" title="Hapus filter cabang">✕</a>
                        </span>
                    @endif

                    @if(request()->filled('position_id'))
                        @php
                            $activePos = $positions->firstWhere('id', request('position_id'));
                        @endphp
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-amber-50 text-amber-800 border border-amber-200/60 font-medium">
                            <span>Jabatan: <strong>{{ $activePos?->name ?? 'ID #'.request('position_id') }}</strong></span>
                            <a href="{{ route('people', request()->except('position_id', 'page')) }}" class="hover:text-amber-950 p-0.5 inline-flex items-center" title="Hapus filter jabatan">✕</a>
                        </span>
                    @endif

                    @if(request()->filled('role'))
                        @php
                            $roleNames = ['employee' => 'Karyawan', 'manager' => 'Manager', 'admin' => 'Super Admin'];
                        @endphp
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-purple-50 text-purple-800 border border-purple-200/60 font-medium">
                            <span>Peran: <strong>{{ $roleNames[request('role')] ?? request('role') }}</strong></span>
                            <a href="{{ route('people', request()->except('role', 'page')) }}" class="hover:text-purple-950 p-0.5 inline-flex items-center" title="Hapus filter peran">✕</a>
                        </span>
                    @endif

                    @if(request()->filled('status'))
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-100 text-slate-800 border border-slate-200 font-medium">
                            <span>Status: <strong>{{ request('status') === '1' ? 'Aktif' : 'Nonaktif' }}</strong></span>
                            <a href="{{ route('people', request()->except('status', 'page')) }}" class="hover:text-slate-950 p-0.5 inline-flex items-center" title="Hapus filter status">✕</a>
                        </span>
                    @endif

                    <a href="{{ route('people') }}" class="text-xs text-rose-600 hover:text-rose-800 hover:underline font-bold ml-1">
                        Hapus Semua
                    </a>
                </div>
            @endif
        </form>
    </div>

    {{-- Tabel Direktori Karyawan --}}
    <section class="bg-white rounded-2xl border border-slate-200/80 shadow-xs overflow-hidden space-y-0">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="border-b border-slate-100 bg-slate-50/70 text-slate-500 text-[11px] uppercase tracking-wider font-bold">
                        <th class="py-3 px-4 w-10 text-center">
                            <input type="checkbox" id="select-all-people" class="rounded border-slate-300 text-emerald-600 focus:ring-emerald-500 cursor-pointer w-4 h-4" title="Pilih Semua Karyawan">
                        </th>
                        <th class="py-3 px-4">Nama Karyawan</th>
                        <th class="py-3 px-4">Cabang & Posisi</th>
                        <th class="py-3 px-4">Peran Akun</th>
                        <th class="py-3 px-4">Gaji Pokok</th>
                        <th class="py-3 px-4">Status</th>
                        <th class="py-3 px-4 text-right">Tindakan</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($people as $p)
                        <tr class="hover:bg-slate-50/70 transition-colors">
                            {{-- Checkbox Seleksi Massal --}}
                            <td class="py-3.5 px-4 text-center">
                                @if($p->id !== auth()->id())
                                    <input type="checkbox" name="user_ids[]" value="{{ $p->id }}" form="bulk-people-form" class="person-checkbox rounded border-slate-300 text-emerald-600 focus:ring-emerald-500 cursor-pointer w-4 h-4" data-person-name="{{ $p->name }}">
                                @else
                                    <span class="inline-block text-slate-300 text-xs font-bold" title="Akun Anda Sendiri">-</span>
                                @endif
                            </td>

                            {{-- Nama Karyawan & Avatar --}}
                            <td class="py-3.5 px-4">
                                <div class="flex items-center gap-3">
                                    <div class="w-9 h-9 rounded-xl bg-emerald-100 text-emerald-800 font-bold text-xs flex items-center justify-center uppercase shrink-0 border border-emerald-200/60">
                                        {{ Str::substr($p->name, 0, 2) }}
                                    </div>
                                    <div>
                                        <a href="{{ route('people.show', $p->id) }}" class="font-bold text-slate-900 hover:text-emerald-700 transition-colors block text-xs sm:text-sm">
                                            {{ $p->name }}
                                        </a>
                                        <div class="flex items-center gap-1.5 flex-wrap">
                                            <span class="text-[11px] text-slate-400">{{ $p->email }}</span>
                                            @if($p->username)
                                                <span class="inline-flex items-center font-mono text-[10px] text-emerald-800 bg-emerald-50 px-1.5 py-0.5 rounded border border-emerald-200/80 font-bold" title="Username Login: {{ $p->username }}">
                                                    &#64;{{ $p->username }}
                                                </span>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            </td>

                            {{-- Cabang & Posisi --}}
                            <td class="py-3.5 px-4">
                                <span class="font-semibold text-slate-800 block text-xs">
                                    {{ $p->branch?->name ?? 'Semua Cabang / Pusat' }}
                                </span>
                                <span class="text-[11px] text-slate-400 block">
                                    {{ $p->position?->name ?? 'Staf' }}
                                    @if(! $p->tracksPc())
                                        <span class="inline-flex items-center ml-1 px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 border border-slate-200 text-[9px] font-bold">Non-PC</span>
                                    @endif
                                </span>
                            </td>

                            {{-- Peran Akun --}}
                            <td class="py-3.5 px-4">
                                @php
                                    $roleBadge = [
                                        'admin' => ['label' => 'Super Admin', 'class' => 'bg-purple-50 text-purple-700 border-purple-200'],
                                        'manager' => ['label' => 'Manager', 'class' => 'bg-sky-50 text-sky-700 border-sky-200'],
                                        'employee' => ['label' => 'Karyawan', 'class' => 'bg-slate-100 text-slate-700 border-slate-200'],
                                    ][$p->role] ?? ['label' => $p->role, 'class' => 'bg-slate-100 text-slate-700 border-slate-200'];
                                @endphp
                                <div class="flex flex-col items-start gap-1">
                                    <span class="px-2.5 py-0.5 rounded-md text-[10px] font-bold border {{ $roleBadge['class'] }}">
                                        {{ $roleBadge['label'] }}
                                    </span>
                                    @if($p->isOfficeSchedule())
                                        <span class="px-1.5 py-0.5 rounded text-[9px] font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200" title="Jadwal Jam Kantor Reguler (Senin–Jumat 09:00–18:00 WIB)">
                                            Jam Kantor
                                        </span>
                                    @elseif($p->isFlexibleSchedule())
                                        <span class="px-1.5 py-0.5 rounded text-[9px] font-semibold bg-teal-50 text-teal-700 border border-teal-200" title="Skema Jam Bebas / Penugasan Khusus (Presensi Dinamis)">
                                            Jam Bebas
                                        </span>
                                    @endif
                                </div>
                            </td>

                            {{-- Gaji Pokok --}}
                            <td class="py-3.5 px-4 font-mono font-bold text-xs text-slate-800 tabular-nums">
                                Rp {{ number_format($p->base_salary, 0, ',', '.') }}
                            </td>

                            {{-- Status Keaktifan --}}
                            <td class="py-3.5 px-4">
                                <div class="flex flex-col items-start gap-1">
                                    @if($p->active)
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                                            Aktif
                                        </span>
                                    @else
                                        <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-slate-100 text-slate-600 border border-slate-200">
                                            <span class="w-1.5 h-1.5 rounded-full bg-slate-400"></span>
                                            Nonaktif
                                        </span>
                                    @endif
                                    @if(\App\Support\LoginRateLimiter::isRateLimited($p))
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-50 text-rose-700 border border-rose-200" title="Akun sedang terkena batas percobaan login">
                                            <span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span>
                                            Rate Limit Terkunci
                                        </span>
                                    @endif
                                </div>
                            </td>

                            {{-- Tombol Tindakan Mandiri --}}
                            <td class="py-3.5 px-4 text-right">
                                <div class="inline-flex items-center gap-1.5 justify-end">
                                    <a href="{{ route('people.show', $p->id) }}" class="px-2.5 py-1.5 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 text-xs font-bold transition-colors border border-emerald-200/60" title="Buka Profil Lengkap">
                                        Lihat Profil
                                    </a>

                                    <a href="{{ route('people.edit', $p->id) }}" class="px-2.5 py-1.5 rounded-lg bg-white hover:bg-slate-100 text-slate-700 text-xs font-bold transition-colors border border-slate-200" title="Ubah Data">
                                        Ubah
                                    </a>

                                    @if($p->id !== auth()->id())
                                        <button 
                                            type="button" 
                                            data-confirm="Username akun karyawan '{{ $p->name }}' akan di-generate/direset menggunakan format baku 'namakaryawan_cabang'. Karyawan dapat langsung login menggunakan username ini."
                                            data-confirm-title="Generate Username {{ $p->name }}?"
                                            data-confirm-variant="primary"
                                            data-confirm-btn="Ya, Generate Username"
                                            data-confirm-action="{{ route('people.generate_username', $p->id) }}"
                                            class="p-1.5 rounded-lg hover:bg-sky-50 text-slate-400 hover:text-sky-600 transition-colors cursor-pointer"
                                            title="Generate / Reset Username (namakaryawan_cabang)"
                                        >
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 12a4 4 0 10-8 0 4 4 0 008 0zm0 0v1.5a2.5 2.5 0 005 0V12a9 9 0 10-9 9m4.5-1.206a8.959 8.959 0 01-4.5 1.207"></path></svg>
                                        </button>

                                        <button 
                                            type="button" 
                                            data-confirm="Password akun karyawan '{{ $p->name }}' akan direset menjadi default '12345678'. Karyawan wajib mengganti kata sandi saat pertama kali login."
                                            data-confirm-title="Reset Password {{ $p->name }}?"
                                            data-confirm-variant="warning"
                                            data-confirm-btn="Ya, Reset ke 12345678"
                                            data-confirm-action="{{ route('people.reset_password', $p->id) }}"
                                            class="p-1.5 rounded-lg hover:bg-amber-50 text-slate-400 hover:text-amber-600 transition-colors cursor-pointer"
                                            title="Reset Password ke 12345678 (Wajib ganti pasca-login)"
                                        >
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"></path></svg>
                                        </button>

                                        <button 
                                            type="button" 
                                            data-confirm="Batas percobaan login (rate limit) akun '{{ $p->name }}' akan dibuka kembali sehingga karyawan dapat langsung mencoba login lagi."
                                            data-confirm-title="Reset Rate Limit {{ $p->name }}?"
                                            data-confirm-variant="primary"
                                            data-confirm-btn="Ya, Reset Rate Limit"
                                            data-confirm-action="{{ route('people.reset_rate_limit', $p->id) }}"
                                            class="p-1.5 rounded-lg hover:bg-teal-50 text-slate-400 hover:text-teal-700 transition-colors cursor-pointer"
                                            title="Reset Rate Limit Login"
                                        >
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 11V7a4 4 0 118 0m-4 8v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2z"></path></svg>
                                        </button>

                                        <button 
                                            type="button" 
                                            data-confirm="Apakah Anda yakin ingin {{ $p->active ? 'menonaktifkan' : 'mengaktifkan kembali' }} akun {{ $p->name }}?"
                                            data-confirm-title="{{ $p->active ? 'Nonaktifkan Akun?' : 'Aktifkan Akun?' }}"
                                            data-confirm-variant="{{ $p->active ? 'warning' : 'primary' }}"
                                            data-confirm-btn="{{ $p->active ? 'Ya, Nonaktifkan' : 'Ya, Aktifkan' }}"
                                            data-confirm-action="{{ route('people.toggle_status', $p->id) }}"
                                            class="p-1.5 rounded-lg hover:bg-slate-100 {{ $p->active ? 'text-amber-600 hover:text-amber-700' : 'text-emerald-600 hover:text-emerald-700' }} transition-colors cursor-pointer"
                                            title="{{ $p->active ? 'Nonaktifkan Akun' : 'Aktifkan Akun' }}"
                                        >
                                            @if($p->active)
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636"></path></svg>
                                            @else
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                            @endif
                                        </button>

                                        <button 
                                            type="button" 
                                            data-confirm="{{ $p->active ? "Akun karyawan '{$p->name}' yang dihapus akan dinonaktifkan secara aman jika memiliki riwayat absensi atau dihapus permanen jika belum ada data transaksi." : "PERHATIAN: Karyawan '{$p->name}' berstatus non-aktif. Menghapus data akan MENGHAPUS TOTAL akun beserta seluruh riwayat absensi, shift, izin, dan slip payroll secara permanen dan tidak dapat dikembalikan." }}"
                                            data-confirm-title="{{ $p->active ? "Hapus Karyawan {$p->name}?" : "Hapus Total Karyawan {$p->name}?" }}"
                                            data-confirm-variant="danger"
                                            data-confirm-btn="{{ $p->active ? 'Ya, Hapus Data' : 'Ya, Hapus Total' }}"
                                            data-confirm-action="{{ route('people.destroy', $p->id) }}"
                                            class="p-1.5 rounded-lg hover:bg-rose-50 text-slate-400 hover:text-rose-600 transition-colors cursor-pointer"
                                            title="{{ $p->active ? 'Hapus Karyawan' : 'Hapus Total Permanen' }}"
                                        >
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="py-12 text-center text-slate-400 text-xs">
                                <svg class="w-10 h-10 text-slate-300 mx-auto mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                                <p class="font-semibold text-slate-600 text-sm m-0">Tidak ada data karyawan yang cocok dengan kriteria pencarian.</p>
                                
                                @if(request()->filled('search') && request()->filled('branch_id'))
                                    <p class="text-slate-500 mt-1.5 max-w-md mx-auto">
                                        Pencarian "<strong>{{ request('search') }}</strong>" dibatasi pada cabang terpilih. Karyawan yang Anda cari mungkin berada di cabang lain.
                                    </p>
                                    <div class="mt-4 flex flex-wrap items-center justify-center gap-2">
                                        <a href="{{ route('people', request()->except('branch_id', 'page')) }}" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition-colors shadow-2xs">
                                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                                            Cari "{{ request('search') }}" di Semua Cabang
                                        </a>
                                        <a href="{{ route('people') }}" class="inline-flex items-center px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-xs font-bold transition-colors">
                                            Reset Semua Filter
                                        </a>
                                    </div>
                                @elseif(request()->hasAny(['search', 'branch_id', 'position_id', 'role', 'status']))
                                    <p class="text-slate-400 mt-1">Coba periksa ejaan kata kunci atau hapus filter untuk melihat semua data.</p>
                                    <div class="mt-3">
                                        <a href="{{ route('people') }}" class="inline-flex items-center px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-xs font-bold transition-colors">
                                            Reset Semua Filter
                                        </a>
                                    </div>
                                @else
                                    <p class="text-slate-400 mt-1">Belum ada data karyawan terdaftar di sistem.</p>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Pagination --}}
        @if($people->hasPages())
            <div class="p-4 border-t border-slate-100 bg-slate-50/50">
                {{ $people->links() }}
            </div>
        @endif
    </section>

    {{-- Form Bulk Actions (HTML5 Associated) --}}
    <form id="bulk-people-form" method="POST" action="{{ route('people.bulk_reset_password') }}">
        @csrf
        {{-- Floating Bulk Action Bar --}}
        <div id="bulk-action-bar" class="fixed bottom-6 left-1/2 -translate-x-1/2 z-40 transition-all duration-300 transform translate-y-28 opacity-0 pointer-events-none w-[94%] max-w-3xl">
            <div class="bg-slate-900 text-white px-5 py-3.5 rounded-2xl shadow-2xl border border-slate-700/80 flex flex-wrap items-center justify-between gap-4 backdrop-blur-md">
                <div class="flex items-center gap-3">
                    <span class="w-7 h-7 rounded-lg bg-emerald-500/20 text-emerald-400 flex items-center justify-center font-bold text-xs border border-emerald-500/30">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                    </span>
                    <div>
                        <span class="text-xs font-bold text-white block">
                            <span id="bulk-selected-count">0</span> Karyawan Terpilih
                        </span>
                        <span class="text-[11px] text-slate-400 block">Aksi massal akun & kredensial</span>
                    </div>
                </div>

                <div class="flex items-center gap-2 flex-wrap">
                    <button 
                        type="button" 
                        id="btn-cancel-bulk"
                        class="px-3 py-1.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-300 text-xs font-semibold transition-colors cursor-pointer"
                    >
                        Batal
                    </button>

                    <button 
                        type="button" 
                        id="btn-trigger-bulk-generate-username"
                        formaction="{{ route('people.bulk_generate_username') }}"
                        data-confirm="Username untuk karyawan terpilih akan di-generate/direset serentak menggunakan format baku 'namakaryawan_cabang'."
                        data-confirm-title="Generate Username Karyawan Terpilih?"
                        data-confirm-variant="primary"
                        data-confirm-btn="Ya, Generate Semua Username"
                        class="px-3.5 py-2 rounded-xl bg-sky-500 hover:bg-sky-600 text-slate-950 text-xs font-bold transition-colors cursor-pointer shadow-xs inline-flex items-center gap-1.5 shrink-0"
                        title="Generate / Reset Username (namakaryawan_cabang)"
                    >
                        <svg class="w-4 h-4 text-slate-950" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 12a4 4 0 10-8 0 4 4 0 008 0zm0 0v1.5a2.5 2.5 0 005 0V12a9 9 0 10-9 9m4.5-1.206a8.959 8.959 0 01-4.5 1.207"></path></svg>
                        <span>Generate Username</span>
                    </button>

                    <button 
                        type="button" 
                        id="btn-trigger-bulk-reset"
                        formaction="{{ route('people.bulk_reset_password') }}"
                        data-confirm="Password untuk karyawan terpilih akan direset serentak menjadi default '12345678'. Karyawan wajib mengganti kata sandi saat pertama kali login."
                        data-confirm-title="Reset Password Karyawan Terpilih?"
                        data-confirm-variant="warning"
                        data-confirm-btn="Ya, Reset Semua ke 12345678"
                        class="px-3.5 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-slate-950 text-xs font-bold transition-colors cursor-pointer shadow-xs inline-flex items-center gap-1.5 shrink-0"
                        title="Reset Password ke default 12345678"
                    >
                        <svg class="w-4 h-4 text-slate-950" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"></path></svg>
                        <span>Reset Password</span>
                    </button>

                    <button 
                        type="button" 
                        id="btn-trigger-bulk-reset-rate-limit"
                        formaction="{{ route('people.bulk_reset_rate_limit') }}"
                        data-confirm="Batas percobaan login (rate limit) untuk karyawan terpilih akan dibuka kembali."
                        data-confirm-title="Reset Rate Limit Karyawan Terpilih?"
                        data-confirm-variant="primary"
                        data-confirm-btn="Ya, Reset Rate Limit"
                        class="px-3.5 py-2 rounded-xl bg-emerald-500 hover:bg-emerald-600 text-slate-950 text-xs font-bold transition-colors cursor-pointer shadow-xs inline-flex items-center gap-1.5 shrink-0"
                        title="Reset Rate Limit Login"
                    >
                        <svg class="w-4 h-4 text-slate-950" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 11V7a4 4 0 118 0m-4 8v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2z"></path></svg>
                        <span>Reset Rate Limit</span>
                    </button>
                </div>
            </div>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
document.addEventListener('DOMContentLoaded', function() {
    const selectAll = document.getElementById('select-all-people');
    const checkboxes = document.querySelectorAll('.person-checkbox');
    const bulkBar = document.getElementById('bulk-action-bar');
    const countEl = document.getElementById('bulk-selected-count');
    const cancelBtn = document.getElementById('btn-cancel-bulk');
    const triggerBulkResetBtn = document.getElementById('btn-trigger-bulk-reset');
    const triggerBulkResetRateLimitBtn = document.getElementById('btn-trigger-bulk-reset-rate-limit');
    const triggerBulkUsernameBtn = document.getElementById('btn-trigger-bulk-generate-username');
    const bulkForm = document.getElementById('bulk-people-form');

    function updateBulkState() {
        const checked = document.querySelectorAll('.person-checkbox:checked');
        const count = checked.length;
        if (countEl) countEl.textContent = count;

        if (count > 0) {
            bulkBar.classList.remove('translate-y-28', 'opacity-0', 'pointer-events-none');
            bulkBar.classList.add('translate-y-0', 'opacity-100', 'pointer-events-auto');
            if (triggerBulkResetBtn) {
                triggerBulkResetBtn.dataset.confirmTitle = `Reset Password ${count} Karyawan?`;
                triggerBulkResetBtn.dataset.confirm = `Password untuk ${count} karyawan terpilih akan direset serentak menjadi default '12345678'. Karyawan wajib mengganti kata sandi saat pertama kali login.`;
            }
            if (triggerBulkResetRateLimitBtn) {
                triggerBulkResetRateLimitBtn.dataset.confirmTitle = `Reset Rate Limit ${count} Karyawan?`;
                triggerBulkResetRateLimitBtn.dataset.confirm = `Batas percobaan login (rate limit) untuk ${count} karyawan terpilih akan dibuka kembali.`;
            }
            if (triggerBulkUsernameBtn) {
                triggerBulkUsernameBtn.dataset.confirmTitle = `Generate Username ${count} Karyawan?`;
                triggerBulkUsernameBtn.dataset.confirm = `Username untuk ${count} karyawan terpilih akan di-generate/direset serentak menggunakan format baku 'namakaryawan_cabang'.`;
            }
        } else {
            bulkBar.classList.add('translate-y-28', 'opacity-0', 'pointer-events-none');
            bulkBar.classList.remove('translate-y-0', 'opacity-100', 'pointer-events-auto');
        }

        if (selectAll) {
            selectAll.checked = checkboxes.length > 0 && checked.length === checkboxes.length;
            selectAll.indeterminate = count > 0 && count < checkboxes.length;
        }
    }

    if (selectAll) {
        selectAll.addEventListener('change', function() {
            checkboxes.forEach(cb => cb.checked = selectAll.checked);
            updateBulkState();
        });
    }

    checkboxes.forEach(cb => {
        cb.addEventListener('change', updateBulkState);
    });

    if (cancelBtn) {
        cancelBtn.addEventListener('click', function() {
            checkboxes.forEach(cb => cb.checked = false);
            if (selectAll) {
                selectAll.checked = false;
                selectAll.indeterminate = false;
            }
            updateBulkState();
        });
    }

    if (triggerBulkUsernameBtn && bulkForm) {
        triggerBulkUsernameBtn.addEventListener('click', function() {
            bulkForm.action = "{{ route('people.bulk_generate_username') }}";
        });
    }

    if (triggerBulkResetBtn && bulkForm) {
        triggerBulkResetBtn.addEventListener('click', function() {
            bulkForm.action = "{{ route('people.bulk_reset_password') }}";
        });
    }

    if (triggerBulkResetRateLimitBtn && bulkForm) {
        triggerBulkResetRateLimitBtn.addEventListener('click', function() {
            bulkForm.action = "{{ route('people.bulk_reset_rate_limit') }}";
        });
    }
});
</script>
@endpush
