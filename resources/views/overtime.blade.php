@extends('layouts.app')
@section('title', 'Lembur')

@php
    $hm = fn (int $m) => intdiv($m, 60) . ' j ' . str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT) . ' m';
    $statusLabel = ['pending' => ['Menunggu', 'bg-amber-50 text-amber-800 border-amber-200'], 'approved' => ['Disetujui', 'bg-emerald-50 text-emerald-800 border-emerald-200'], 'rejected' => ['Ditolak', 'bg-rose-50 text-rose-800 border-rose-200']];
    $input = 'w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-sm font-semibold text-slate-900 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600';
    $label = 'block text-xs font-bold text-slate-800 mb-1';
@endphp

@section('content')
<div class="space-y-6">
    <div class="pb-2 border-b border-slate-200/80">
        <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">Lembur</h1>
        <p class="text-sm text-slate-600 mt-1">Periode <strong>{{ $periodLabel }}</strong>. Hanya lembur yang disetujui yang masuk payroll.</p>
    </div>

    <form method="get" action="{{ route('overtime.index') }}" class="grid grid-cols-2 sm:flex sm:flex-wrap items-end gap-3 bg-white rounded-2xl border border-slate-200 p-4">
        @if($isManager)
            <div class="min-w-[200px]">
                <x-searchable-select
                    name="branch_id"
                    id="ot-branch"
                    label="Cabang"
                    :value="$branchId"
                    :options="$branches->map(fn($b) => ['value' => (string)$b->id, 'label' => $b->name, 'sublabel' => $b->code ?? ''])"
                    :asyncUrl="route('lookups.branches')"
                    :clearable="false"
                    placeholder="Pilih cabang..."
                    searchPlaceholder="Cari cabang..."
                />
            </div>
        @endif
        <div>
            <label for="ot-month" class="{{ $label }}">Periode</label>
            <input id="ot-month" type="month" name="month" value="{{ $month }}" class="{{ $input }}">
        </div>
        <div>
            <label for="ot-status" class="{{ $label }}">Status</label>
            <select id="ot-status" name="status" class="{{ $input }}">
                <option value="">Semua</option>
                @foreach($statusLabel as $key => [$text])
                    <option value="{{ $key }}" @selected($status === $key)>{{ $text }}</option>
                @endforeach
            </select>
        </div>
        <button type="submit" class="col-span-2 sm:col-span-1 h-10 px-4 rounded-xl bg-white hover:bg-slate-50 active:bg-slate-100 text-slate-800 text-sm font-bold border border-slate-300">Tampilkan</button>
        <p class="col-span-2 sm:ml-auto text-sm text-slate-700">
            Disetujui: <strong class="tabular-nums">{{ $hm($totals['approved_minutes']) }}</strong>
            &middot; Menunggu: <strong class="tabular-nums">{{ $totals['pending'] }}</strong>
        </p>
    </form>

    <form method="post" action="{{ route('overtime.store') }}" class="bg-white rounded-2xl border border-slate-200 p-5 space-y-4" aria-labelledby="ot-form-title">
        @csrf
        <h2 id="ot-form-title" class="text-base font-bold text-slate-900 m-0">Catat lembur</h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
            @if($isManager)
                <div>
                    <x-searchable-select
                        name="user_id"
                        id="ot-user"
                        label="Karyawan"
                        required
                        :value="old('user_id')"
                        :options="$employees->map(fn($e) => ['value' => (string)$e->id, 'label' => $e->name, 'sublabel' => $e->position?->name ?? ''])"
                        :asyncUrl="route('lookups.employees')"
                        placeholder="Pilih karyawan..."
                        searchPlaceholder="Cari nama karyawan..."
                    />
                </div>
                <div>
                    <x-searchable-select
                        name="branch_id"
                        id="ot-loc"
                        label="Lokasi lembur (opsional, untuk backup)"
                        :value="old('branch_id')"
                        :options="\App\Models\Branch::orderBy('name')->get(['id', 'name', 'code'])->map(fn($b) => ['value' => (string)$b->id, 'label' => $b->name, 'sublabel' => $b->code ?? ''])"
                        :asyncUrl="route('lookups.branches')"
                        placeholder="Cabang asal karyawan"
                        searchPlaceholder="Cari cabang..."
                    />
                </div>
            @else
                <input type="hidden" name="user_id" value="{{ auth()->id() }}">
            @endif
            <div>
                <label for="ot-date" class="{{ $label }}">Tanggal</label>
                <input id="ot-date" type="date" name="date" required value="{{ old('date', now('Asia/Jakarta')->toDateString()) }}" class="{{ $input }}">
            </div>
            <div>
                <label for="ot-start" class="{{ $label }}">Jam mulai</label>
                <input id="ot-start" type="time" name="start_time" required value="{{ old('start_time') }}" class="{{ $input }}">
            </div>
            <div>
                <label for="ot-end" class="{{ $label }}">Jam selesai</label>
                <input id="ot-end" type="time" name="end_time" required value="{{ old('end_time') }}" class="{{ $input }}">
                <span class="text-xs text-slate-600">Lebih awal dari jam mulai berarti selesai besok.</span>
            </div>
            <div class="sm:col-span-2 lg:col-span-3">
                <label for="ot-reason" class="{{ $label }}">Alasan</label>
                <input id="ot-reason" type="text" name="reason" required maxlength="500" value="{{ old('reason') }}" placeholder="Contoh: backup cuti Fikri" class="{{ $input }}">
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-4">
            @if($isManager)
                <label class="inline-flex items-center gap-2 text-xs font-semibold text-slate-700">
                    <input type="checkbox" name="approve_now" value="1" class="rounded border-slate-300" @checked(old('approve_now'))>
                    Langsung setujui (untuk input rekap manual)
                </label>
            @endif
            <button type="submit" class="w-full sm:w-auto sm:ml-auto px-5 py-3 rounded-xl bg-emerald-700 hover:bg-emerald-800 active:bg-emerald-900 text-white text-base sm:text-sm font-bold">Simpan lembur</button>
        </div>
    </form>

    @if($isManager)
        <form id="ot-bulk" method="post" action="{{ route('overtime.decide-many') }}">
            @csrf
            <input type="hidden" name="decision" value="approve">
        </form>
    @endif

    <div class="bg-white rounded-2xl border border-slate-200 overflow-hidden">
        <div class="flex items-center justify-between gap-3 px-4 py-3 border-b border-slate-100">
            <h2 class="text-base font-bold text-slate-900 m-0">Daftar lembur</h2>
            @if($isManager && $totals['pending'] > 0)
                <button type="submit" form="ot-bulk" class="px-3 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold">Setujui yang dipilih</button>
            @endif
        </div>
        <div class="overflow-x-auto">
            <table class="table-stack w-full text-left text-sm text-slate-700">
                <thead class="bg-slate-50 text-xs font-bold text-slate-600">
                    <tr>
                        @if($isManager)<th class="py-3 px-3 w-8"><span class="sr-only">Pilih</span></th>@endif
                        @if($isManager)<th class="py-3 px-3">Karyawan</th>@endif
                        <th class="py-3 px-3">Tanggal</th>
                        <th class="py-3 px-3">Jam</th>
                        <th class="py-3 px-3">Durasi</th>
                        <th class="py-3 px-3">Alasan</th>
                        <th class="py-3 px-3">Status</th>
                        <th class="py-3 px-3 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($entries as $e)
                        <tr class="align-top">
                            @if($isManager)
                                <td class="py-3 px-3" data-label="Pilih">
                                    @if($e->status === 'pending')
                                        <input type="checkbox" name="ids[]" value="{{ $e->id }}" form="ot-bulk" class="rounded border-slate-300" aria-label="Pilih lembur {{ $e->user?->name }} {{ $e->date->toDateString() }}">
                                    @endif
                                </td>
                            @endif
                            @if($isManager)
                            <td class="py-3 px-3 font-bold text-slate-900 stack-title">
                                {{ $e->user?->name }}
                                @if($e->branch_id && $e->user && $e->branch_id !== $e->user->branch_id)
                                    <span class="block text-xs font-medium text-slate-600">Backup di {{ $e->branch?->name }}</span>
                                @endif
                            </td>
                            @endif
                            <td class="py-3 px-3 whitespace-nowrap tabular-nums {{ $isManager ? '' : 'font-bold text-slate-900' }}" data-label="Tanggal">{{ $e->date->translatedFormat('D, j M Y') }}</td>
                            <td class="py-3 px-3 whitespace-nowrap tabular-nums" data-label="Jam">{{ $e->start_at->format('H.i') }}-{{ $e->end_at->format('H.i') }}</td>
                            <td class="py-3 px-3 whitespace-nowrap tabular-nums" data-label="Durasi">{{ $hm($e->minutes) }}</td>
                            <td class="py-3 px-3" data-label="Alasan"><span>{{ $e->reason }}
                                @if($e->decision_note)<span class="block text-xs text-slate-600">Catatan: {{ $e->decision_note }}</span>@endif
                            </span></td>
                            <td class="py-3 px-3 whitespace-nowrap" data-label="Status"><span>
                                <span class="px-2 py-0.5 rounded-md border text-[11px] font-bold {{ $statusLabel[$e->status][1] }}">{{ $statusLabel[$e->status][0] }}</span>
                                @if($e->decider)<span class="block text-xs text-slate-600 mt-1">oleh {{ $e->decider->name }}</span>@endif
                            </span></td>
                            <td class="py-3 px-3 stack-full">
                                <div class="flex flex-wrap justify-end gap-1.5">
                                    @if($isManager && $e->status === 'pending')
                                        <form method="post" action="{{ route('overtime.decide', $e->id) }}">
                                            @csrf
                                            <input type="hidden" name="decision" value="approve">
                                            <button type="submit" class="px-3 py-2 rounded-lg bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold">Setujui</button>
                                        </form>
                                        <form method="post" action="{{ route('overtime.decide', $e->id) }}" class="flex gap-1.5">
                                            @csrf
                                            <input type="hidden" name="decision" value="reject">
                                            <label class="sr-only" for="ot-note-{{ $e->id }}">Alasan tolak</label>
                                            <input id="ot-note-{{ $e->id }}" type="text" name="note" required maxlength="500" placeholder="Alasan tolak" class="w-28 px-2 py-1.5 border border-slate-300 rounded-lg text-[11px]">
                                            <button type="submit" class="px-3 py-2 rounded-lg bg-white hover:bg-rose-50 border border-rose-300 text-rose-800 text-xs font-bold">Tolak</button>
                                        </form>
                                    @endif
                                    @if(($isManager || $e->status === 'pending') && $e->status !== 'rejected')
                                        <form method="post" action="{{ route('overtime.destroy', $e->id) }}">
                                            @csrf
                                            <button type="submit" class="px-3 py-2 rounded-lg bg-white hover:bg-slate-50 border border-slate-300 text-slate-800 text-xs font-bold" data-confirm="Hapus lembur ini?" data-confirm-title="Hapus lembur" data-confirm-variant="danger">Hapus</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="stack-full py-10 text-center text-slate-600">Belum ada lembur di periode ini. Catat lembur dengan formulir di atas.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if(auth()->user()->role === 'admin' || auth()->user()->role === 'hr')
        <div class="bg-white rounded-2xl border border-slate-200 p-5 space-y-4" aria-labelledby="ot-rules-title">
            <div>
                <h2 id="ot-rules-title" class="text-base font-bold text-slate-900 m-0">Tarif lembur per cabang atau jabatan</h2>
                <p class="text-xs text-slate-500 mt-1">Urutan berlaku: cabang + jabatan, jabatan, cabang, lalu pengaturan umum. Ambang dan batas harian kosong mengikuti pengaturan umum; batas harian 0 berarti tanpa batas (cocok untuk longshift).</p>
            </div>
            @if($rules->isNotEmpty())
                <ul class="divide-y divide-slate-100 border border-slate-100 rounded-xl">
                    @foreach($rules as $r)
                        <li class="flex flex-wrap items-center gap-3 px-3 py-2.5 text-xs">
                            <span class="font-bold text-slate-900">{{ $r->branch?->name ?? 'Semua cabang' }} &middot; {{ $r->position?->name ?? 'Semua jabatan' }}</span>
                            <span class="tabular-nums">Rp{{ number_format($r->rate_per_hour, 0, ',', '.') }}/jam</span>
                            <span class="text-slate-500">Ambang {{ $r->threshold_minutes ?? 'umum' }} mnt, batas {{ $r->max_daily_minutes === null ? 'umum' : ($r->max_daily_minutes === 0 ? 'tanpa batas' : $r->max_daily_minutes . ' mnt') }}</span>
                            <form method="post" action="{{ route('overtime.rules.destroy', $r->id) }}" class="ml-auto">
                                @csrf
                                <button type="submit" class="px-2.5 py-1.5 rounded-lg border border-slate-300 text-[11px] font-bold" data-confirm="Hapus aturan tarif ini?" data-confirm-title="Hapus aturan" data-confirm-variant="danger">Hapus</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
            <form method="post" action="{{ route('overtime.rules.store') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end">
                @csrf
                <div>
                    <x-searchable-select
                        name="branch_id"
                        id="r-branch"
                        label="Cabang"
                        :options="\App\Models\Branch::orderBy('name')->get(['id', 'name', 'code'])->map(fn($b) => ['value' => (string)$b->id, 'label' => $b->name, 'sublabel' => $b->code ?? ''])"
                        :asyncUrl="route('lookups.branches')"
                        placeholder="Semua cabang"
                        searchPlaceholder="Cari cabang..."
                    />
                </div>
                <div>
                    <x-searchable-select
                        name="position_id"
                        id="r-pos"
                        label="Jabatan"
                        :options="$positions->map(fn($p) => ['value' => (string)$p->id, 'label' => $p->name])"
                        :asyncUrl="route('lookups.positions')"
                        placeholder="Semua jabatan"
                        searchPlaceholder="Cari jabatan..."
                    />
                </div>
                <div>
                    <label for="r-rate" class="{{ $label }}">Tarif per jam (Rp)</label>
                    <input id="r-rate" type="number" name="rate_per_hour" min="0" step="500" required value="10000" class="{{ $input }}">
                </div>
                <div>
                    <label for="r-thr" class="{{ $label }}">Ambang (menit)</label>
                    <input id="r-thr" type="number" name="threshold_minutes" min="0" max="480" placeholder="umum" class="{{ $input }}">
                </div>
                <div>
                    <label for="r-max" class="{{ $label }}">Batas harian (menit)</label>
                    <input id="r-max" type="number" name="max_daily_minutes" min="0" max="1440" placeholder="umum, 0 = tanpa batas" class="{{ $input }}">
                </div>
                <div class="sm:col-span-2 lg:col-span-5 flex justify-end">
                    <button type="submit" class="px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold">Simpan aturan</button>
                </div>
            </form>
        </div>
    @endif
</div>
@endsection
