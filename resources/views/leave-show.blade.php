@extends('layouts.app')
@section('title', 'Detail Pengajuan Izin: ' . ($leave->employee_name ?? 'Karyawan'))

@section('content')
<div class="max-w-5xl mx-auto space-y-6">
    {{-- Breadcrumb Navigasi --}}
    <nav class="flex items-center gap-2 text-xs font-semibold text-slate-500">
        <a href="{{ route('home') }}" class="hover:text-emerald-700 transition-colors">Beranda</a>
        <span>/</span>
        <a href="{{ route('leave') }}" class="hover:text-emerald-700 transition-colors">Izin & Sakit</a>
        <span>/</span>
        <span class="text-slate-900 font-bold">#LVR-{{ str_pad($leave->id, 5, '0', STR_PAD_LEFT) }}</span>
    </nav>

    @php
        $statusBadge = [
            'pending' => ['label' => 'Menunggu Persetujuan', 'class' => 'bg-amber-50 text-amber-800 border-amber-200'],
            'approved' => ['label' => 'Disetujui Sepenuhnya', 'class' => 'bg-emerald-50 text-emerald-800 border-emerald-200'],
            'partial' => ['label' => 'Disetujui Sebagian', 'class' => 'bg-sky-50 text-sky-800 border-sky-200'],
            'rejected' => ['label' => 'Permohonan Ditolak', 'class' => 'bg-rose-50 text-rose-800 border-rose-200']
        ][$leave->status] ?? ['label' => $leave->status, 'class' => 'bg-slate-100 text-slate-600 border-slate-200'];

        $durationDays = \Carbon\Carbon::parse($leave->start_date)->diffInDays(\Carbon\Carbon::parse($leave->end_date)) + 1;

        $canCancel = ($leave->status === 'pending' && (
            auth()->user()->role === 'admin' ||
            (auth()->user()->role === 'manager' && $leave->user?->branch_id === auth()->user()->branch_id) ||
            $leave->user_id === auth()->id()
        ));

        $canReview = (in_array(auth()->user()->role, ['admin', 'manager']) && $leave->status === 'pending' && $leave->created_by !== auth()->id());
    @endphp

    {{-- Header Dossier & Tombol Aksi --}}
    <div class="bg-white rounded-2xl border border-slate-200 shadow-xs p-6 sm:p-7">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-6 pb-6 border-b border-slate-100">
            <div class="flex items-start sm:items-center gap-4">
                <div class="w-16 h-16 rounded-2xl bg-emerald-50 text-emerald-800 font-extrabold text-xl flex items-center justify-center border border-emerald-200/60 shadow-2xs shrink-0">
                    {{ strtoupper(substr($leave->employee_name ?? 'LV', 0, 2)) }}
                </div>
                <div>
                    <div class="flex flex-wrap items-center gap-2 mb-1.5">
                        <span class="px-2.5 py-0.5 rounded-md bg-slate-100 text-slate-700 font-bold text-xs font-mono">
                            #LVR-{{ str_pad($leave->id, 5, '0', STR_PAD_LEFT) }}
                        </span>
                        <span class="px-2.5 py-0.5 rounded-md border font-bold text-xs inline-flex items-center gap-1 {{ $statusBadge['class'] }}">
                            <span>{{ $statusBadge['label'] }}</span>
                        </span>
                        @php
                            $typeBadge = match($leave->type) {
                                'sick' => ['label' => $leave->certificate_path ? 'Sakit (dengan surat)' : 'Sakit (tanpa surat)', 'class' => 'bg-purple-50 text-purple-700 border-purple-200'],
                                'izin' => ['label' => 'Izin', 'class' => 'bg-teal-50 text-teal-800 border-teal-200'],
                                'unpaid_leave' => ['label' => 'Cuti Tidak Berbayar (Unpaid)', 'class' => 'bg-slate-100 text-slate-700 border-slate-300'],
                                'day_off' => ['label' => 'Hari Libur (Day Off)', 'class' => 'bg-amber-50 text-amber-800 border-amber-200'],
                                'leave_exchange' => ['label' => 'Pergantian Cuti', 'class' => 'bg-sky-50 text-sky-700 border-sky-200'],
                                default => ['label' => 'Cuti Tahunan', 'class' => 'bg-blue-50 text-blue-700 border-blue-200'],
                            };
                        @endphp
                        <span class="px-2.5 py-0.5 rounded-md text-xs font-bold border {{ $typeBadge['class'] }}">
                            {{ $typeBadge['label'] }}
                        </span>
                    </div>

                    <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">
                        {{ $leave->employee_name }}
                    </h1>
                    <p class="text-xs text-slate-500 mt-1 flex flex-wrap items-center gap-2">
                        <span>Jabatan: <strong class="text-slate-700">{{ $leave->user?->position?->name ?? 'Staf' }}</strong></span>
                        <span>&middot;</span>
                        <span>Cabang: <strong class="text-slate-700">{{ $leave->user?->branch?->name ?? 'Cabang —' }}</strong></span>
                        @if($leave->user)
                            <span>&middot;</span>
                            <a href="{{ route('people.show', $leave->user_id) }}" class="text-emerald-700 hover:underline font-semibold inline-flex items-center gap-1">
                                <span>Lihat Berkas Karyawan</span>
                                <svg class="w-3 h-3 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" /></svg>
                            </a>
                        @endif
                    </p>
                    @if($leave->originalLeave)
                        <div class="mt-2.5 p-3 rounded-xl bg-sky-50 border border-sky-200/80 text-xs flex items-center gap-2">
                            <span class="w-5 h-5 rounded-md bg-sky-100 text-sky-700 flex items-center justify-center shrink-0">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"></path></svg>
                            </span>
                            <span class="text-sky-900 font-medium">
                                <strong>Pergantian Cuti:</strong> Menggeser permohonan awal <strong class="font-mono">#LVR-{{ str_pad($leave->originalLeave->id, 5, '0', STR_PAD_LEFT) }}</strong> ({{ $leave->originalLeave->start_date ? $leave->originalLeave->start_date->translatedFormat('d M Y') : '' }} s.d. {{ $leave->originalLeave->end_date ? $leave->originalLeave->end_date->translatedFormat('d M Y') : '' }})
                            </span>
                        </div>
                    @endif
                </div>
            </div>

            {{-- Tombol Aksi Mandiri --}}
            <div class="flex flex-wrap items-center gap-2.5">
                <a
                    href="{{ route('leave') }}"
                    class="px-4 py-2.5 rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 text-xs font-bold uppercase tracking-wider transition-colors inline-flex items-center gap-1.5"
                >
                    <svg class="w-4 h-4 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path>
                    </svg>
                    <span>Daftar Pengajuan</span>
                </a>

                @if($canCancel)
                    <button
                        type="button"
                        data-confirm="Apakah Anda yakin ingin membatalkan pengajuan ini? Tindakan ini akan menghapus berkas dan permohonan."
                        data-confirm-title="Batalkan Pengajuan"
                        data-confirm-variant="danger"
                        data-confirm-btn="Ya, Batalkan Pengajuan"
                        data-confirm-action="{{ route('leave.destroy', $leave->id) }}"
                        class="px-4 py-2.5 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 text-xs font-bold uppercase tracking-wider transition-colors inline-flex items-center gap-1.5 cursor-pointer"
                    >
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                        </svg>
                        <span>Batalkan Pengajuan</span>
                    </button>
                @endif
            </div>
        </div>

        @if(in_array($leave->type, ['leave', 'leave_exchange'], true))
            <div class="mt-4 p-4 rounded-2xl bg-blue-50/70 border border-blue-100 text-xs text-slate-700" role="note">
                <strong class="block text-slate-900 mb-1">Saldo cuti tahunan {{ $balance['year'] }}</strong>
                Kuota {{ $balance['quota'] }} hari &middot; terpakai sebelum pengajuan ini {{ $balance['used_before'] }} hari
                (sisa {{ $balance['remaining_before'] }}) &middot; pengajuan ini {{ $balance['this_request'] }} hari &middot;
                <strong>sisa sesudahnya {{ $balance['remaining_after'] }} hari</strong>.
            </div>
        @endif

        {{-- Kartu Metrik Ringkas --}}
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 pt-6">
            <div class="p-4 rounded-2xl bg-slate-50/80 border border-slate-100">
                <span class="text-slate-500 font-bold uppercase text-[10px] tracking-wider block">Rentang Periode</span>
                <span class="text-base font-black text-slate-900 block mt-1">
                    {{ \Carbon\Carbon::parse($leave->start_date)->translatedFormat('d M Y') }} – {{ \Carbon\Carbon::parse($leave->end_date)->translatedFormat('d M Y') }}
                </span>
                <span class="text-[11px] text-slate-500 font-medium block">Total Durasi: {{ $durationDays }} Hari</span>
            </div>

            <div class="p-4 rounded-2xl bg-slate-50/80 border border-slate-100">
                <span class="text-slate-500 font-bold uppercase text-[10px] tracking-wider block">Lampiran Surat Dokter</span>
                <span class="text-base font-bold block mt-1 {{ $leave->certificate_path ? 'text-emerald-700' : 'text-slate-500' }}">
                    {{ $leave->certificate_path ? 'Dokumen Terlampir' : 'Tidak Ada Lampiran' }}
                </span>
                <span class="text-[11px] text-slate-500 font-medium block">
                    {{ $leave->certificate_name ?: 'Bukan kategori sakit atau nihil' }}
                </span>
            </div>

            <div class="p-4 rounded-2xl bg-slate-50/80 border border-slate-100">
                <span class="text-slate-500 font-bold uppercase text-[10px] tracking-wider block">Waktu Pengajuan</span>
                <span class="text-base font-bold text-slate-800 block mt-1">
                    {{ $leave->created_at ? $leave->created_at->translatedFormat('d F Y, H:i') : '—' }}
                </span>
                <span class="text-[11px] text-slate-500 font-medium block">WIB (Asia/Jakarta)</span>
            </div>
        </div>
    </div>

    {{-- Detail Alasan & Matriks Keputusan Harian --}}
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
        {{-- Sisi Kiri (5 Cols): Alasan & Viewer Berkas --}}
        <div class="lg:col-span-5 space-y-6">
            {{-- Alasan Pengajuan --}}
            <div class="bg-white rounded-2xl border border-slate-200 shadow-xs p-6 space-y-3">
                <div class="flex items-center gap-2.5 pb-2 border-b border-slate-100">
                    <span class="w-7 h-7 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center">
                        <svg class="w-4 h-4 text-emerald-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                        </svg>
                    </span>
                    <h2 class="text-sm font-bold text-slate-900">Alasan Permohonan</h2>
                </div>
                <p class="text-xs text-slate-700 leading-relaxed m-0 bg-slate-50 p-4 rounded-2xl border border-slate-100">
                    {{ $leave->reason }}
                </p>
            </div>

            {{-- Dokumen Surat Keterangan Dokter --}}
            <div class="bg-white rounded-2xl border border-slate-200 shadow-xs p-6 space-y-3">
                <div class="flex items-center justify-between pb-2 border-b border-slate-100">
                    <div class="flex items-center gap-2.5">
                        <span class="w-7 h-7 rounded-lg bg-purple-50 text-purple-700 flex items-center justify-center">
                            <svg class="w-4 h-4 text-purple-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                            </svg>
                        </span>
                        <h2 class="text-sm font-bold text-slate-900">Berkas Surat Dokter</h2>
                    </div>
                </div>

                @if($leave->certificate_path)
                    @php
                        $hasPhysicalCert = \Illuminate\Support\Facades\Storage::disk('local')->exists($leave->certificate_path);
                        $extension = strtolower(pathinfo($leave->certificate_path, PATHINFO_EXTENSION));
                        $isImage = in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true);
                        $isPdf = $extension === 'pdf';
                        $previewUrl = route('leave.certificate', [$leave->id, 'inline' => 1]);
                        $downloadUrl = route('leave.certificate', $leave->id);
                    @endphp
                    @if($hasPhysicalCert)
                        <div class="p-4 rounded-2xl bg-purple-50/50 border border-purple-200/70 space-y-3">
                            <div class="flex items-start gap-3">
                                <div class="w-10 h-10 rounded-xl bg-purple-100 text-purple-700 flex items-center justify-center shrink-0">
                                    <svg class="w-5 h-5 text-purple-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
                                    </svg>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <strong class="text-xs font-bold text-slate-900 block truncate">
                                        {{ $leave->certificate_name ?: 'surat-keterangan-dokter' }}
                                    </strong>
                                    <span class="text-[11px] text-purple-700 font-semibold block mt-0.5">
                                        {{ $isImage ? 'Dokumen Gambar Terverifikasi' : ($isPdf ? 'Dokumen PDF Terverifikasi' : 'Dokumen Medis Terlampir') }}
                                    </span>
                                </div>
                            </div>

                            {{-- Inline Image Thumbnail Preview --}}
                            @if($isImage)
                                <div class="rounded-xl overflow-hidden border border-purple-200/60 bg-white p-2 text-center">
                                    <img
                                        src="{{ $previewUrl }}"
                                        alt="Surat Dokter"
                                        class="max-h-60 mx-auto rounded-lg object-contain cursor-pointer hover:opacity-90 transition-opacity"
                                        data-open-cert-modal="{{ $previewUrl }}"
                                        data-cert-is-image="true"
                                    >
                                </div>
                            @endif

                            <div class="pt-2 flex flex-col sm:flex-row gap-2">
                                <button
                                    type="button"
                                    data-open-cert-modal="{{ $previewUrl }}"
                                    data-cert-is-image="{{ $isImage ? 'true' : 'false' }}"
                                    class="flex-1 py-2.5 px-3 rounded-xl bg-purple-700 hover:bg-purple-800 text-white text-xs font-bold shadow-xs transition-colors flex items-center justify-center gap-1.5 cursor-pointer"
                                >
                                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                                    </svg>
                                    <span>Pratinjau Dokumen</span>
                                </button>
                                <a
                                    href="{{ $downloadUrl }}"
                                    class="py-2.5 px-3 rounded-xl bg-white border border-purple-200 hover:bg-purple-50 text-purple-700 text-xs font-bold transition-colors flex items-center justify-center gap-1.5"
                                    title="Unduh Berkas Asli"
                                >
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path>
                                    </svg>
                                    <span>Unduh</span>
                                </a>
                            </div>
                        </div>
                    @else
                        <div class="p-4 rounded-2xl bg-amber-50/60 border border-amber-200/80 space-y-2">
                            <div class="flex items-start gap-3">
                                <div class="w-10 h-10 rounded-xl bg-amber-100 text-amber-700 flex items-center justify-center shrink-0">
                                    <svg class="w-5 h-5 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <strong class="text-xs font-bold text-amber-900 block truncate">
                                        {{ $leave->certificate_name ?: 'surat-keterangan-dokter' }}
                                    </strong>
                                    <span class="text-[11px] text-amber-700 font-semibold block mt-0.5">
                                        Berkas fisik tidak ditemukan di server penyimpanan
                                    </span>
                                </div>
                            </div>
                            <p class="text-[11px] text-slate-500 m-0">
                                Catatan dokumen tercatat di sistem, namun berkas asli di disk server tidak tersedia atau telah terhapus.
                            </p>
                        </div>
                    @endif
                @else
                    <div class="p-6 text-center bg-slate-50/70 rounded-2xl border border-dashed border-slate-200 text-xs text-slate-500">
                        Tidak ada berkas lampiran yang disertakan pada permohonan ini.
                    </div>
                @endif
            </div>

            {{-- Catatan Peninjau Terdahulu Jika Ada --}}
            @if($leave->review_note)
                <div class="bg-white rounded-2xl border border-slate-200 shadow-xs p-6 space-y-2">
                    <div class="flex items-center gap-2 pb-2 border-b border-slate-100">
                        <span class="w-7 h-7 rounded-lg bg-amber-50 text-amber-700 flex items-center justify-center">
                            <svg class="w-4 h-4 text-amber-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z" />
                            </svg>
                        </span>
                        <h2 class="text-sm font-bold text-slate-900">Catatan Evaluasi Peninjau</h2>
                    </div>
                    <p class="text-xs text-slate-700 leading-relaxed m-0 bg-amber-50/60 p-3.5 rounded-xl border border-amber-200/60">
                        "{{ $leave->review_note }}"
                    </p>
                </div>
            @endif
        </div>

        {{-- Sisi Kanan (7 Cols): Matriks Hari & Form Keputusan Manajer --}}
        <div class="lg:col-span-7 space-y-6">
            {{-- Tabel / Rincian Keputusan per Hari --}}
            <div class="bg-white rounded-2xl border border-slate-200 shadow-xs p-6 space-y-4">
                <div class="flex items-center justify-between pb-3 border-b border-slate-100">
                    <div class="flex items-center gap-2.5">
                        <span class="w-7 h-7 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center">
                            <svg class="w-4 h-4 text-emerald-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                            </svg>
                        </span>
                        <h2 class="text-sm font-bold text-slate-900">Matriks Status per Hari</h2>
                    </div>
                    <span class="text-xs font-bold text-slate-500">
                        {{ $leave->days->count() }} Hari Diajukan
                    </span>
                </div>

                <div class="divide-y divide-slate-100">
                    @forelse($leave->days->sortBy('date') as $day)
                        @php
                            $dayStatusBadge = [
                                'approved' => ['label' => 'Disetujui', 'class' => 'bg-emerald-50 text-emerald-700 border-emerald-200'],
                                'rejected' => ['label' => 'Ditolak', 'class' => 'bg-rose-50 text-rose-700 border-rose-200'],
                                'pending' => ['label' => 'Menunggu', 'class' => 'bg-slate-100 text-slate-600 border-slate-200'],
                            ][$day->status] ?? ['label' => $day->status, 'class' => 'bg-slate-100 text-slate-600 border-slate-200'];
                        @endphp
                        <div class="py-3 flex items-center justify-between gap-3 text-xs">
                            <div class="flex items-center gap-3">
                                <span class="w-8 h-8 rounded-lg bg-slate-100 text-slate-700 font-bold flex items-center justify-center tabular-nums text-xs">
                                    {{ substr($day->date, 8, 2) }}
                                </span>
                                <div>
                                    <strong class="text-slate-800 block">
                                        {{ \Carbon\Carbon::parse($day->date)->translatedFormat('l, d F Y') }}
                                    </strong>
                                    <span class="text-[11px] text-slate-500">
                                        {{ $day->paid ? 'Gaji Tetap Dibayar (Paid Leave)' : 'Tidak Dibayar (Unpaid)' }}
                                    </span>
                                </div>
                            </div>

                            <div class="flex items-center gap-2">
                                @if($day->status === 'approved')
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold {{ $day->paid ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-700' }}">
                                        {{ $day->paid ? 'Paid' : 'Unpaid' }}
                                    </span>
                                @endif
                                <span class="px-2.5 py-1 rounded-full text-[11px] font-bold border {{ $dayStatusBadge['class'] }}">
                                    {{ $dayStatusBadge['label'] }}
                                </span>
                            </div>
                        </div>
                    @empty
                        <p class="text-xs text-slate-500 py-3 text-center">Tidak ada rincian tanggal.</p>
                    @endforelse
                </div>
            </div>

            {{-- Jadwal Shift Karyawan pada Periode Ini --}}
            @if(isset($affectedShifts) && $affectedShifts->count() > 0)
                <div class="bg-white rounded-2xl border border-slate-200 shadow-xs p-6 space-y-3">
                    <div class="flex items-center justify-between pb-3 border-b border-slate-100">
                        <div class="flex items-center gap-2.5">
                            <span class="w-7 h-7 rounded-lg bg-sky-50 text-sky-700 flex items-center justify-center">
                                <svg class="w-4 h-4 text-sky-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                            </span>
                            <h2 class="text-sm font-bold text-slate-900">Jadwal Shift pada Periode Izin</h2>
                        </div>
                        <span class="text-xs font-bold text-sky-700 bg-sky-50 px-2.5 py-0.5 rounded-full border border-sky-200/80">
                            {{ $affectedShifts->count() }} Shift Terjadwal
                        </span>
                    </div>

                    <div class="space-y-2">
                        @foreach($affectedShifts as $s)
                            @php
                                $sDate = \Carbon\Carbon::parse($s->start_at)->translatedFormat('l, d F Y');
                                $sStart = \Carbon\Carbon::parse($s->start_at)->format('H:i');
                                $sEnd = \Carbon\Carbon::parse($s->end_at)->format('H:i');
                                $sHour = (int) \Carbon\Carbon::parse($s->start_at)->format('H');
                                $sBadge = $sHour < 12 ? 'S1 (Pagi)' : 'S2 (Siang)';
                            @endphp
                            <div class="p-3 rounded-xl bg-slate-50 border border-slate-100 flex items-center justify-between gap-3 text-xs">
                                <div>
                                    <div class="flex items-center gap-2">
                                        <span class="px-1.5 py-0.5 rounded text-[10px] font-black {{ $sHour < 12 ? 'bg-sky-100 text-sky-800' : 'bg-amber-100 text-amber-800' }}">
                                            {{ $sBadge }}
                                        </span>
                                        <strong class="text-slate-800">{{ $sDate }}</strong>
                                    </div>
                                    <span class="text-[11px] text-slate-500 font-mono mt-0.5 block">
                                        Pukul {{ $sStart }} – {{ $sEnd }} WIB &middot; {{ $s->branch?->name }}
                                    </span>
                                </div>
                                <div class="text-right">
                                    <span class="text-[11px] font-semibold text-slate-600 block">
                                        Status: {{ $s->status === 'approved' ? 'Disetujui' : 'Draf' }}
                                    </span>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            {{-- Formulir Keputusan Peninjau Manajerial --}}
            @if($canReview)
                <div class="bg-white rounded-2xl border-2 border-emerald-600/30 shadow-xs p-6 sm:p-7 space-y-5">
                    <div class="flex items-center gap-3 pb-3 border-b border-slate-100">
                        <div class="w-8 h-8 rounded-xl bg-emerald-700 text-white flex items-center justify-center">
                            <svg class="w-4 h-4 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 6l3 1m0 0l-3 9a5.002 5.002 0 006.001 0M6 7l3 9M6 7l6-2m6 2l3-1m-3 1l-3 9a5.002 5.002 0 006.001 0M18 7l3 9m-3-9l-6-2m0-2v2m0 16V5m0 16H9m3 0h3" />
                            </svg>
                        </div>
                        <div>
                            <h2 class="text-base font-bold text-slate-900">Keputusan Peninjauan Manajerial</h2>
                            <p class="text-xs text-slate-500">Tentukan persetujuan per tanggal dan status pembayaran gaji.</p>
                        </div>
                    </div>

                    <form method="POST" action="{{ route('leave.review', $leave->id) }}" class="space-y-5">
                        @csrf

                        <div class="p-4 bg-emerald-50/70 rounded-2xl border border-emerald-200 text-xs text-emerald-900 leading-relaxed space-y-1">
                            <strong class="block font-bold">Panduan Keputusan:</strong>
                            <p class="m-0">Centang kotak pada tanggal yang disetujui. Tanggal yang tidak dicentang otomatis akan ditolak oleh sistem. Untuk izin sakit, 2 hari pertama yang disetujui otomatis berbayar (Paid).</p>
                        </div>

                        {{-- Daftar Centang Hari --}}
                        <div class="space-y-2.5">
                            @foreach($leave->days->sortBy('date') as $d)
                                <div class="flex items-center justify-between p-3 rounded-xl bg-slate-50 border border-slate-200/80 text-xs hover:border-slate-300 transition-colors">
                                    <label class="flex items-center gap-2.5 font-bold text-slate-800 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            name="approved_dates[]"
                                            value="{{ $d->date }}"
                                            class="w-4 h-4 rounded text-emerald-600 focus:ring-emerald-500 cursor-pointer"
                                        >
                                        <span>Setujui: {{ \Carbon\Carbon::parse($d->date)->translatedFormat('l, d M Y') }}</span>
                                    </label>

                                    @if(in_array($leave->type, ['leave', 'izin', 'sick'], true))
                                        <label class="flex items-center gap-1.5 font-semibold text-slate-600 cursor-pointer" @if($leave->type === 'sick') title="Kosongkan semua untuk aturan otomatis: dengan surat dibayar maks {{ \App\Support\Rules::int('sick_paid_days_per_case') }} hari kerja, tanpa surat dihitung Alfa" @endif>
                                            <input
                                                type="checkbox"
                                                name="paid_dates[]"
                                                value="{{ $d->date }}"
                                                class="w-4 h-4 rounded text-emerald-600 focus:ring-emerald-500 cursor-pointer"
                                            >
                                            <span class="text-[11px]">Dibayar (Paid)</span>
                                        </label>
                                    @elseif($leave->type === 'unpaid_leave')
                                        <span class="text-[11px] font-bold text-slate-500 bg-slate-100 px-2 py-0.5 rounded border border-slate-200">
                                            Tanpa Gaji (Unpaid)
                                        </span>
                                    @endif
                                </div>
                            @endforeach
                        </div>

                        {{-- Shift Terdampak & Penunjukan Staf Pengganti Lembur --}}
                        @if(isset($affectedShifts) && $affectedShifts->count() > 0)
                            <div class="p-4 bg-sky-50/60 rounded-2xl border border-sky-200/80 space-y-3">
                                <div class="flex items-center justify-between">
                                    <div class="flex items-center gap-2">
                                        <span class="w-6 h-6 rounded-lg bg-sky-100 text-sky-700 flex items-center justify-center">
                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                            </svg>
                                        </span>
                                        <h3 class="text-xs font-bold text-sky-950 uppercase tracking-wider">
                                            Penunjukan Staf Pengganti (Lembur)
                                        </h3>
                                    </div>
                                    <span class="text-[10px] font-bold text-sky-700 bg-sky-100 px-2 py-0.5 rounded-full">
                                        {{ $affectedShifts->count() }} Shift
                                    </span>
                                </div>
                                <p class="text-[11px] text-sky-800 leading-relaxed">
                                    Pilih rekan pengganti jika shift perlu diisi staf lain. Shift pada tanggal yang disetujui akan dialihkan secara otomatis ke rekan terpilih sebagai <strong>penugasan lembur pengganti</strong>.
                                </p>

                                <div class="space-y-2.5">
                                    @foreach($affectedShifts as $s)
                                        @php
                                            $sDate = \Carbon\Carbon::parse($s->start_at)->translatedFormat('l, d M Y');
                                            $sStart = \Carbon\Carbon::parse($s->start_at)->format('H:i');
                                            $sEnd = \Carbon\Carbon::parse($s->end_at)->format('H:i');
                                            $sHour = (int) \Carbon\Carbon::parse($s->start_at)->format('H');
                                            $sBadge = $sHour < 12 ? 'S1 (Pagi)' : 'S2 (Siang)';
                                            $hasAtt = $s->attendance()->exists();
                                        @endphp
                                        <div class="p-3 rounded-xl bg-white border border-sky-200/70 shadow-2xs space-y-2">
                                            <div class="flex items-center justify-between text-xs">
                                                <div class="flex items-center gap-2 font-bold text-slate-800">
                                                    <span class="px-1.5 py-0.5 rounded text-[10px] font-black {{ $sHour < 12 ? 'bg-sky-100 text-sky-800' : 'bg-amber-100 text-amber-800' }}">
                                                        {{ $sBadge }}
                                                    </span>
                                                    <span>{{ $sDate }} ({{ $sStart }} - {{ $sEnd }} WIB)</span>
                                                </div>
                                                <span class="text-[11px] text-slate-500 font-medium">{{ $s->branch?->name }}</span>
                                            </div>

                                            @if($hasAtt)
                                                <div class="text-[11px] text-amber-700 bg-amber-50 px-2.5 py-1 rounded-lg border border-amber-200">
                                                    ⚠️ Shift ini sudah memiliki rekaman presensi dan tidak dapat dialihkan ke staf pengganti.
                                                </div>
                                            @else
                                                <div class="flex flex-col sm:flex-row sm:items-center gap-2 pt-1 border-t border-slate-100">
                                                    <span class="text-[11px] font-bold text-slate-600 sm:w-36 shrink-0">
                                                        Tugaskan Pengganti:
                                                    </span>
                                                    <div class="flex-1 min-w-0">
                                                        <x-searchable-select
                                                            name="replacements[{{ $s->id }}]"
                                                            id="rep-shift-{{ $s->id }}"
                                                            size="sm"
                                                            :options="isset($branchPeers) ? $branchPeers->map(fn($peer) => ['value' => (string)$peer->id, 'label' => $peer->name, 'sublabel' => ($peer->position?->name ?? 'Staf') . ($peer->branch ? ' • ' . $peer->branch->name : '')]) : collect()"
                                                            :asyncUrl="route('lookups.employees')"
                                                            placeholder="-- Biarkan Kosong (Tanpa Pengganti) --"
                                                            searchPlaceholder="Cari staf pengganti..."
                                                        />
                                                    </div>
                                                </div>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        {{-- Opsi Buka Jadwal Menjadi Slot Kosong Terbuka --}}
                        <div class="p-4 bg-amber-50/80 rounded-2xl border border-amber-200/90 flex items-start gap-3">
                            <input
                                type="checkbox"
                                name="vacate_shifts"
                                id="vacate-shifts"
                                value="1"
                                checked
                                class="w-4 h-4 mt-0.5 rounded text-amber-600 focus:ring-amber-500 cursor-pointer"
                            >
                            <label for="vacate-shifts" class="text-xs text-amber-950 cursor-pointer select-none space-y-1">
                                <strong class="font-bold block text-slate-900">Otomatis Buka Jadwal Terdampak Menjadi Slot Kosong Terbuka (Level: {{ $leave->user?->position?->name ?? 'Staf' }})</strong>
                                <span class="text-[11px] text-amber-900/90 leading-relaxed block">
                                    Jika dicentang, shift aktif karyawan pada tanggal yang disetujui akan otomatis dikosongkan (<em>user_id = null</em>) menjadi <strong>Slot Kosong Terbuka</strong> sesuai level jabatan karyawan. Staf setingkat lainnya di cabang dapat langsung memilih dan mengajukan <strong>Ganti Shift / Ganti Libur</strong> untuk mengisi kekosongan tersebut.
                                </span>
                            </label>
                        </div>

                        {{-- Catatan Peninjau --}}
                        <div>
                            <label for="review-note" class="block text-xs font-bold uppercase tracking-wider text-slate-700 mb-1.5">
                                Catatan / Alasan Keputusan <span class="text-rose-500">* (Min. 5 karakter)</span>
                            </label>
                            <textarea
                                name="review_note"
                                id="review-note"
                                rows="3"
                                required
                                minlength="5"
                                maxlength="1000"
                                placeholder="Tuliskan pertimbangan atau instruksi manajerial terkait permohonan ini..."
                                class="w-full p-3.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-800 focus:bg-white focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600 transition-all @error('review_note') border-rose-300 bg-rose-50/50 @enderror"
                            >{{ old('review_note') }}</textarea>
                            @error('review_note')
                                <p class="text-[11px] text-rose-600 font-semibold mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        <button
                            type="submit"
                            class="w-full py-3.5 px-6 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-xs uppercase tracking-wider shadow-sm transition-all flex items-center justify-center gap-2 cursor-pointer"
                        >
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span>Simpan Keputusan Evaluasi</span>
                        </button>
                    </form>
                </div>
            @endif

            {{-- Revisi keputusan oleh admin/HR (misal unpaid menjadi paid) --}}
            @if(in_array(auth()->user()->role, ['admin', 'hr'], true) && in_array($leave->status, ['approved', 'partial', 'rejected'], true))
                <div class="bg-white rounded-2xl border border-slate-200 shadow-xs p-5 sm:p-6">
                    <h3 class="text-base font-bold text-slate-900 m-0">Revisi keputusan</h3>
                    <p class="text-xs text-slate-500 mt-1">Ubah tanggal yang disetujui atau dibayar. Wajib alasan; tercatat di jejak audit. Periode payroll yang sudah dikunci tidak bisa direvisi.</p>
                    <form method="POST" action="{{ route('leave.revise', $leave->id) }}" class="space-y-3 mt-4">
                        @csrf
                        @foreach($leave->days->sortBy('date') as $d)
                            @php $dDate = substr((string) $d->date, 0, 10); @endphp
                            <div class="flex flex-wrap items-center justify-between gap-2 p-3 rounded-xl bg-slate-50 border border-slate-200/80 text-xs">
                                <label class="flex items-center gap-2 font-bold text-slate-800">
                                    <input type="checkbox" name="approved_dates[]" value="{{ $dDate }}" @checked($d->status === 'approved') class="w-4 h-4 rounded">
                                    <span>Disetujui: {{ \Carbon\Carbon::parse($dDate)->translatedFormat('D, d M Y') }}</span>
                                </label>
                                <label class="flex items-center gap-1.5 font-semibold text-slate-600">
                                    <input type="checkbox" name="paid_dates[]" value="{{ $dDate }}" @checked($d->paid) class="w-4 h-4 rounded">
                                    <span class="text-[11px]">Dibayar</span>
                                </label>
                            </div>
                        @endforeach
                        <div>
                            <label for="revision_reason" class="block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1">Alasan revisi</label>
                            <input id="revision_reason" type="text" name="revision_reason" required minlength="5" maxlength="1000" placeholder="Contoh: surat dokter menyusul, ubah jadi dibayar" class="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs">
                        </div>
                        <button type="submit" class="px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold"
                            data-confirm="Simpan revisi keputusan ini?" data-confirm-title="Revisi keputusan" data-confirm-variant="primary">Simpan revisi</button>
                    </form>
                </div>
            @endif
        </div>
    </div>
</div>

{{-- Modal Pratinjau Dokumen Medis --}}
<div id="cert-preview-modal" class="fixed inset-0 z-50 hidden flex items-center justify-center p-4 bg-slate-950/75 backdrop-blur-xs transition-opacity duration-200">
    <div class="relative w-full max-w-4xl max-h-[92vh] bg-white rounded-2xl shadow-2xl border border-slate-200 flex flex-col overflow-hidden">
        {{-- Header Modal --}}
        <div class="flex items-center justify-between px-6 py-4 border-b border-slate-100 bg-slate-50">
            <div class="flex items-center gap-2.5">
                <div class="w-8 h-8 rounded-xl bg-purple-100 text-purple-700 flex items-center justify-center">
                    <svg class="w-4 h-4 text-purple-700" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                    </svg>
                </div>
                <div>
                    <h3 class="text-sm font-bold text-slate-900">Pratinjau Surat Dokter</h3>
                    <p class="text-[11px] text-slate-500 m-0">{{ $leave->certificate_name ?: 'Dokumen Medis' }} &middot; {{ $leave->employee_name }}</p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <a
                    id="modal-cert-download-btn"
                    href="{{ route('leave.certificate', $leave->id) }}"
                    class="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold inline-flex items-center gap-1.5 transition-colors"
                    title="Unduh Berkas Asli"
                >
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" /></svg>
                    <span>Unduh</span>
                </a>
                <button
                    type="button"
                    data-close-cert-modal
                    class="w-8 h-8 rounded-lg text-slate-500 hover:text-slate-700 hover:bg-slate-200 flex items-center justify-center transition-colors cursor-pointer"
                    title="Tutup (Esc)"
                >
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                </button>
            </div>
        </div>

        {{-- Content Viewer --}}
        <div class="flex-1 overflow-auto p-4 bg-slate-900/5 flex items-center justify-center min-h-[400px]">
            <img id="modal-cert-img" src="" alt="Pratinjau Surat Dokter" class="hidden max-h-[78vh] max-w-full rounded-xl object-contain shadow-md mx-auto">
            <iframe id="modal-cert-iframe" src="" class="hidden w-full h-[75vh] rounded-xl border border-slate-200 shadow-xs bg-white"></iframe>
        </div>
    </div>
</div>

<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    function openCertModal(url, isImage) {
        const modal = document.getElementById('cert-preview-modal');
        const img = document.getElementById('modal-cert-img');
        const iframe = document.getElementById('modal-cert-iframe');

        if (!modal) return;

        if (isImage) {
            if (img) {
                img.src = url;
                img.classList.remove('hidden');
            }
            if (iframe) {
                iframe.src = '';
                iframe.classList.add('hidden');
            }
        } else {
            if (iframe) {
                iframe.src = url;
                iframe.classList.remove('hidden');
            }
            if (img) {
                img.src = '';
                img.classList.add('hidden');
            }
        }

        modal.classList.remove('hidden');
        document.body.style.overflow = 'hidden';
    }

    function closeCertModal() {
        const modal = document.getElementById('cert-preview-modal');
        const img = document.getElementById('modal-cert-img');
        const iframe = document.getElementById('modal-cert-iframe');

        if (modal) {
            modal.classList.add('hidden');
            if (img) img.src = '';
            if (iframe) iframe.src = '';
            document.body.style.overflow = '';
        }
    }

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            closeCertModal();
        }
    });

    document.addEventListener('click', function(e) {
        const openTrigger = e.target.closest('[data-open-cert-modal]');
        if (openTrigger) {
            openCertModal(openTrigger.dataset.openCertModal, openTrigger.dataset.certIsImage === 'true');
            return;
        }
        if (e.target.closest('[data-close-cert-modal]')) {
            closeCertModal();
        }
    });

    document.getElementById('cert-preview-modal')?.addEventListener('click', function(e) {
        if (e.target === this) {
            closeCertModal();
        }
    });
</script>
@endsection
