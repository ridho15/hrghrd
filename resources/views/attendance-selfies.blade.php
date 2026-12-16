@extends('layouts.app')
@section('title', 'Tinjau Selfie Presensi')

@php
    $input = 'w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600';
    $label = 'block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1';
    $statusText = ['suspect' => 'Mencurigakan', 'ok' => 'Wajar (otomatis)', 'reviewed_ok' => 'Ditinjau: wajar', 'reviewed_rejected' => 'Ditinjau: ditolak'];
@endphp

@section('content')
<div class="space-y-6">
    <div class="pb-2 border-b border-slate-200/80">
        <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">Tinjau Selfie Presensi</h1>
        <p class="text-sm text-slate-500 mt-1">Pemeriksaan otomatis menolak foto yang dipakai ulang dan menandai foto yang mencurigakan. Keputusan akhir tetap di tangan peninjau.</p>
    </div>

    <form method="get" action="{{ route('attendance.selfies') }}" class="flex flex-wrap items-end gap-3 bg-white rounded-2xl border border-slate-200 p-4">
        <div class="min-w-[220px]">
            <x-searchable-select
                name="branch_id"
                id="sf-branch"
                label="Cabang"
                size="sm"
                :value="$branchId"
                :options="$branches->map(fn($b) => ['value' => (string)$b->id, 'label' => $b->name, 'sublabel' => $b->code ?? ''])"
                :asyncUrl="route('lookups.branches')"
                placeholder="Semua cabang saya"
                searchPlaceholder="Cari cabang..."
            />
        </div>
        <div>
            <label for="sf-status" class="{{ $label }}">Status</label>
            <select id="sf-status" name="status" class="{{ $input }}">
                <option value="all" @selected($status === 'all')>Semua</option>
                @foreach($statusText as $k => $t)<option value="{{ $k }}" @selected($status === $k)>{{ $t }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="sf-date" class="{{ $label }}">Tanggal</label>
            <input id="sf-date" type="date" name="date" value="{{ $date }}" class="{{ $input }}">
        </div>
        <button type="submit" class="h-9 px-4 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold border border-slate-200">Tampilkan</button>
    </form>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        @forelse($selfies as $s)
            <article class="bg-white rounded-2xl border {{ $s->status === 'suspect' ? 'border-amber-300' : 'border-slate-200' }} overflow-hidden">
                <a href="{{ route('attendance.selfies.image', $s->id) }}" target="_blank" rel="noopener">
                    <img src="{{ route('attendance.selfies.image', $s->id) }}" alt="Selfie {{ $s->user?->name }}" loading="lazy" class="w-full aspect-[3/4] object-cover bg-slate-100">
                </a>
                <div class="p-4 space-y-2 text-xs">
                    <p class="m-0 font-bold text-slate-900 text-sm">{{ $s->user?->name }}</p>
                    <p class="m-0 text-slate-500 tabular-nums">{{ $s->branch?->name }} &middot; {{ $s->created_at->timezone('Asia/Jakarta')->translatedFormat('j M Y H.i') }}</p>
                    <p class="m-0"><span class="px-2 py-0.5 rounded-md text-[11px] font-bold border {{ $s->status === 'suspect' ? 'bg-amber-50 text-amber-800 border-amber-200' : ($s->status === 'reviewed_rejected' ? 'bg-rose-50 text-rose-800 border-rose-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200') }}">{{ $statusText[$s->status] ?? $s->status }}</span>
                        @if($s->reviewer)<span class="text-slate-500"> oleh {{ $s->reviewer->name }}</span>@endif</p>
                    @if(!empty($s->flags))
                        <ul class="m-0 pl-4 list-disc text-slate-700">
                            @foreach($s->flags as $f)<li>{{ \App\Models\AttendanceSelfie::FLAG_LABELS[$f] ?? $f }}</li>@endforeach
                        </ul>
                    @endif
                    @if(in_array($s->status, ['suspect', 'ok'], true))
                        <div class="flex flex-wrap gap-2 pt-1">
                            <form method="post" action="{{ route('attendance.selfies.review', $s->id) }}">@csrf<input type="hidden" name="decision" value="ok">
                                <button type="submit" class="px-3 py-1.5 rounded-lg bg-emerald-700 text-white text-[11px] font-bold">Wajar</button></form>
                            <form method="post" action="{{ route('attendance.selfies.review', $s->id) }}" class="flex gap-1.5">@csrf<input type="hidden" name="decision" value="reject">
                                <label class="sr-only" for="sf-note-{{ $s->id }}">Alasan tolak</label>
                                <input id="sf-note-{{ $s->id }}" type="text" name="note" required maxlength="500" placeholder="Alasan tolak" class="w-28 px-2 py-1.5 border border-slate-300 rounded-lg text-[11px]">
                                <button type="submit" class="px-3 py-1.5 rounded-lg bg-white border border-rose-200 text-rose-700 text-[11px] font-bold">Tolak</button></form>
                        </div>
                    @endif
                </div>
            </article>
        @empty
            <p class="sm:col-span-2 lg:col-span-3 p-10 text-center text-sm text-slate-500 bg-white rounded-2xl border border-slate-200 m-0">Tidak ada selfie untuk filter ini.</p>
        @endforelse
    </div>

    {{ $selfies->links() }}
</div>
@endsection
