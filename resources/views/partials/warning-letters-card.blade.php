{{-- Kartu Surat Peringatan di profil karyawan. Admin/HR: unggah, lampirkan PDF, hapus. Karyawan: lihat miliknya. --}}
@php
    $spCanManage = \App\Services\WarningLetterService::canManageFor($person->id);
    $spLetters = $person->warningLetters;
    $spInput = 'w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600';
    $spLabel = 'block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1';
@endphp
<div class="pt-4 border-t border-slate-100 space-y-3" id="surat-peringatan" aria-labelledby="sp-title">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
            <h4 id="sp-title" class="text-sm font-bold text-slate-900 m-0">Surat Peringatan</h4>
            <p class="text-[11px] text-slate-500 m-0">
                {{ $spLetters->filter->isActive()->count() }} aktif dari {{ $spLetters->count() }} SP. Berlaku default {{ \App\Models\WarningLetter::DEFAULT_VALID_MONTHS }} bulan sejak tanggal surat.
            </p>
        </div>
        @if($spCanManage)
            <button type="button" class="px-3.5 py-1.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold"
                data-toggle-hidden="sp-upload-form" data-focus-target="sp-type"
                aria-controls="sp-upload-form">Upload SP</button>
        @endif
    </div>

    @if($spCanManage)
        <form id="sp-upload-form" method="POST" action="{{ route('warning-letters.store', $person->id) }}" enctype="multipart/form-data"
            class="{{ $errors->hasAny(['type', 'letter_number', 'letter_date', 'valid_until', 'reason', 'file']) ? '' : 'hidden' }} grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 p-4 rounded-xl bg-slate-50 border border-slate-200">
            @csrf
            <div>
                <label for="sp-type" class="{{ $spLabel }}">Jenis</label>
                <select id="sp-type" name="type" required class="{{ $spInput }}">
                    @foreach(\App\Models\WarningLetter::TYPES as $t)
                        <option value="{{ $t }}" @selected(old('type') === $t)>{{ $t }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="sp-number" class="{{ $spLabel }}">Nomor surat</label>
                <input id="sp-number" type="text" name="letter_number" required maxlength="100" value="{{ old('letter_number') }}" placeholder="021/SP1/HRG/HRGA/XII/2026" class="{{ $spInput }}">
            </div>
            <div>
                <label for="sp-date" class="{{ $spLabel }}">Tanggal surat</label>
                <input id="sp-date" type="date" name="letter_date" required value="{{ old('letter_date', now('Asia/Jakarta')->toDateString()) }}" class="{{ $spInput }}">
            </div>
            <div>
                <label for="sp-until" class="{{ $spLabel }}">Berlaku sampai <span class="normal-case font-medium text-slate-500">(kosong = 6 bulan)</span></label>
                <input id="sp-until" type="date" name="valid_until" value="{{ old('valid_until') }}" class="{{ $spInput }}">
            </div>
            <div class="sm:col-span-2">
                <label for="sp-file" class="{{ $spLabel }}">Berkas PDF (maks 5 MB)</label>
                <input id="sp-file" type="file" name="file" required accept="application/pdf,.pdf" class="{{ $spInput }}">
            </div>
            <div class="sm:col-span-2 lg:col-span-3">
                <label for="sp-reason" class="{{ $spLabel }}">Perihal / alasan</label>
                <textarea id="sp-reason" name="reason" required minlength="10" maxlength="2000" rows="2" class="{{ $spInput }}">{{ old('reason') }}</textarea>
            </div>
            <div class="sm:col-span-2 lg:col-span-3 flex justify-end">
                <button type="submit" class="px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold">Simpan SP</button>
            </div>
        </form>
    @endif

    @if($spLetters->isEmpty())
        <p class="text-xs text-slate-500 p-4 rounded-xl bg-slate-50 border border-slate-200 m-0">Belum ada surat peringatan.</p>
    @else
        <div class="overflow-x-auto rounded-xl border border-slate-200">
            <table class="w-full text-left text-xs text-slate-700">
                <thead class="bg-slate-50 text-[11px] font-extrabold uppercase tracking-wider text-slate-500">
                    <tr>
                        <th scope="col" class="py-2.5 px-3">Nomor</th>
                        <th scope="col" class="py-2.5 px-3">Jenis</th>
                        <th scope="col" class="py-2.5 px-3">Tanggal</th>
                        <th scope="col" class="py-2.5 px-3">Status</th>
                        <th scope="col" class="py-2.5 px-3">Alasan</th>
                        <th scope="col" class="py-2.5 px-3 text-right">Berkas</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($spLetters as $sp)
                        <tr class="align-top">
                            <td class="py-2.5 px-3 font-bold text-slate-900 whitespace-nowrap">{{ $sp->letter_number }}</td>
                            <td class="py-2.5 px-3"><span class="px-2 py-0.5 rounded-md text-[11px] font-bold border {{ $sp->type === 'SP3' ? 'bg-rose-50 text-rose-800 border-rose-200' : ($sp->type === 'SP2' ? 'bg-amber-50 text-amber-800 border-amber-200' : 'bg-slate-100 text-slate-800 border-slate-200') }}">{{ $sp->type }}</span></td>
                            <td class="py-2.5 px-3 whitespace-nowrap tabular-nums">{{ $sp->letter_date->translatedFormat('j M Y') }}</td>
                            <td class="py-2.5 px-3 whitespace-nowrap">
                                @if($sp->isActive())
                                    <span class="px-2 py-0.5 rounded-md text-[11px] font-bold bg-rose-50 text-rose-800 border border-rose-200">Aktif</span>
                                @else
                                    <span class="px-2 py-0.5 rounded-md text-[11px] font-bold bg-slate-100 text-slate-600 border border-slate-200">Kedaluwarsa</span>
                                @endif
                                <span class="block text-[11px] text-slate-500 mt-1 tabular-nums">s.d. {{ $sp->valid_until->translatedFormat('j M Y') }}</span>
                            </td>
                            <td class="py-2.5 px-3 min-w-48" style="white-space:pre-line">{{ $sp->reason }}</td>
                            <td class="py-2.5 px-3">
                                <div class="flex flex-wrap justify-end gap-1.5">
                                    @if($sp->isFromKpi())
                                        <a href="{{ route('warning-letters.letter', $sp->id) }}" target="_blank" rel="noopener" class="px-2.5 py-1.5 rounded-lg bg-emerald-700 text-white text-[11px] font-bold">Surat</a>
                                    @endif
                                    @if($sp->file_path)
                                        <a href="{{ route('warning-letters.file', ['id' => $sp->id, 'inline' => 1]) }}" target="_blank" rel="noopener" class="px-2.5 py-1.5 rounded-lg bg-white border border-slate-300 text-slate-800 text-[11px] font-bold">Lihat</a>
                                        <a href="{{ route('warning-letters.file', $sp->id) }}" class="px-2.5 py-1.5 rounded-lg bg-white border border-slate-300 text-slate-800 text-[11px] font-bold">Unduh</a>
                                    @elseif(! $sp->isFromKpi())
                                        <span class="text-[11px] text-slate-500">PDF belum diunggah</span>
                                    @endif
                                    @if($spCanManage)
                                        <details class="w-full text-right">
                                            <summary class="cursor-pointer text-[11px] font-bold text-slate-600">{{ $sp->file_path ? 'Ganti PDF / hapus' : 'Unggah PDF / hapus' }}</summary>
                                            <form method="POST" action="{{ route('warning-letters.attach', $sp->id) }}" enctype="multipart/form-data" class="mt-2 flex flex-wrap justify-end gap-1.5">
                                                @csrf
                                                <label class="sr-only" for="sp-file-{{ $sp->id }}">PDF untuk {{ $sp->letter_number }}</label>
                                                <input id="sp-file-{{ $sp->id }}" type="file" name="file" required accept="application/pdf,.pdf" class="text-[11px] max-w-48">
                                                <button type="submit" class="px-2.5 py-1.5 rounded-lg bg-emerald-700 text-white text-[11px] font-bold">Unggah PDF</button>
                                            </form>
                                            <form method="POST" action="{{ route('warning-letters.destroy', $sp->id) }}" class="mt-2 flex flex-wrap justify-end gap-1.5">
                                                @csrf
                                                <label class="sr-only" for="sp-del-{{ $sp->id }}">Alasan hapus</label>
                                                <input id="sp-del-{{ $sp->id }}" type="text" name="delete_reason" required minlength="5" maxlength="500" placeholder="Alasan hapus" class="px-2 py-1.5 border border-slate-300 rounded-lg text-[11px] w-40">
                                                <button type="submit" class="px-2.5 py-1.5 rounded-lg bg-white border border-rose-200 text-rose-700 text-[11px] font-bold"
                                                    data-confirm="Hapus {{ $sp->letter_number }}? Tindakan ini tercatat di jejak audit." data-confirm-title="Hapus surat peringatan" data-confirm-variant="danger">Hapus</button>
                                            </form>
                                        </details>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
