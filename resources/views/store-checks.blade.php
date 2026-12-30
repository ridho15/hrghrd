@extends('layouts.app')
@section('title', 'Buka/Tutup Tempat Usaha')

@php
    $badge = fn ($status) => match ($status) {
        'ok' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
        'anomaly', 'missing' => 'bg-rose-50 text-rose-800 border-rose-200',
        'unclear', 'manual', 'error' => 'bg-amber-50 text-amber-900 border-amber-200',
        default => 'bg-slate-50 text-slate-700 border-slate-200',
    };
    $btn = 'min-h-11 px-4 py-2 rounded-xl text-sm font-bold border';
@endphp

@section('content')
<div class="space-y-6 max-w-2xl">
    <div class="pb-2 border-b border-slate-200/80">
        <p class="text-xs font-bold uppercase tracking-wider text-emerald-700 m-0">Operasional</p>
        <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">Buka/Tutup Tempat Usaha</h1>
        <p class="text-sm text-slate-600 mt-1">Shift pertama melapor buka, shift terakhir melapor tutup. Semua foto dan video diambil langsung dari kamera.</p>
    </div>

    @if($errors->any())
        <div role="alert" class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900">{{ $errors->first() }}</div>
    @endif

    @foreach($pendingProof as $p)
        <section class="rounded-2xl border border-rose-300 bg-rose-50 p-4 space-y-3" aria-labelledby="proof-{{ $p->id }}">
            <div>
                <h2 id="proof-{{ $p->id }}" class="text-base font-bold text-rose-900 m-0">Wajib foto bukti: {{ $p->typeLabel() }} {{ $p->branch?->name }} ({{ $p->business_date->format('d/m/Y') }})</h2>
                <p class="text-sm text-rose-900 m-0 mt-1">{{ $p->ai_reason }}</p>
                @if($p->proof_deadline_at)
                    <p class="text-xs text-rose-800 m-0 mt-1">
                        @if($p->anomaly_status === 'escalated') Batas waktu sudah lewat, tetap kirim bukti secepatnya.
                        @else Kirim sebelum {{ $p->proof_deadline_at->timezone('Asia/Jakarta')->format('H:i') }} WIB. @endif
                    </p>
                @endif
            </div>
            <form method="post" action="{{ route('store-checks.proof', $p->id) }}" data-capture-form class="space-y-3">
                @csrf
                <div data-photo-step data-name="photo" class="space-y-2">
                    <p class="text-sm font-semibold text-slate-900 m-0">Foto bukti {{ $p->type === 'close' ? 'gembok terkunci' : 'pintu terbuka' }}</p>
                    <video class="cap-video w-full max-h-72 rounded-xl bg-black object-cover" playsinline muted hidden></video>
                    <img class="cap-preview w-full max-h-72 rounded-xl border border-slate-300 object-cover" alt="Pratinjau foto bukti" hidden>
                    <input type="hidden" name="photo" class="cap-input">
                    <div class="flex flex-wrap gap-2">
                        <button type="button" data-open class="{{ $btn }} bg-white text-slate-800 border-slate-300">Buka kamera</button>
                        <button type="button" data-shoot class="{{ $btn }} bg-emerald-700 text-white border-emerald-700" hidden>Jepret</button>
                        <button type="button" data-retake class="{{ $btn }} bg-white text-slate-800 border-slate-300" hidden>Ulangi</button>
                    </div>
                </div>
                <button type="submit" class="{{ $btn }} w-full bg-rose-700 text-white border-rose-700">Kirim foto bukti</button>
            </form>
        </section>
    @endforeach

    @if(! $duty['open'] && ! $duty['close'])
        <div class="rounded-2xl border border-slate-200 bg-white p-5 text-sm text-slate-700">
            Hari ini Anda tidak bertugas buka atau tutup tempat usaha. Tugas buka untuk shift paling awal, tugas tutup untuk shift paling akhir di cabang yang mengaktifkan fitur ini.
        </div>
    @endif

    @foreach(['open' => 'buka', 'close' => 'tutup'] as $type => $word)
        @php $shift = $duty[$type]; $check = $checks[$type] ?? null; @endphp
        @continue(! $shift)
        <section class="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5 space-y-4" aria-labelledby="duty-{{ $type }}">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h2 id="duty-{{ $type }}" class="text-lg font-bold text-slate-900 m-0">Laporan {{ $word }} tempat usaha</h2>
                    <p class="text-sm text-slate-600 m-0">{{ $shift->branch?->name }} · shift {{ $shift->start_at->timezone('Asia/Jakarta')->format('H:i') }}–{{ $shift->end_at->timezone('Asia/Jakarta')->format('H:i') }}</p>
                </div>
                @if($check && $check->submitted_at)
                    <span class="shrink-0 px-2.5 py-1 rounded-lg border text-xs font-bold {{ $badge($check->ai_status) }}">{{ $check->aiLabel() }}</span>
                @endif
            </div>

            @if($check && $check->submitted_at && in_array($check->anomaly_status, ['none', 'resolved'], true) && $check->ai_status !== 'pending')
                <p class="text-sm text-slate-700 m-0">Terkirim {{ $check->submitted_at->timezone('Asia/Jakarta')->format('H:i') }} WIB oleh {{ $check->user?->name }}. {{ $check->ai_reason }}</p>
            @elseif($check && $check->ai_status === 'pending')
                <p class="text-sm text-slate-700 m-0">Terkirim {{ $check->submitted_at->timezone('Asia/Jakarta')->format('H:i') }} WIB. AI sedang memeriksa, muat ulang halaman ini sebentar lagi.</p>
            @else
                <form method="post" action="{{ route('store-checks.store', $type) }}" enctype="multipart/form-data" data-capture-form data-has-video class="space-y-5">
                    @csrf
                    <input type="hidden" name="shift_id" value="{{ $shift->id }}">

                    <div data-photo-step data-name="photo_lock" class="space-y-2">
                        <p class="text-sm font-semibold text-slate-900 m-0">1. Foto gembok {{ $type === 'close' ? 'setelah terkunci' : 'yang sudah dilepas/dibuka' }}</p>
                        <p class="text-xs text-slate-600 m-0">Dekatkan kamera sampai gembok dan kaitnya terlihat jelas.</p>
                        <video class="cap-video w-full max-h-72 rounded-xl bg-black object-cover" playsinline muted hidden></video>
                        <img class="cap-preview w-full max-h-72 rounded-xl border border-slate-300 object-cover" alt="Pratinjau foto gembok" hidden>
                        <input type="hidden" name="photo_lock" class="cap-input">
                        <div class="flex flex-wrap gap-2">
                            <button type="button" data-open class="{{ $btn }} bg-white text-slate-800 border-slate-300">Buka kamera</button>
                            <button type="button" data-shoot class="{{ $btn }} bg-emerald-700 text-white border-emerald-700" hidden>Jepret</button>
                            <button type="button" data-retake class="{{ $btn }} bg-white text-slate-800 border-slate-300" hidden>Ulangi</button>
                        </div>
                    </div>

                    <div data-photo-step data-name="photo_process" class="space-y-2">
                        <p class="text-sm font-semibold text-slate-900 m-0">2. Foto saat proses {{ $type === 'close' ? 'mengunci' : 'membuka' }}</p>
                        <p class="text-xs text-slate-600 m-0">Tangan dan pintu/rolling door terlihat dalam satu foto.</p>
                        <video class="cap-video w-full max-h-72 rounded-xl bg-black object-cover" playsinline muted hidden></video>
                        <img class="cap-preview w-full max-h-72 rounded-xl border border-slate-300 object-cover" alt="Pratinjau foto proses" hidden>
                        <input type="hidden" name="photo_process" class="cap-input">
                        <div class="flex flex-wrap gap-2">
                            <button type="button" data-open class="{{ $btn }} bg-white text-slate-800 border-slate-300">Buka kamera</button>
                            <button type="button" data-shoot class="{{ $btn }} bg-emerald-700 text-white border-emerald-700" hidden>Jepret</button>
                            <button type="button" data-retake class="{{ $btn }} bg-white text-slate-800 border-slate-300" hidden>Ulangi</button>
                        </div>
                    </div>

                    <div data-video-step class="space-y-2">
                        <p class="text-sm font-semibold text-slate-900 m-0">3. Video {{ $type === 'close' ? 'mengunci' : 'membuka' }} (maks. 20 detik)</p>
                        <p class="text-xs text-slate-600 m-0">{{ $type === 'close' ? 'Rekam dari menutup pintu sampai gembok ditekan dan ditarik untuk dicek.' : 'Rekam dari membuka gembok sampai pintu terbuka dan masuk tempat usaha.' }}</p>
                        <video class="rec-live w-full max-h-72 rounded-xl bg-black object-cover" playsinline muted hidden></video>
                        <video class="rec-preview w-full max-h-72 rounded-xl bg-black" playsinline controls hidden></video>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" data-rec-open class="{{ $btn }} bg-white text-slate-800 border-slate-300">Buka kamera</button>
                            <button type="button" data-rec-start class="{{ $btn }} bg-rose-700 text-white border-rose-700" hidden>Mulai rekam</button>
                            <button type="button" data-rec-stop class="{{ $btn }} bg-slate-900 text-white border-slate-900" hidden>Berhenti</button>
                            <button type="button" data-rec-retake class="{{ $btn }} bg-white text-slate-800 border-slate-300" hidden>Rekam ulang</button>
                        </div>
                    </div>

                    <p class="cap-status text-sm text-slate-700 m-0" role="status" aria-live="polite"></p>
                    <button type="submit" class="{{ $btn }} w-full bg-emerald-700 text-white border-emerald-700">Kirim laporan {{ $word }}</button>
                </form>
            @endif

            @if($check && $check->isAnomaly())
                <p class="text-sm font-semibold text-rose-800 m-0">Status anomali: {{ $check->anomalyLabel() }}</p>
            @endif
        </section>
    @endforeach
</div>
@endsection

@push('scripts')
<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
(function () {
    const constraints = { video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 } }, audio: false };
    const stopStream = (v) => { if (v && v.srcObject) { v.srcObject.getTracks().forEach(t => t.stop()); v.srcObject = null; } };
    const say = (form, msg) => { const el = form.querySelector('.cap-status'); if (el) el.textContent = msg; };

    document.querySelectorAll('[data-photo-step]').forEach((step) => {
        const video = step.querySelector('.cap-video'), img = step.querySelector('.cap-preview'), input = step.querySelector('.cap-input');
        const open = step.querySelector('[data-open]'), shoot = step.querySelector('[data-shoot]'), retake = step.querySelector('[data-retake]');
        open.addEventListener('click', async () => {
            try {
                video.srcObject = await navigator.mediaDevices.getUserMedia(constraints);
                video.hidden = false; img.hidden = true;
                video.play().catch(() => {}); open.hidden = true; shoot.hidden = false; retake.hidden = true;
            } catch (e) { alert('Kamera tidak bisa dibuka. Izinkan akses kamera di browser (buka lewat Chrome/Safari, bukan dari link WhatsApp).'); }
        });
        shoot.addEventListener('click', () => {
            const c = document.createElement('canvas');
            const scale = Math.min(1, 1280 / (video.videoWidth || 1280));
            c.width = Math.round((video.videoWidth || 640) * scale); c.height = Math.round((video.videoHeight || 480) * scale);
            c.getContext('2d').drawImage(video, 0, 0, c.width, c.height);
            input.value = c.toDataURL('image/jpeg', 0.82);
            img.src = input.value; img.hidden = false; video.hidden = true; stopStream(video);
            shoot.hidden = true; retake.hidden = false;
        });
        retake.addEventListener('click', () => { input.value = ''; open.click(); });
    });

    document.querySelectorAll('[data-video-step]').forEach((step) => {
        const live = step.querySelector('.rec-live'), preview = step.querySelector('.rec-preview');
        const open = step.querySelector('[data-rec-open]'), start = step.querySelector('[data-rec-start]');
        const stop = step.querySelector('[data-rec-stop]'), retake = step.querySelector('[data-rec-retake]');
        let recorder = null, chunks = [], timer = null;
        step.closest('form').recordedBlob = null;
        const pickType = () => ['video/mp4', 'video/webm;codecs=vp8', 'video/webm'].find(t => window.MediaRecorder && MediaRecorder.isTypeSupported(t)) || '';
        open.addEventListener('click', async () => {
            try {
                live.srcObject = await navigator.mediaDevices.getUserMedia(constraints);
                live.hidden = false; preview.hidden = true;
                live.play().catch(() => {}); open.hidden = true; start.hidden = false; retake.hidden = true;
            } catch (e) { alert('Kamera tidak bisa dibuka. Izinkan akses kamera di browser.'); }
        });
        start.addEventListener('click', () => {
            if (!window.MediaRecorder) { alert('Browser ini belum bisa merekam video. Pakai Chrome atau Safari terbaru.'); return; }
            chunks = [];
            const type = pickType();
            recorder = new MediaRecorder(live.srcObject, type ? { mimeType: type, videoBitsPerSecond: 1200000 } : undefined);
            recorder.addEventListener('dataavailable', (e) => { if (e.data && e.data.size) chunks.push(e.data); });
            recorder.addEventListener('stop', () => {
                const blob = new Blob(chunks, { type: recorder.mimeType || 'video/webm' });
                step.closest('form').recordedBlob = blob;
                preview.addEventListener('loadeddata', () => { try { preview.currentTime = 0.05; } catch (e) {} }, { once: true });
                preview.src = URL.createObjectURL(blob); preview.hidden = false; live.hidden = true; stopStream(live);
                stop.hidden = true; retake.hidden = false; clearTimeout(timer);
            });
            recorder.start(1000);
            start.hidden = true; stop.hidden = false;
            timer = setTimeout(() => { if (recorder && recorder.state === 'recording') recorder.stop(); }, 20000);
        });
        stop.addEventListener('click', () => { if (recorder && recorder.state === 'recording') recorder.stop(); });
        retake.addEventListener('click', () => { step.closest('form').recordedBlob = null; open.click(); });
    });

    document.querySelectorAll('form[data-capture-form]').forEach((form) => {
        form.addEventListener('submit', async (ev) => {
            const missing = [...form.querySelectorAll('.cap-input')].some(i => !i.value);
            if (missing) { ev.preventDefault(); alert('Jepret semua foto yang diminta dulu.'); return; }
            if (!form.hasAttribute('data-has-video')) return; // foto bukti: kirim biasa
            ev.preventDefault();
            if (!form.recordedBlob) { alert('Rekam videonya dulu.'); return; }
            const fd = new FormData(form);
            const ext = (form.recordedBlob.type || '').includes('mp4') ? 'mp4' : 'webm';
            fd.append('video', form.recordedBlob, 'video.' + ext);
            const btn = form.querySelector('button[type=submit]');
            btn.disabled = true; say(form, 'Mengirim laporan…');
            try {
                const res = await fetch(form.action, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' }, credentials: 'same-origin' });
                if (res.redirected || res.ok) { window.location.href = res.url || window.location.href; return; }
                say(form, res.status === 422 ? 'Laporan ditolak: periksa foto/video lalu kirim ulang.' : 'Gagal mengirim (kode ' + res.status + '). Coba lagi.');
            } catch (e) { say(form, 'Koneksi terputus. Coba kirim lagi.'); }
            btn.disabled = false;
        });
    });
})();
</script>
@endpush
