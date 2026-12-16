@extends('layouts.app')
@section('title', 'Kategori Aplikasi & Website · KPI')

@php
    $dur = function (int $seconds): string {
        if ($seconds <= 0) {
            return 'Belum ada durasi';
        }
        $hours = intdiv($seconds, 3600);
        $mins = intdiv($seconds % 3600, 60);
        return $hours > 0 ? "{$hours} jam {$mins} mnt" : max(1, $mins) . ' mnt';
    };
    $catBadge = fn (string $c) => match ($c) {
        'productive' => ['Produktif', 'bg-emerald-50 text-emerald-800 border-emerald-200'],
        'unproductive' => ['Non-produktif', 'bg-rose-50 text-rose-800 border-rose-200'],
        'neutral' => ['Netral', 'bg-slate-100 text-slate-700 border-slate-200'],
        default => ['Belum Dikategorikan', 'bg-amber-50 text-amber-800 border-amber-200'],
    };
@endphp

@section('content')
<div class="space-y-6">

    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 pb-4 border-b border-slate-200/80">
        <div>
            <a href="{{ route('kpi.index') }}" class="inline-flex items-center gap-1.5 text-xs font-bold text-emerald-700 hover:underline mb-1">
                &larr; Kembali ke KPI Karyawan
            </a>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">Kategori Aplikasi &amp; Website</h1>
            <p class="text-sm text-slate-600 mt-1 m-0">Perubahan kategori tersinkron langsung dengan server Time Tracking dan memengaruhi skor produktivitas KPI.</p>
        </div>
    </div>

    @unless($connected)
        <div class="p-4 rounded-xl bg-amber-50 border border-amber-200 text-xs font-semibold text-amber-900">
            Layanan Time Tracking sedang tidak dapat dihubungi. Daftar kategori belum dapat dimuat saat ini.
        </div>
    @endunless

    {{-- Tambah / Atur Kategori Manual --}}
    <div class="bg-white rounded-2xl border border-slate-200 shadow-xs p-5 space-y-3">
        <h2 class="text-sm font-extrabold text-slate-900 m-0">Tambah atau Ubah Kategori Manual (Aplikasi / Domain Website)</h2>
        <form method="post" action="{{ route('kpi.categories.update') }}" class="grid grid-cols-1 sm:grid-cols-12 gap-3 items-end">
            @csrf
            <div class="sm:col-span-6">
                <label for="cat-app-name" class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">Nama Proses / Domain Website *</label>
                <input
                    id="cat-app-name"
                    type="text"
                    name="app_name"
                    value="{{ old('app_name') }}"
                    required
                    maxlength="128"
                    placeholder="Contoh: figma.com, youtube.com, Code, EXCEL"
                    class="w-full h-10 px-3.5 bg-slate-50 border border-slate-200 rounded-xl text-xs sm:text-sm text-slate-900 focus:bg-white focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600"
                >
            </div>
            <div class="sm:col-span-4">
                <label for="cat-select" class="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">Kategori Produktivitas *</label>
                <select id="cat-select" name="category" class="w-full h-10 px-3 bg-slate-50 border border-slate-200 rounded-xl text-xs sm:text-sm font-semibold text-slate-900">
                    <option value="productive" @selected(old('category') === 'productive')>Produktif</option>
                    <option value="neutral" @selected(old('category') === 'neutral')>Netral</option>
                    <option value="unproductive" @selected(old('category') === 'unproductive')>Non-produktif</option>
                </select>
            </div>
            <div class="sm:col-span-2">
                <button type="submit" class="w-full h-10 px-4 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold shadow-xs cursor-pointer">
                    Simpan
                </button>
            </div>
        </form>
    </div>

    {{-- Daftar Aplikasi & Website --}}
    <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
        <div class="p-4 sm:p-5 border-b border-slate-100 bg-slate-50/40">
            <form method="get" action="{{ route('kpi.categories') }}" class="flex flex-wrap items-center gap-2.5">
                <input
                    type="search"
                    name="q"
                    value="{{ $q }}"
                    placeholder="Cari nama aplikasi atau website..."
                    data-table-search
                    class="flex-1 min-w-[220px] max-w-md h-9 px-3.5 bg-white border border-slate-200 rounded-xl text-xs sm:text-sm text-slate-900"
                >
                <select name="category" aria-label="Filter kategori" class="h-9 px-3 bg-white border border-slate-200 rounded-xl text-xs font-semibold text-slate-800">
                    <option value="all" @selected($category === 'all')>Semua Kategori</option>
                    <option value="productive" @selected($category === 'productive')>Produktif</option>
                    <option value="neutral" @selected($category === 'neutral')>Netral</option>
                    <option value="unproductive" @selected($category === 'unproductive')>Non-produktif</option>
                    <option value="uncategorized" @selected($category === 'uncategorized')>Belum Dikategorikan</option>
                </select>
                <button type="submit" class="h-9 px-4 rounded-xl bg-white hover:bg-slate-50 text-slate-800 border border-slate-300 text-xs font-bold cursor-pointer">Filter</button>
                @if($q !== '' || $category !== 'all')
                    <a href="{{ route('kpi.categories') }}" class="h-9 px-3 rounded-xl bg-white hover:bg-slate-100 text-slate-600 border border-slate-200 text-xs font-semibold inline-flex items-center">Reset</a>
                @endif
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs text-slate-700">
                <thead class="bg-slate-50 text-[11px] font-bold uppercase tracking-wider text-slate-500 border-b border-slate-100">
                    <tr>
                        <th class="py-3 px-4">Aplikasi / Domain Website</th>
                        <th class="py-3 px-4">Jenis</th>
                        <th class="py-3 px-4">Total Durasi Tercatat</th>
                        <th class="py-3 px-4">Status Kategori</th>
                        <th class="py-3 px-4 text-right">Ubah Kategori</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($rows as $item)
                        @php
                            [$cLabel, $cClass] = $catBadge((string) ($item['category'] ?? 'uncategorized'));
                            $isWeb = ($item['kind'] ?? 'app') === 'website';
                        @endphp
                        <tr class="hover:bg-slate-50/70">
                            <td class="py-2.5 px-4 font-bold text-slate-900 {{ $isWeb ? 'font-mono' : '' }}">{{ $item['app_name'] }}</td>
                            <td class="py-2.5 px-4">
                                <span class="px-2 py-0.5 rounded-md border text-[10px] font-bold {{ $isWeb ? 'bg-sky-50 text-sky-800 border-sky-200' : 'bg-slate-100 text-slate-700 border-slate-200' }}">
                                    {{ $isWeb ? 'Website' : 'Aplikasi' }}
                                </span>
                            </td>
                            <td class="py-2.5 px-4 tabular-nums text-slate-600">{{ $dur((int) ($item['active_seconds'] ?? 0)) }}</td>
                            <td class="py-2.5 px-4">
                                <span class="px-2 py-0.5 rounded-md border text-[10px] font-bold {{ $cClass }}">{{ $cLabel }}</span>
                            </td>
                            <td class="py-2.5 px-4 text-right">
                                <form method="post" action="{{ route('kpi.categories.update') }}" class="inline-flex items-center gap-1.5">
                                    @csrf
                                    <input type="hidden" name="app_name" value="{{ $item['app_name'] }}">
                                    <select name="category" aria-label="Pilih kategori untuk {{ $item['app_name'] }}" class="h-8 px-2 bg-white border border-slate-200 rounded-lg text-[11px] font-semibold text-slate-800">
                                        <option value="productive" @selected(($item['category'] ?? '') === 'productive')>Produktif</option>
                                        <option value="neutral" @selected(($item['category'] ?? '') === 'neutral')>Netral</option>
                                        <option value="unproductive" @selected(($item['category'] ?? '') === 'unproductive')>Non-produktif</option>
                                    </select>
                                    <button type="submit" class="h-8 px-3 rounded-lg bg-emerald-700 hover:bg-emerald-800 text-white text-[11px] font-bold cursor-pointer">
                                        Simpan
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="py-8 px-4 text-center text-slate-500">
                                Belum ada aplikasi atau website yang cocok dengan pencarian Anda.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if(($pagination['total_pages'] ?? 1) > 1)
            <div class="p-4 border-t border-slate-100 flex items-center justify-between text-xs text-slate-600">
                <span>Halaman {{ $pagination['page'] ?? 1 }} dari {{ $pagination['total_pages'] ?? 1 }} ({{ $pagination['total'] ?? 0 }} entri)</span>
                <div class="flex items-center gap-2">
                    @if(($pagination['page'] ?? 1) > 1)
                        <a href="{{ route('kpi.categories', ['q' => $q, 'category' => $category, 'page' => ($pagination['page'] ?? 1) - 1]) }}" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 font-semibold text-slate-700">Sebelumnya</a>
                    @endif
                    @if(($pagination['page'] ?? 1) < ($pagination['total_pages'] ?? 1))
                        <a href="{{ route('kpi.categories', ['q' => $q, 'category' => $category, 'page' => ($pagination['page'] ?? 1) + 1]) }}" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 font-semibold text-slate-700">Berikutnya</a>
                    @endif
                </div>
            </div>
        @endif
    </div>

</div>
@endsection