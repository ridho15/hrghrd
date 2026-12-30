@extends('layouts.app')
@section('title', 'Rekap Buka/Tutup Tempat Usaha')

@php
    $input = 'w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-sm font-semibold text-slate-900';
    $label = 'block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1';
    $badge = fn ($status) => match ($status) {
        'ok', 'resolved' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
        'anomaly', 'missing', 'escalated' => 'bg-rose-50 text-rose-800 border-rose-200',
        'unclear', 'manual', 'error', 'open', 'proof_submitted' => 'bg-amber-50 text-amber-900 border-amber-200',
        default => 'bg-slate-50 text-slate-700 border-slate-200',
    };
@endphp

@section('content')
<div class="space-y-6">
    <div class="pb-2 border-b border-slate-200/80">
        <p class="text-xs font-bold uppercase tracking-wider text-emerald-700 m-0">Operasional</p>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">Rekap Buka/Tutup Tempat Usaha</h1>
        <p class="text-sm text-slate-600 mt-1">
            Hasil pemeriksaan AI untuk foto gembok, foto proses, dan video. Video dihapus otomatis setelah {{ \App\Support\Rules::int('store_check_video_days') }} hari.
            @unless(\App\Services\StoreCheck\StoreCheckAi::configured()) <strong class="text-amber-800">AI belum aktif (GEMINI_API_KEY kosong): semua laporan perlu dicek manual.</strong> @endunless
            @unless(\App\Services\StoreCheck\LoriumNotifier::configured()) <strong class="text-amber-800">Lorium belum tersambung: anomali hanya muncul di Notifikasi.</strong> @endunless
        </p>
    </div>

    <form method="get" action="{{ route('store-checks.admin') }}" class="grid grid-cols-2 sm:grid-cols-5 gap-3 items-end bg-white rounded-2xl border border-slate-200 p-4">
        <div><label for="sc-from" class="{{ $label }}">Dari</label><input id="sc-from" type="date" name="date" value="{{ $from }}" class="{{ $input }}"></div>
        <div><label for="sc-to" class="{{ $label }}">Sampai</label><input id="sc-to" type="date" name="to" value="{{ $to }}" class="{{ $input }}"></div>
        <div>
            <label for="sc-branch" class="{{ $label }}">Cabang</label>
            <select id="sc-branch" name="branch_id" class="{{ $input }}">
                <option value="">Semua</option>
                @foreach($branches as $b)<option value="{{ $b->id }}" @selected($branchId === $b->id)>{{ $b->name }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="sc-status" class="{{ $label }}">Status</label>
            <select id="sc-status" name="status" class="{{ $input }}">
                <option value="">Semua</option>
                <option value="anomaly" @selected($status === 'anomaly')>Pernah anomali</option>
                <option value="open" @selected($status === 'open')>Anomali belum selesai</option>
            </select>
        </div>
        <button type="submit" class="min-h-11 px-4 py-2 rounded-xl bg-emerald-700 text-white text-sm font-bold">Tampilkan</button>
    </form>

    @if($branches->isEmpty())
        <p class="text-sm text-slate-600">Belum ada cabang yang mengaktifkan laporan buka/tutup. Aktifkan di Cabang → Edit.</p>
    @endif

    <div class="space-y-4">
        @forelse($checks as $c)
            <article class="bg-white rounded-2xl border border-slate-200 p-4 space-y-3">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <h2 class="text-base font-bold text-slate-900 m-0">{{ $c->typeLabel() }} · {{ $c->branch?->name }}</h2>
                        <p class="text-sm text-slate-600 m-0">
                            {{ $c->business_date->translatedFormat('l, d M Y') }}
                            @if($c->submitted_at) · dikirim {{ $c->submitted_at->timezone('Asia/Jakarta')->format('H:i') }} WIB oleh {{ $c->user?->name }} @endif
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <span class="px-2.5 py-1 rounded-lg border text-xs font-bold {{ $badge($c->ai_status) }}">{{ $c->aiLabel() }}@if($c->ai_confidence !== null) ({{ round($c->ai_confidence * 100) }}%)@endif</span>
                        @if($c->anomaly_status !== 'none')
                            <span class="px-2.5 py-1 rounded-lg border text-xs font-bold {{ $badge($c->anomaly_status) }}">{{ $c->anomalyLabel() }}</span>
                        @endif
                    </div>
                </div>

                @if($c->ai_reason)<p class="text-sm text-slate-800 m-0">{{ $c->ai_reason }}</p>@endif

                @if($c->submitted_at || $c->proof_path)
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                        @if($c->photo_lock_path)
                            <a href="{{ route('store-checks.media', [$c->id, 'lock']) }}" target="_blank" rel="noopener" class="block">
                                <img src="{{ route('store-checks.media', [$c->id, 'lock']) }}" alt="Foto gembok" loading="lazy" class="w-full aspect-square object-cover rounded-xl border border-slate-200">
                                <span class="text-xs text-slate-600">Gembok</span>
                            </a>
                        @endif
                        @if($c->photo_process_path)
                            <a href="{{ route('store-checks.media', [$c->id, 'process']) }}" target="_blank" rel="noopener" class="block">
                                <img src="{{ route('store-checks.media', [$c->id, 'process']) }}" alt="Foto proses" loading="lazy" class="w-full aspect-square object-cover rounded-xl border border-slate-200">
                                <span class="text-xs text-slate-600">Proses</span>
                            </a>
                        @endif
                        @if($c->video_path && ! $c->video_deleted_at)
                            <div>
                                <video src="{{ route('store-checks.media', [$c->id, 'video']) }}" controls preload="none" playsinline class="w-full aspect-square object-cover rounded-xl border border-slate-200 bg-black"></video>
                                <span class="text-xs text-slate-600">Video{{ $c->video_bytes ? ' · ' . number_format($c->video_bytes / 1048576, 1) . ' MB' : '' }}</span>
                            </div>
                        @elseif($c->video_deleted_at)
                            <p class="text-xs text-slate-500 self-center">Video sudah dihapus otomatis {{ $c->video_deleted_at->format('d/m/Y') }}.</p>
                        @endif
                        @if($c->proof_path)
                            <a href="{{ route('store-checks.media', [$c->id, 'proof']) }}" target="_blank" rel="noopener" class="block">
                                <img src="{{ route('store-checks.media', [$c->id, 'proof']) }}" alt="Foto bukti" loading="lazy" class="w-full aspect-square object-cover rounded-xl border border-rose-300">
                                <span class="text-xs text-slate-600">Bukti dari {{ $c->proof_by }} ({{ $c->proof_source === 'lorium' ? 'grup' : 'HRIS' }})</span>
                            </a>
                        @endif
                    </div>
                @endif

                @if($c->proof_ai_reason)<p class="text-xs text-slate-600 m-0">AI atas bukti: {{ $c->proof_ai_reason }}</p>@endif
                @if($c->anomaly_status === 'resolved')
                    <p class="text-xs text-emerald-800 m-0">Selesai {{ $c->resolved_at?->timezone('Asia/Jakarta')->format('d/m H:i') }}{{ $c->resolver ? ' oleh ' . $c->resolver->name : '' }}: {{ $c->resolution_note }}</p>
                @elseif(in_array($c->anomaly_status, ['open', 'proof_submitted', 'escalated'], true) && \App\Support\Access::canReviewAttendance())
                    <form method="post" action="{{ route('store-checks.resolve', $c->id) }}" class="flex flex-col sm:flex-row gap-2">
                        @csrf
                        <label for="note-{{ $c->id }}" class="sr-only">Catatan penyelesaian</label>
                        <input id="note-{{ $c->id }}" name="note" required maxlength="500" placeholder="Catatan, mis. sudah dicek CCTV, gembok aman" class="{{ $input }} flex-1">
                        <button type="submit" class="min-h-11 px-4 py-2 rounded-xl bg-slate-900 text-white text-sm font-bold shrink-0">Tandai selesai</button>
                    </form>
                @endif
            </article>
        @empty
            <p class="text-sm text-slate-600">Belum ada laporan pada rentang ini.</p>
        @endforelse
    </div>

    {{ $checks->links() }}
</div>
@endsection
