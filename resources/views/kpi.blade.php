@extends('layouts.app')
@section('title', 'KPI')

@php
    $input = 'w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-sm font-semibold text-slate-900 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600';
    $label = 'block text-xs font-bold text-slate-800 mb-1';
    $toneLabel = fn ($v) => $v === null ? 'belum ada data' : ($v >= 85 ? 'baik' : ($v >= 70 ? 'cukup' : 'perlu perhatian'));
    $fmt = fn ($v) => $v === null ? '–' : number_format((float) $v, 1, ',', '.');
    $tone = fn ($v) => $v === null ? 'bg-slate-100 text-slate-500' : ($v >= 85 ? 'bg-emerald-100 text-emerald-800' : ($v >= 70 ? 'bg-amber-100 text-amber-800' : 'bg-rose-100 text-rose-800'));
    $agentBadge = fn (string $state) => match ($state) {
        'online' => ['Online', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
        'paused' => ['Dijeda', 'bg-amber-50 text-amber-800 border-amber-200'],
        'offline' => ['Offline', 'bg-rose-50 text-rose-700 border-rose-200'],
        default => ['Belum terpasang', 'bg-slate-100 text-slate-500 border-slate-200'],
    };
    $selectCompact = 'h-9 px-3 bg-white border border-slate-200 rounded-xl text-xs font-semibold text-slate-800 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600 cursor-pointer';
@endphp

@section('content')
<div class="flex flex-col gap-6">
    <div class="pb-3 border-b border-slate-200/80 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">KPI {{ $staff ? 'Karyawan' : 'Saya' }}</h1>
            <p class="text-sm text-slate-600 mt-1">Periode <strong>{{ $periodLabel }}</strong></p>
        </div>

        @if($staff)
            <div class="flex flex-wrap items-center gap-2">
                @if($headOffice)
                    <a
                        href="{{ route('kpi.categories') }}"
                        class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white hover:bg-slate-50 text-slate-800 border border-slate-200 text-xs font-bold shadow-2xs transition-colors"
                    >
                        <span>Kategori Aplikasi &amp; Website</span>
                    </a>
                @endif
                <a
                    href="{{ route('kpi.index', array_merge(request()->query(), ['refresh' => 1])) }}"
                    class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 text-xs font-bold transition-colors"
                    title="Ambil data terbaru langsung dari server Time Tracking"
                >
                    <span>Segarkan Data Tracker</span>
                </a>
            </div>
        @endif
    </div>

    @unless($result['tracker'])
        <p class="text-xs font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-3.5 py-2.5 m-0">Data aktivitas komputer belum tersedia (server Time Tracking belum tersambung). Skor saat ini hanya dari presensi.</p>
    @endunless

    @if(! $staff)
        <form method="get" action="{{ route('kpi.index') }}" class="order-last grid grid-cols-1 sm:flex sm:flex-wrap items-end gap-3 bg-white rounded-2xl border border-slate-200 p-4">
            <div>
                <label for="kpi-month" class="{{ $label }}">Periode</label>
                <input id="kpi-month" type="month" name="month" value="{{ $month }}" class="{{ $input }}">
            </div>
            <button type="submit" class="h-10 px-4 rounded-xl bg-white hover:bg-slate-50 active:bg-slate-100 text-slate-800 text-sm font-bold border border-slate-300 cursor-pointer">Tampilkan</button>
        </form>
    @endif

    @if(! $staff)
        @php $me = $result['rows'][0] ?? null; @endphp
        @if($me)
            <section aria-labelledby="kpi-me" class="bg-white rounded-2xl border border-slate-200 p-5 space-y-5">
                <div class="flex items-end justify-between gap-4">
                    <div>
                        <h2 id="kpi-me" class="text-sm font-bold text-slate-700 m-0">Skor periode ini</h2>
                        <p class="text-5xl font-extrabold text-slate-900 tabular-nums leading-none mt-2">{{ $fmt($me['score']) }}</p>
                    </div>
                    <div class="flex flex-col items-end gap-2">
                        <span class="px-2.5 py-1 rounded-lg text-sm font-bold {{ $tone($me['score']) }}">{{ $toneLabel($me['score']) }}</span>
                        <a href="{{ route('kpi.show', ['userId' => $me['user_id'], 'month' => $month]) }}" class="text-xs font-bold text-emerald-700 hover:text-emerald-800 hover:underline">
                            Lihat Rincian &amp; Log Aktivitas &rarr;
                        </a>
                    </div>
                </div>
                <dl class="space-y-3">
                    @php
                        $computerDetail = $me['active_hours'] !== null
                            ? implode(' · ', array_filter([
                                $fmt($me['active_hours']) . ' jam aktif',
                                $me['productive_pct'] !== null ? $fmt($me['productive_pct']) . '% produktif' : null,
                                $me['keystrokes'] !== null ? number_format($me['keystrokes'], 0, ',', '.') . ' ketikan' : null,
                                $me['mouse_moves'] !== null ? number_format($me['mouse_moves'], 0, ',', '.') . ' gerak mouse' : null,
                            ]))
                            : 'tidak dipakai';
                        $socialDetail = ($me['social_replies'] ?? null)
                            ? $me['social_replies'] . ' balasan chat · ' . $me['social_points'] . ' poin · ' . $me['social_fast'] . ' dibalas <= 5 menit' . ($me['social_bonus'] > 0 ? ' · bonus +' . $fmt($me['social_bonus']) : '')
                            : 'belum ada balasan chat dari LRMsmm';
                    @endphp
                    @foreach([['attendance', 'Kehadiran', $me['present'] . ' masuk, ' . $me['alfa'] . ' alfa'], ['punctuality', 'Tepat waktu', $me['late'] . ' kali telat'], ['computer', 'Aktivitas komputer', $computerDetail], ['social', 'Balas chat cepat', $socialDetail]] as [$key, $name, $detail])
                        <div>
                            <div class="flex items-baseline justify-between gap-3 text-sm">
                                <dt class="font-bold text-slate-900">{{ $name }} <span class="font-medium text-slate-600">({{ $weights[$key] }}%)</span></dt>
                                <dd class="font-bold tabular-nums text-slate-900 m-0">{{ $fmt($me['parts'][$key]) }}</dd>
                            </div>
                            <div class="mt-1.5 h-2 rounded-full bg-slate-100 overflow-hidden" aria-hidden="true">
                                <div class="h-full rounded-full bg-emerald-700" style="width: {{ (int) round($me['parts'][$key] ?? 0) }}%"></div>
                            </div>
                            <p class="text-xs text-slate-600 mt-1 m-0">{{ $detail }}</p>
                            @if($key === 'computer' && (! empty($me['top_apps']) || ! empty($me['top_websites'])))
                                <div class="mt-1.5 flex flex-wrap gap-1.5">
                                    @foreach(array_slice($me['top_apps'], 0, 3) as $app)
                                        @php
                                            $appBadge = match ($app['category']) {
                                                'productive' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
                                                'unproductive' => 'bg-rose-50 text-rose-800 border-rose-200',
                                                default => 'bg-slate-100 text-slate-700 border-slate-200',
                                            };
                                        @endphp
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-md border text-[11px] font-semibold {{ $appBadge }}">{{ $app['app_name'] }}</span>
                                    @endforeach
                                    @foreach(array_slice($me['top_websites'] ?? [], 0, 3) as $site)
                                        @php
                                            $siteBadge = match ($site['category']) {
                                                'productive' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
                                                'unproductive' => 'bg-rose-50 text-rose-800 border-rose-200',
                                                default => 'bg-sky-50 text-sky-800 border-sky-200',
                                            };
                                        @endphp
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-md border text-[11px] font-semibold {{ $siteBadge }}">{{ $site['domain'] }}</span>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endforeach
                </dl>
                <p class="text-xs text-slate-600 leading-relaxed m-0">Lembur {{ $fmt($me['overtime_hours']) }} jam, izin/sakit/cuti {{ $me['leave'] }} hari (tidak mengurangi skor). Komponen tanpa data tidak dihitung dan bobotnya dibagi ke komponen lain.</p>
            </section>
        @else
            <p class="bg-white rounded-2xl border border-slate-200 p-6 text-center text-sm text-slate-600">Belum ada jadwal di periode ini, jadi skor belum bisa dihitung.</p>
        @endif
    @else
    <p class="text-sm text-slate-600 -mt-3">Skor 0-100 = kehadiran {{ $weights['attendance'] }}% + tepat waktu {{ $weights['punctuality'] }}% + aktivitas komputer {{ $weights['computer'] }}% + balas chat cepat {{ $weights['social'] ?? 30 }}%, ditambah bonus balas cepat sampai +10 (maksimal skor 100), dikurangi {{ \App\Support\Rules::int('store_check_kpi_penalty') }} poin untuk setiap anomali buka/tutup tempat usaha yang tidak dibuktikan (maksimal −20). Komponen tanpa data tidak dihitung dan bobotnya dibagi ke komponen lain.</p>

    @if($staff)
        @foreach([['Per brand', $result['brands']], ['Per cabang', $result['branches']]] as [$title, $groups])
            @if(count($groups) > 1 || $title === 'Per cabang')
                <section>
                    <h2 class="text-sm font-extrabold text-slate-800 mb-2">{{ $title }}</h2>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach($groups as $g)
                            <div class="bg-white rounded-2xl border border-slate-200 p-4">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="font-bold text-slate-900 text-sm">{{ $g['name'] }}</div>
                                    <span class="px-2 py-0.5 rounded-lg text-sm font-extrabold tabular-nums {{ $tone($g['score']) }}">{{ $fmt($g['score']) }}</span>
                                </div>
                                <div class="mt-2 text-[11px] text-slate-600 tabular-nums">
                                    {{ $g['employees'] }} karyawan · {{ $g['present'] }} hari masuk · {{ $g['alfa'] }} alfa · {{ $g['late'] }} telat · {{ $fmt($g['overtime_hours']) }} jam lembur · {{ $fmt($g['active_hours']) }} jam aktif komputer
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
        @endforeach
    @endif

    <div class="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
        <div class="p-4 sm:p-5 border-b border-slate-100 bg-slate-50/40">
            <form method="get" action="{{ route('kpi.index') }}" class="space-y-3">
                <div class="flex flex-wrap items-center gap-2.5">
                    <div class="relative flex-1 min-w-[220px] max-w-md">
                        <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-400">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                            </svg>
                        </div>
                        <input
                            type="search"
                            name="search"
                            value="{{ $search }}"
                            placeholder="Cari nama karyawan, jabatan, atau cabang..."
                            data-table-search
                            class="w-full h-9 pl-11 pr-3 bg-white border border-slate-200 rounded-xl text-xs sm:text-sm text-slate-900 placeholder:text-slate-400 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600 font-medium"
                        >
                    </div>

                    <div>
                        <input id="kpi-month" type="month" name="month" value="{{ $month }}" aria-label="Periode" class="{{ $selectCompact }}">
                    </div>

                    @if($headOffice)
                        <div class="min-w-[175px]">
                            <x-searchable-select
                                name="brand_id"
                                id="kpi-brand"
                                size="sm"
                                :value="$brandId ?: ''"
                                :options="$brands->map(fn($b) => ['value' => (string)$b->id, 'label' => $b->name, 'sublabel' => $b->code ?? ''])"
                                :asyncUrl="route('lookups.brands')"
                                clearValue="0"
                                placeholder="Semua brand"
                                searchPlaceholder="Cari brand..."
                            />
                        </div>
                    @endif

                    @if($staff && $branches->count() > 1)
                        <div class="min-w-[205px]">
                            <x-searchable-select
                                name="branch_id"
                                id="kpi-branch"
                                size="sm"
                                :value="$branchId ?: ''"
                                :options="$branches->map(fn($b) => ['value' => (string)$b->id, 'label' => $b->name, 'sublabel' => $b->brand?->name ?? ($b->code ?? '')])"
                                :asyncUrl="route('lookups.branches', ['exclude_test' => 1])"
                                clearValue="0"
                                placeholder="Semua cabang"
                                searchPlaceholder="Cari cabang..."
                            />
                        </div>
                    @endif

                    <select name="score_band" aria-label="Filter rentang skor" class="{{ $selectCompact }}">
                        <option value="all" @selected($scoreBand === 'all')>Semua Skor</option>
                        <option value="good" @selected($scoreBand === 'good')>Baik (&ge; 85)</option>
                        <option value="fair" @selected($scoreBand === 'fair')>Cukup (70 – 84,9)</option>
                        <option value="attention" @selected($scoreBand === 'attention')>Perlu Perhatian (&lt; 70)</option>
                        <option value="unscored" @selected($scoreBand === 'unscored')>Belum Dinilai</option>
                    </select>

                    <select name="tracker_status" aria-label="Filter status tracker" class="{{ $selectCompact }}">
                        <option value="all" @selected($trackerStatus === 'all')>Semua Aktivitas Komputer</option>
                        <option value="tracked" @selected($trackerStatus === 'tracked')>Sudah Ada Data Komputer</option>
                        <option value="untracked" @selected($trackerStatus === 'untracked')>Belum Ada Data Komputer</option>
                        <option value="online" @selected($trackerStatus === 'online')>Agent Online</option>
                        <option value="offline" @selected($trackerStatus === 'offline')>Agent Offline / Belum Terpasang</option>
                    </select>

                    <select name="sort" aria-label="Urutkan berdasarkan" class="{{ $selectCompact }}">
                        <option value="score_desc" @selected($sort === 'score_desc')>Skor Tertinggi</option>
                        <option value="score_asc" @selected($sort === 'score_asc')>Skor Terendah</option>
                        <option value="active_desc" @selected($sort === 'active_desc')>Jam Komputer Terbanyak</option>
                        <option value="name_asc" @selected($sort === 'name_asc')>Nama A–Z</option>
                    </select>

                    <button type="submit" class="h-9 px-4 rounded-xl bg-white hover:bg-slate-50 active:bg-slate-100 text-slate-800 text-xs sm:text-sm font-bold border border-slate-300 cursor-pointer shrink-0">Terapkan</button>

                    @if($search !== '' || $brandId || $branchId || $scoreBand !== 'all' || $trackerStatus !== 'all' || $sort !== 'score_desc')
                        <a href="{{ route('kpi.index', ['month' => $month]) }}" class="h-9 px-3 rounded-xl bg-white hover:bg-slate-100 text-slate-600 border border-slate-200 text-xs font-semibold inline-flex items-center shrink-0">
                            Reset
                        </a>
                    @endif
                </div>
            </form>
        </div>

        <div class="overflow-x-auto">
        <table class="table-stack w-full text-left text-sm text-slate-700">
            <thead class="bg-slate-50 text-xs font-bold text-slate-600">
                <tr>
                    <th scope="col" class="py-2.5 px-3">Nama &amp; Status Agent</th>
                    <th scope="col" class="py-2.5 px-3">Cabang</th>
                    <th scope="col" class="py-2.5 px-3 text-right">Masuk</th>
                    <th scope="col" class="py-2.5 px-3 text-right">Alfa</th>
                    <th scope="col" class="py-2.5 px-3 text-right">Telat</th>
                    <th scope="col" class="py-2.5 px-3 text-right">I/S/C</th>
                    <th scope="col" class="py-2.5 px-3 text-right">Lembur (jam)</th>
                    <th scope="col" class="py-2.5 px-3 text-right">Aktif komputer, Aplikasi &amp; Website</th>
                    <th scope="col" class="py-2.5 px-3 text-right">Kehadiran</th>
                    <th scope="col" class="py-2.5 px-3 text-right">Tepat waktu</th>
                    <th scope="col" class="py-2.5 px-3 text-right">Komputer</th>
                    <th scope="col" class="py-2.5 px-3 text-right">Balas chat</th>
                    <th scope="col" class="py-2.5 px-3 text-right">Skor</th>
                    <th scope="col" class="py-2.5 px-3 text-right">Rincian</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($paginator as $r)
                    @php [$agentText, $agentClass] = $agentBadge($r['agent_state'] ?? 'none'); @endphp
                    <tr class="hover:bg-slate-50/70 transition-colors">
                        <td class="py-2.5 px-3 font-semibold text-slate-900 stack-title">
                            <span class="flex items-baseline justify-between gap-3">
                                <span>
                                    <a href="{{ route('kpi.show', ['userId' => $r['user_id'], 'month' => $month]) }}" class="hover:text-emerald-700 hover:underline">
                                        {{ $r['name'] }}
                                    </a>
                                    @if($r['position'])
                                        <span class="block text-xs font-medium text-slate-600">{{ $r['position'] }} &middot; {{ $r['branch_name'] }}</span>
                                    @endif
                                    @if($result['tracker'])
                                        @if(! ($r['tracks_pc'] ?? true) && ($r['agent_state'] ?? 'none') === 'none')
                                            <span class="inline-flex items-center mt-1 px-1.5 py-0.5 rounded border text-[10px] font-bold bg-slate-100 text-slate-600 border-slate-200">
                                                Non-PC
                                            </span>
                                        @else
                                            <span class="inline-flex items-center mt-1 px-1.5 py-0.5 rounded border text-[10px] font-bold {{ $agentClass }}">
                                                {{ $agentText }}
                                            </span>
                                        @endif
                                    @endif
                                    <span class="sm:hidden block text-xs font-medium text-slate-700 tabular-nums mt-0.5">{{ $r['present'] }} masuk &middot; <span class="{{ $r['alfa'] ? 'text-rose-700 font-bold' : '' }}">{{ $r['alfa'] }} alfa</span> &middot; {{ $r['late'] }} telat @if($r['active_hours'] !== null)&middot; {{ $fmt($r['active_hours']) }} jam komputer @if($r['productive_pct'] !== null)<span>({{ $fmt($r['productive_pct']) }}% produktif)</span>@endif @endif @if($r['social_replies'] ?? null)&middot; {{ $r['social_replies'] }} balasan chat @endif</span>
                                    <a href="{{ route('kpi.show', ['userId' => $r['user_id'], 'month' => $month]) }}" class="sm:hidden inline-block mt-1 text-xs font-bold text-emerald-700 hover:underline">Detail KPI &amp; Log &rarr;</a>
                                </span>
                                <span class="sm:hidden px-2 py-0.5 rounded-lg font-extrabold tabular-nums {{ $tone($r['score']) }}">{{ $fmt($r['score']) }}</span>
                            </span>
                        </td>
                        <td class="hidden sm:table-cell py-2.5 px-3" data-label="Cabang"><span>{{ $r['branch_name'] }}<span class="block text-xs text-slate-600">{{ $r['brand_name'] }}</span></span></td>
                        <td class="hidden sm:table-cell py-2.5 px-3 text-right tabular-nums" data-label="Masuk">{{ $r['present'] }}</td>
                        <td class="hidden sm:table-cell py-2.5 px-3 text-right tabular-nums {{ $r['alfa'] ? 'text-rose-700 font-bold' : '' }}" data-label="Alfa">{{ $r['alfa'] }}</td>
                        <td class="hidden sm:table-cell py-2.5 px-3 text-right tabular-nums" data-label="Telat">{{ $r['late'] }}</td>
                        <td class="hidden sm:table-cell py-2.5 px-3 text-right tabular-nums" data-label="Izin/sakit/cuti">{{ $r['leave'] }}</td>
                        <td class="hidden sm:table-cell py-2.5 px-3 text-right tabular-nums" data-label="Lembur (jam)">{{ $fmt($r['overtime_hours']) }}</td>
                        <td class="hidden sm:table-cell py-2.5 px-3 text-right tabular-nums" data-label="Aktif komputer (jam)">
                            <span>{{ $fmt($r['active_hours']) }}</span>
                            @if($r['active_hours'] !== null && ($r['productive_pct'] !== null || $r['keystrokes'] !== null))
                                <span class="block text-[11px] font-medium text-slate-500">
                                    @if($r['productive_pct'] !== null)
                                        {{ $fmt($r['productive_pct']) }}% produktif
                                    @endif
                                    @if($r['keystrokes'] !== null)
                                        · {{ number_format($r['keystrokes'], 0, ',', '.') }} ketikan
                                    @endif
                                </span>
                            @endif
                            @if(! empty($r['top_apps']) || ! empty($r['top_websites']))
                                <span class="block text-[11px] text-slate-500 truncate max-w-[200px] ml-auto" title="{{ implode(', ', array_merge(array_column($r['top_apps'], 'app_name'), array_column($r['top_websites'] ?? [], 'domain'))) }}">
                                    {{ implode(', ', array_slice(array_merge(array_column($r['top_apps'], 'app_name'), array_column($r['top_websites'] ?? [], 'domain')), 0, 3)) }}
                                </span>
                            @endif
                        </td>
                        <td class="hidden sm:table-cell py-2.5 px-3 text-right tabular-nums" data-label="Kehadiran">{{ $fmt($r['parts']['attendance']) }}</td>
                        <td class="hidden sm:table-cell py-2.5 px-3 text-right tabular-nums" data-label="Tepat waktu">{{ $fmt($r['parts']['punctuality']) }}</td>
                        <td class="hidden sm:table-cell py-2.5 px-3 text-right tabular-nums" data-label="Komputer">{{ $fmt($r['parts']['computer']) }}</td>
                        <td class="hidden sm:table-cell py-2.5 px-3 text-right tabular-nums" data-label="Balas chat">{{ $fmt($r['parts']['social'] ?? null) }}</td>
                        <td class="hidden sm:table-cell py-2.5 px-3 text-right"><span class="px-2 py-0.5 rounded-lg font-extrabold tabular-nums {{ $tone($r['score']) }}">{{ $fmt($r['score']) }}</span>@if(($r['social_bonus'] ?? 0) > 0)<span class="block text-[11px] font-semibold text-emerald-700">+{{ $fmt($r['social_bonus']) }} balas cepat</span>@endif @if(($r['store_penalty'] ?? 0) > 0)<span class="block text-[11px] font-semibold text-rose-700">−{{ $fmt($r['store_penalty']) }} buka/tutup</span>@endif</td>
                        <td class="hidden sm:table-cell py-2.5 px-3 text-right whitespace-nowrap">
                            <a
                                href="{{ route('kpi.show', ['userId' => $r['user_id'], 'month' => $month]) }}"
                                class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 text-xs font-bold transition-colors"
                            >
                                Detail &amp; Log
                            </a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="14" class="stack-full py-8 px-3 text-center text-slate-600">Tidak ada data KPI yang cocok dengan filter atau pencarian pada periode ini.</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>

        <x-pagination :paginator="$paginator" />
    </div>
    @endif
</div>
@endsection
