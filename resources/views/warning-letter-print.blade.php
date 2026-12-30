@php
    /** @var \App\Models\WarningLetter $letter */
    $emp = $letter->employee;
    $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 1, ',', '.'), '0'), ',');
    $detail = $letter->kpi_detail ?? [];
    $level = ['SP1' => 'Pertama', 'SP2' => 'Kedua', 'SP3' => 'Ketiga (Terakhir)'][$letter->type] ?? $letter->type;
@endphp
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $letter->isDraft() ? 'DRAF ' : '' }}{{ $letter->type }} {{ $emp?->name }} · HR Group</title>
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    @vite(['resources/css/app.css'])
    <style nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        @page { size: A4; margin: 18mm 18mm 20mm; }
        .sheet { padding: 40px 36px; }
        .reason-lines { white-space: pre-line; }
        @media print { .no-print { display: none !important; } body { background: #fff !important; } .sheet { box-shadow: none !important; border: 0 !important; margin: 0 !important; padding: 0 !important; } }
    </style>
</head>
<body class="bg-slate-100 text-slate-900 antialiased">
    <div class="no-print max-w-3xl mx-auto px-4 pt-4 flex flex-wrap items-center justify-between gap-2">
        <p class="text-xs text-slate-600 m-0">
            @if($letter->isDraft())
                <strong class="text-amber-700">Draf usulan</strong>, belum terbit dan belum terlihat oleh karyawan.
            @else
                Cetak atau simpan sebagai PDF untuk ditandatangani.
            @endif
        </p>
        <button type="button" id="btn-print" class="px-4 py-2 rounded-xl bg-emerald-700 text-white text-xs font-bold">Cetak / Simpan PDF</button>
    </div>

    <main class="sheet max-w-3xl mx-auto my-4 bg-white border border-slate-200 shadow-sm rounded-xl px-8 py-10 text-[13.5px] leading-relaxed">
        @if($letter->isDraft())
            <p class="mb-4 px-3 py-2 rounded-lg bg-amber-50 border border-amber-200 text-amber-900 text-xs font-bold text-center">DRAF · BELUM DITERBITKAN</p>
        @endif

        <header class="flex items-center justify-between border-b-2 border-slate-900 pb-3 mb-6">
            <img src="{{ asset('images/logo-hr-group.png') }}" alt="HR Group" class="h-9 w-auto">
            <div class="text-right text-[11px] text-slate-600 leading-snug">
                <p class="m-0 font-bold text-slate-900">HR Group</p>
                <p class="m-0">Human Resources &amp; General Affairs</p>
            </div>
        </header>

        <h1 class="text-center text-lg font-extrabold tracking-wide m-0">SURAT PERINGATAN {{ strtoupper($level) }}</h1>
        <p class="text-center m-0 mb-6">Nomor: {{ $letter->isDraft() ? '(diisi saat diterbitkan)' : $letter->letter_number }}</p>

        <p class="m-0 mb-2">Diberikan kepada:</p>
        <table class="mb-5 ml-2">
            <tr><td class="pr-4 py-0.5">Nama</td><td>: <strong>{{ $emp?->name }}</strong></td></tr>
            <tr><td class="pr-4 py-0.5">Jabatan</td><td>: {{ $emp?->position?->name ?? '-' }}</td></tr>
            <tr><td class="pr-4 py-0.5">Cabang</td><td>: {{ $emp?->branch?->name ?? '-' }}{{ $emp?->branch?->brand ? ' (' . $emp->branch->brand->name . ')' : '' }}</td></tr>
        </table>

        @if($letter->isFromKpi())
            <p class="m-0 mb-3">
                Berdasarkan penilaian kinerja (KPI) periode <strong>{{ $periodLabel }}</strong>, skor KPI Saudara/i adalah
                <strong>{{ $fmt($letter->kpi_score) }}</strong>, di bawah batas minimal <strong>{{ $fmt($threshold) }}</strong> yang berlaku di perusahaan.
                Rincian penilaiannya sebagai berikut:
            </p>

            <table class="w-full border border-slate-300 text-[12.5px] mb-4">
                <thead class="bg-slate-100">
                    <tr>
                        <th scope="col" class="text-left border border-slate-300 px-2 py-1.5">Komponen</th>
                        <th scope="col" class="text-center border border-slate-300 px-2 py-1.5">Bobot</th>
                        <th scope="col" class="text-center border border-slate-300 px-2 py-1.5">Nilai</th>
                        <th scope="col" class="text-left border border-slate-300 px-2 py-1.5">Keterangan</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($detail as $d)
                        <tr>
                            <td class="border border-slate-300 px-2 py-1.5 font-semibold">{{ $d['label'] }}</td>
                            <td class="border border-slate-300 px-2 py-1.5 text-center">{{ $d['score'] === null ? '-' : $d['weight'] }}</td>
                            <td class="border border-slate-300 px-2 py-1.5 text-center font-bold {{ $d['score'] !== null && $d['score'] < $threshold ? 'text-rose-700' : '' }}">{{ $d['score'] === null ? '-' : $fmt($d['score']) }}</td>
                            <td class="border border-slate-300 px-2 py-1.5">{{ ucfirst($d['note']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="bg-slate-50">
                        <td class="border border-slate-300 px-2 py-1.5 font-extrabold" colspan="2">Skor KPI akhir</td>
                        <td class="border border-slate-300 px-2 py-1.5 text-center font-extrabold text-rose-700">{{ $fmt($letter->kpi_score) }}</td>
                        <td class="border border-slate-300 px-2 py-1.5">Batas minimal {{ $fmt($threshold) }}</td>
                    </tr>
                </tbody>
            </table>

            @php
                $extra = collect(explode("\n", (string) $letter->reason))
                    ->filter(fn ($l) => str_starts_with($l, '- Bonus') || str_starts_with($l, '- Laporan') || str_starts_with($l, 'Komponen terendah'))
                    ->map(fn ($l) => ltrim($l, '- '));
            @endphp
            @if($extra->isNotEmpty())
                <ul class="m-0 mb-4 pl-5 list-disc">
                    @foreach($extra as $l)
                        <li>{{ $l }}</li>
                    @endforeach
                </ul>
            @endif
            <p class="m-0 mb-4 text-[12px] text-slate-600">Skor dihitung dari bobot komponen yang memiliki data; komponen bertanda "-" tidak dihitung dan tidak menurunkan skor.</p>
        @else
            <p class="m-0 mb-1 font-semibold">Alasan:</p>
            <p class="m-0 mb-4 reason-lines">{{ $letter->reason }}</p>
        @endif

        <p class="m-0 mb-3">
            Dengan surat ini perusahaan memberikan <strong>Surat Peringatan {{ $level }}</strong> dan meminta Saudara/i memperbaiki kinerja,
            terutama pada komponen dengan nilai terendah di atas, pada periode berikutnya.
            @if($letter->type === 'SP3')
                Ini adalah peringatan terakhir. Pelanggaran atau kinerja di bawah standar selama surat ini berlaku dapat berakibat pemutusan hubungan kerja sesuai peraturan perusahaan.
            @else
                Bila selama masa berlaku surat ini kinerja tidak membaik atau terjadi pelanggaran lain, perusahaan dapat memberikan surat peringatan tingkat berikutnya.
            @endif
        </p>
        <p class="m-0 mb-8">
            Surat peringatan ini berlaku selama {{ \App\Models\WarningLetter::DEFAULT_VALID_MONTHS }} bulan,
            @if($letter->isDraft())
                terhitung sejak tanggal diterbitkan.
            @else
                sejak {{ $letter->letter_date->translatedFormat('j F Y') }} sampai {{ $letter->valid_until->translatedFormat('j F Y') }}.
            @endif
            Karyawan berhak memberikan tanggapan tertulis kepada HR paling lambat 3 hari kerja setelah menerima surat ini.
        </p>

        <p class="m-0 mb-10">{{ $letter->isDraft() ? '................., ...........' : 'Jakarta, ' . $letter->letter_date->translatedFormat('j F Y') }}</p>

        <div class="grid grid-cols-2 gap-8 text-center">
            <div>
                <p class="m-0">Diterbitkan oleh,</p>
                <div class="h-20"></div>
                <p class="m-0 font-bold border-t border-slate-400 pt-1 mx-6">HR &amp; General Affairs</p>
            </div>
            <div>
                <p class="m-0">Diterima oleh,</p>
                <div class="h-20"></div>
                <p class="m-0 font-bold border-t border-slate-400 pt-1 mx-6">{{ $emp?->name }}</p>
            </div>
        </div>
    </main>

    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        document.getElementById('btn-print').addEventListener('click', () => window.print());
    </script>
</body>
</html>
