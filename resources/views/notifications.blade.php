@extends('layouts.app')
@section('title', 'Notifikasi')

@section('content')
<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3 pb-2 border-b border-slate-200/80">
        <div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">Notifikasi</h1>
            <p class="text-sm text-slate-500 mt-1">Perangkat terkunci dan lupa absen pulang yang perlu ditindaklanjuti.</p>
        </div>
        @if($notifications->whereNull('read_at')->isNotEmpty())
            <form method="post" action="{{ route('notifications.read-all') }}">
                @csrf
                <button type="submit" class="px-4 py-2.5 rounded-xl bg-white border border-slate-300 text-slate-800 text-xs font-bold">Tandai semua sudah dibaca</button>
            </form>
        @endif
    </div>

    <ul class="bg-white rounded-2xl border border-slate-200 divide-y divide-slate-100">
        @forelse($notifications as $n)
            <li class="flex flex-wrap items-start gap-3 p-4 {{ $n->read_at ? 'opacity-70' : '' }}">
                <div class="flex-1 min-w-0">
                    <p class="text-sm font-bold text-slate-900 m-0">
                        @unless($n->read_at)<span class="inline-block w-2 h-2 rounded-full bg-emerald-600 mr-1.5" aria-label="Belum dibaca"></span>@endunless
                        {{ $n->title }}
                    </p>
                    <p class="text-xs text-slate-600 mt-1 mb-0">{{ $n->body }}</p>
                    <p class="text-[11px] text-slate-400 mt-1 mb-0 tabular-nums">{{ \Carbon\Carbon::parse($n->created_at)->timezone('Asia/Jakarta')->translatedFormat('j M Y H.i') }}</p>
                </div>
                <div class="flex gap-2">
                    @if($n->url)
                        <a href="{{ $n->url }}" class="px-3 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold">Tindak lanjuti</a>
                    @endif
                    @unless($n->read_at)
                        <form method="post" action="{{ route('notifications.read', $n->id) }}">
                            @csrf
                            <button type="submit" class="px-3 py-2 rounded-xl bg-white border border-slate-300 text-slate-700 text-xs font-bold">Sudah dibaca</button>
                        </form>
                    @endunless
                </div>
            </li>
        @empty
            <li class="p-10 text-center text-sm text-slate-500">Tidak ada notifikasi.</li>
        @endforelse
    </ul>
</div>
@endsection
