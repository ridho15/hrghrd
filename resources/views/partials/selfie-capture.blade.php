{{-- Selfie langsung dari kamera saat check-in. Tidak ada pilihan unggah berkas/galeri. --}}
@php $selfieRequired = ($selfieAction ?? 'in') === 'in' && (bool) ($selfieBranch?->checkin_selfie_required ?? false); @endphp
@if($selfieRequired)
    <div class="p-4 bg-white border border-slate-200/80 rounded-2xl space-y-3" data-selfie-block data-selfie-required="true">
        <div>
            <p class="text-xs font-bold text-slate-900 m-0">Selfie check-in (wajib)</p>
            <p class="text-[11px] text-slate-500 m-0">Ambil foto wajah langsung dari kamera depan di tempat. Foto dari galeri tidak bisa dipakai.</p>
        </div>
        <video class="selfie-video w-full max-h-72 rounded-xl border border-slate-300 bg-black object-cover" playsinline muted hidden></video>
        <img class="selfie-preview w-full max-h-72 rounded-xl border border-slate-300 object-cover" alt="Pratinjau selfie" hidden>
        <canvas class="selfie-canvas" hidden></canvas>
        <input type="hidden" name="selfie" class="selfie-input">
        <input type="hidden" name="selfie_captured_at" class="selfie-time">
        <div class="flex flex-wrap gap-2">
            <button type="button" data-selfie-open class="px-3.5 py-2 rounded-xl bg-white hover:bg-slate-100 text-slate-800 text-xs font-bold border border-slate-300">Buka kamera</button>
            <button type="button" data-selfie-shoot class="px-3.5 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold" hidden>Jepret</button>
            <button type="button" data-selfie-retake class="px-3.5 py-2 rounded-xl bg-white hover:bg-slate-100 text-slate-800 text-xs font-bold border border-slate-300" hidden>Ulangi</button>
        </div>
        <p class="selfie-status text-[11px] text-slate-600 m-0" role="status"></p>
    </div>
@endif
