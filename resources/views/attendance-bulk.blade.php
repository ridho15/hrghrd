@extends('layouts.app')
@section('title', 'Koreksi Presensi Massal')

@php
    $input = 'w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600';
    $label = 'block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1';
    $correctable = $rows->where('correctable', true)->count();
@endphp

@section('content')
<div class="space-y-6">
    <div class="pb-2 border-b border-slate-200/80">
        <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">Koreksi Presensi Massal</h1>
        <p class="text-sm text-slate-500 mt-1">Untuk kejadian seperti sistem error: koreksi banyak karyawan di satu cabang pada satu tanggal sekaligus. Setiap koreksi tercatat di jejak audit.</p>
    </div>

    <form method="get" action="{{ route('attendance.bulk') }}" class="flex flex-wrap items-end gap-3 bg-white rounded-2xl border border-slate-200 p-4">
        <div class="min-w-[220px]">
            <x-searchable-select
                name="branch_id"
                id="b-branch"
                label="Cabang"
                size="sm"
                :value="$branchId"
                :options="$branches->map(fn($b) => ['value' => (string)$b->id, 'label' => $b->name, 'sublabel' => $b->code ?? ''])"
                :asyncUrl="route('lookups.branches')"
                :clearable="false"
                :submitOnChange="true"
                placeholder="Pilih cabang..."
                searchPlaceholder="Cari cabang..."
            />
        </div>
        <div>
            <label for="b-date" class="{{ $label }}">Tanggal</label>
            <input id="b-date" type="date" name="date" value="{{ $date }}" class="{{ $input }}">
        </div>
        <button type="submit" class="h-9 px-4 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold border border-slate-200">Tampilkan</button>
    </form>

    <form method="post" action="{{ route('attendance.bulk.store') }}" class="bg-white rounded-2xl border border-slate-200 overflow-hidden">
        @csrf
        <input type="hidden" name="branch_id" value="{{ $branchId }}">
        <input type="hidden" name="date" value="{{ $date }}">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs text-slate-700">
                <thead class="bg-slate-50 text-[11px] font-extrabold uppercase tracking-wider text-slate-500">
                    <tr>
                        <th class="py-3 px-3 w-8"><span class="sr-only">Pilih</span></th>
                        <th class="py-3 px-3">Karyawan</th>
                        <th class="py-3 px-3">Jadwal</th>
                        <th class="py-3 px-3">Status sekarang</th>
                        <th class="py-3 px-3">Percobaan absen yang ditolak</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($rows as $row)
                        @php $s = $row['shift']; $att = $row['attendance']; $rej = $row['rejected']; @endphp
                        <tr>
                            <td class="py-3 px-3">
                                @if($row['correctable'])
                                    <input type="checkbox" name="shift_ids[]" value="{{ $s->id }}" checked class="rounded border-slate-300" aria-label="Pilih {{ $s->user?->name }}">
                                @endif
                            </td>
                            <td class="py-3 px-3 font-bold text-slate-900">{{ $s->user?->name ?? 'Slot kosong' }}</td>
                            <td class="py-3 px-3 tabular-nums whitespace-nowrap">{{ $s->start_at->format('H.i') }}-{{ $s->end_at->format('H.i') }}</td>
                            <td class="py-3 px-3">
                                @if($att)
                                    <span class="px-2 py-0.5 rounded text-[11px] font-bold {{ \App\Support\AttendanceStatus::tone($att->status) }}">{{ \App\Support\AttendanceStatus::label($att->status, (int) $att->late_units) }}</span>
                                    @if($att->checkin_at)<span class="block text-[11px] text-slate-500 mt-1 tabular-nums">Masuk {{ $att->checkin_at->format('H.i') }}{{ $att->checkout_at ? ', pulang ' . $att->checkout_at->format('H.i') : ', belum pulang' }}</span>@endif
                                @else
                                    <span class="px-2 py-0.5 rounded text-[11px] font-bold bg-rose-100 text-rose-800">Tidak ada presensi</span>
                                @endif
                            </td>
                            <td class="py-3 px-3 text-[11px]">
                                @if($rej)
                                    <span class="font-bold text-slate-900">{{ $rej->reason }}</span>
                                    <span class="block text-slate-500 tabular-nums">{{ \Carbon\Carbon::parse($rej->server_at)->format('H.i') }}</span>
                                @else
                                    <span class="text-slate-400">Tidak ada</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-10 text-center text-slate-500">Tidak ada shift tersetujui di cabang ini pada tanggal tersebut.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($correctable > 0)
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 p-4 border-t border-slate-100 items-end">
                <div>
                    <label for="b-mode" class="{{ $label }}">Jadikan</label>
                    <select id="b-mode" name="mode" class="{{ $input }}">
                        <option value="present">Hadir sesuai jadwal</option>
                        <option value="absent">Alfa</option>
                    </select>
                </div>
                <div>
                    <label for="b-reason" class="{{ $label }}">Alasan</label>
                    <input id="b-reason" type="text" name="reason" required minlength="5" maxlength="500" value="{{ old('reason') }}" placeholder="Contoh: sistem error 26 Nov" class="{{ $input }}">
                </div>
                <button type="submit" class="px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold"
                    data-confirm="Koreksi presensi karyawan terpilih? Tindakan ini tercatat di jejak audit." data-confirm-title="Koreksi massal" data-confirm-variant="primary">Koreksi yang dipilih</button>
            </div>
        @endif
    </form>
</div>
@endsection
