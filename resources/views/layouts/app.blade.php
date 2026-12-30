<!doctype html>
<html lang="id" class="h-full bg-slate-50 antialiased">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="device-token" content="{{ request()->cookie('hrd_device') }}">
    <meta name="theme-color" content="#047857">
    <title>@yield('title', 'HR Group') · HR Group Enterprise</title>

    {{-- Favicon & Official App Icons --}}
    <link rel="icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('images/favicon-32x32.png') }}">
    <link rel="icon" type="image/png" sizes="16x16" href="{{ asset('images/favicon-16x16.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('images/apple-touch-icon.png') }}">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        @media print {
            #app-sidebar, header, footer, #toast-container, #mobile-sidebar-backdrop, .no-print, [data-open-modal] {
                display: none !important;
            }
            body, html {
                background: #ffffff !important;
                margin: 0 !important;
                padding: 0 !important;
            }
            main {
                padding: 0 !important;
                margin: 0 !important;
                overflow: visible !important;
                max-width: 100% !important;
            }
            .min-h-screen {
                min-height: auto !important;
            }
        }
    </style>
    @stack('styles')
</head>
<body class="h-full text-slate-800 font-sans selection:bg-emerald-500 selection:text-white">

    {{-- Floating Toast Notification Container (Global) --}}
    <div id="toast-container" class="fixed top-5 right-5 z-50 flex flex-col gap-3 max-w-sm sm:max-w-md w-full pointer-events-none px-4 sm:px-0 print:hidden" aria-live="polite">
        {{-- Flash Notifikasi Sukses --}}
        @if(session('ok'))
            <div id="flash-success" role="status" class="toast-item pointer-events-auto relative overflow-hidden rounded-2xl bg-white/95 backdrop-blur-md border border-emerald-200/90 p-4 text-emerald-950 shadow-xl shadow-emerald-950/10 flex items-start justify-between gap-3 transform transition-all duration-300 translate-x-0 opacity-100" data-toast-type="success" data-duration="5000">
                <div class="flex items-start gap-3">
                    <span class="w-8 h-8 rounded-xl bg-emerald-600 text-white flex items-center justify-center shrink-0">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"></path></svg>
                    </span>
                    <div class="space-y-0.5">
                        <h4 class="text-xs font-bold text-emerald-800 uppercase tracking-wider m-0">Operasi Berhasil</h4>
                        <p class="text-xs font-medium text-slate-700 m-0 leading-relaxed">{{ session('ok') }}</p>
                    </div>
                </div>
                <button type="button" data-toast-close class="p-1 text-slate-500 hover:text-slate-700 rounded-lg hover:bg-slate-100 transition-colors cursor-pointer shrink-0" aria-label="Tutup notifikasi">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
                <div class="toast-progress absolute bottom-0 left-0 h-1 bg-emerald-600 w-full transition-all duration-100"></div>
            </div>
        @endif

        {{-- Flash Notifikasi Error Sesi / SSO --}}
        @if(session('error'))
            <div id="flash-error" role="alert" class="toast-item pointer-events-auto relative overflow-hidden rounded-2xl bg-white/95 backdrop-blur-md border border-rose-200/90 p-4 text-rose-950 shadow-xl shadow-slate-950/5 flex items-start justify-between gap-3 transform transition-all duration-300 translate-x-0 opacity-100" data-toast-type="error" data-duration="7000">
                <div class="flex items-start gap-3">
                    <span class="w-8 h-8 rounded-xl bg-rose-600 text-white flex items-center justify-center shrink-0">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                    </span>
                    <div class="space-y-0.5">
                        <h4 class="text-xs font-bold text-rose-800 uppercase tracking-wider m-0">Belum Bisa Diproses</h4>
                        <p class="text-xs font-medium text-slate-700 m-0 leading-relaxed">{{ session('error') }}</p>
                    </div>
                </div>
                <button type="button" data-toast-close class="p-1 text-slate-500 hover:text-slate-700 rounded-lg hover:bg-slate-100 transition-colors cursor-pointer shrink-0" aria-label="Tutup notifikasi">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
                <div class="toast-progress absolute bottom-0 left-0 h-1 bg-rose-600 w-full transition-all duration-100"></div>
            </div>
        @endif

        {{-- Flash Notifikasi Error / Validasi Form --}}
        @if(isset($errors) && $errors->any())
            <div id="flash-errors" role="alert" class="toast-item pointer-events-auto relative overflow-hidden rounded-2xl bg-white/95 backdrop-blur-md border border-rose-200/90 p-4 text-rose-950 shadow-xl shadow-slate-950/5 flex items-start justify-between gap-3 transform transition-all duration-300 translate-x-0 opacity-100" data-toast-type="error" data-duration="7000">
                <div class="flex items-start gap-3">
                    <span class="w-8 h-8 rounded-xl bg-rose-600 text-white flex items-center justify-center shrink-0">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                    </span>
                    <div class="space-y-1">
                        <h4 class="text-xs font-bold text-rose-800 uppercase tracking-wider m-0">Periksa Kembali Masukan Anda</h4>
                        <ul class="text-xs text-slate-700 space-y-0.5 list-disc pl-4 m-0 font-medium">
                            @foreach($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                </div>
                <button type="button" data-toast-close class="p-1 text-slate-500 hover:text-slate-700 rounded-lg hover:bg-slate-100 transition-colors cursor-pointer shrink-0" aria-label="Tutup notifikasi">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
                <div class="toast-progress absolute bottom-0 left-0 h-1 bg-rose-600 w-full transition-all duration-100"></div>
            </div>
        @endif
    </div>

@guest
    {{-- Tampilan Publik / Tamu (Login) --}}
    <div class="min-h-screen flex flex-col justify-between bg-slate-50">
        <header class="py-4 px-4 sm:px-6 border-b border-slate-200/80 bg-white print:hidden">
            <div class="max-w-6xl mx-auto flex items-center justify-between">
                <a href="{{ route('home') }}" class="inline-flex items-center gap-3 group">
                    <img src="{{ asset('images/logo-hr-group.png') }}" alt="HR Group" class="h-8 w-auto object-contain">
                    <span class="h-4 w-px bg-slate-200 hidden sm:inline-block"></span>
                    <span class="text-[10px] font-bold text-emerald-800 uppercase tracking-widest bg-emerald-50 px-2 py-0.5 rounded border border-emerald-200/60 hidden sm:inline-block">Enterprise HRIS</span>
                </a>

            </div>
        </header>

        <main class="flex-1 max-w-6xl w-full mx-auto p-4 sm:p-6 lg:p-8">
            @yield('content')
        </main>

        <footer class="py-5 border-t border-slate-200 text-center text-xs text-slate-500 print:hidden">
            &copy; {{ date('Y') }} HR Group &middot; Sistem Presensi & Penggajian Karyawan
        </footer>
    </div>
@endguest

@auth
    {{-- Tampilan Aplikasi Lengkap (Sidebar + Topbar + Content) --}}
    <div class="min-h-screen flex bg-slate-50">
        {{-- Mobile Overlay Backdrop --}}
        <div id="mobile-sidebar-backdrop" class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs z-40 hidden lg:hidden transition-opacity duration-200 print:hidden"></div>

        {{-- Sidebar Navigasi Desktop & Mobile Drawer (Sticky Viewport & Scroll Mandiri) --}}
        <aside id="app-sidebar" class="fixed inset-y-0 left-0 z-50 w-72 h-screen max-h-screen lg:sticky lg:top-0 bg-white text-slate-700 flex flex-col justify-between shrink-0 transform -translate-x-full lg:translate-x-0 transition-transform duration-200 ease-in-out border-r border-slate-200/90 shadow-xl lg:shadow-none print:hidden overflow-hidden">
            {{-- Bagian Atas: Logo Brand (Tetap di Atas) --}}
            <div class="p-5 border-b border-slate-100 flex items-center justify-between shrink-0">
                <a href="{{ route('home') }}" class="inline-flex items-center gap-2.5">
                    <img src="{{ asset('images/logo-hr-group.png') }}" alt="HR Group" class="h-7 w-auto object-contain">
                    <span class="text-[9px] font-extrabold text-emerald-800 uppercase tracking-wider bg-emerald-50 px-1.5 py-0.5 rounded border border-emerald-200/70">HRIS</span>
                </a>
                <button id="close-mobile-sidebar" class="lg:hidden p-1.5 rounded-lg text-slate-500 hover:text-slate-800 hover:bg-slate-100 transition-colors cursor-pointer" aria-label="Tutup menu">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>

            {{-- Daftar Menu Navigasi (Scrollable Mandiri Dinamis) --}}
            <nav class="flex-1 min-h-0 overflow-y-auto p-3.5 space-y-6 overscroll-contain" aria-label="Menu navigasi">
                {{-- Grup 1: Operasional Utama --}}
                <div>
                    <div class="px-3 mb-2 text-[10px] font-bold tracking-wider text-slate-500 uppercase">Operasional</div>
                    <div class="space-y-1">
                        <a href="{{ route('home') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('home') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                            <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"></path></svg>
                            <span>Beranda</span>
                        </a>
                        <a href="{{ route('attendance.today') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('attendance.today') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                            <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                            <span>Presensi Hari Ini</span>
                        </a>
                        <a href="{{ route('store-checks.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('store-checks.index') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                            <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path></svg>
                            <span>Buka/Tutup Tempat Usaha</span>
                        </a>
                        @if(\App\Support\Access::canReviewAttendance() || \App\Support\Access::manager())
                            <a href="{{ route('store-checks.admin') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('store-checks.admin') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"></path></svg>
                                <span>Rekap Buka/Tutup</span>
                            </a>
                        @endif
                        @if(auth()->user()->role === 'employee')
                            <a href="{{ route('shifts.calendar') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('shifts.calendar') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                                <span>Jadwal & Presensi Saya</span>
                            </a>
                            <a href="{{ route('shifts.exchanges') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('shifts.exchanges*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"></path></svg>
                                <span>Tukar Shift & Libur</span>
                            </a>
                        @endif
                        <a href="{{ route('leave') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('leave*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                            <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                            <span>Izin & Sakit</span>
                        </a>
                        <a href="{{ route('overtime.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('overtime*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                            <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                            <span>Lembur</span>
                        </a>
                        <a href="{{ route('kasbon.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('kasbon*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                            <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path></svg>
                            <span>Kasbon</span>
                        </a>
                        <a href="{{ route('kpi.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('kpi*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                            <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 12l3-3 3 3 4-4M8 21l4-4 4 4M3 4h18M4 4h16v12a1 1 0 01-1 1H5a1 1 0 01-1-1V4z"></path></svg>
                            <span>KPI</span>
                        </a>
                        @if(auth()->user()->role === 'employee')
                            <a href="{{ route('payroll.slip', auth()->id()) }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('payroll.slip*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                                <span>Slip Gaji Saya</span>
                            </a>
                        @endif
                    </div>
                </div>

                {{-- Grup 2: Manajemen Operasi (Admin, Manager, atau Capability Review Absensi) --}}
                @if(in_array(auth()->user()->role, ['admin', 'hr', 'manager', 'brand_admin']) || auth()->user()->hasCapability('attendance:review'))
                    <div>
                        <div class="px-3 mb-2 text-[10px] font-bold tracking-wider text-slate-500 uppercase">Manajemen Operasi</div>
                        <div class="space-y-1">
                            @if(in_array(auth()->user()->role, ['admin', 'manager', 'brand_admin']))
                                <a href="{{ route('shifts') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('shifts*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                    <span>Jadwal Shift</span>
                                </a>
                                <a href="{{ route('shifts.exchanges') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('shifts.exchanges*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"></path></svg>
                                    <span>Mutasi & Tukar Shift</span>
                                </a>
                            @endif
                            <a href="{{ route('attendance.review', ['view' => 'calendar']) }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('attendance.review*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"></path></svg>
                                <span>Tinjau Absensi</span>
                            </a>
                            <a href="{{ route('attendance.bulk') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('attendance.bulk*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"></path></svg>
                                <span>Koreksi Massal</span>
                            </a>
                            <a href="{{ route('attendance.recap') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('attendance.recap*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                                <span>Rekap Presensi</span>
                            </a>
                            <a href="{{ route('attendance.selfies') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('attendance.selfies*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 9a2 2 0 012-2h.93a2 2 0 001.664-.89l.812-1.22A2 2 0 0110.07 4h3.86a2 2 0 011.664.89l.812 1.22A2 2 0 0018.07 7H19a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z M15 13a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                                <span>Tinjau Selfie</span>
                            </a>
                            <a href="{{ route('notifications.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('notifications*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path></svg>
                                <span>Notifikasi</span>
                                @php $unreadNotif = \App\Support\AdminNotifier::unreadCount(); @endphp
                                @if($unreadNotif > 0)<span class="ml-auto px-1.5 py-0.5 rounded-md bg-rose-600 text-white text-[10px] font-bold tabular-nums" aria-label="{{ $unreadNotif }} belum dibaca">{{ $unreadNotif }}</span>@endif
                            </a>
                            @if(in_array(auth()->user()->role, ['admin', 'manager', 'brand_admin']))
                                <a href="{{ route('qr.page') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('qr.*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z"></path></svg>
                                    <span>QR Presensi (Kiosk)</span>
                                </a>
                            @endif
                        </div>
                    </div>
                @endif

                {{-- Grup: Hubungan Industrial (Super Admin & HR) --}}
                @if(in_array(auth()->user()->role, ['admin', 'hr', 'brand_admin']))
                    <div>
                        <div class="px-3 mb-2 text-[10px] font-bold tracking-wider text-slate-500 uppercase">Hubungan Industrial</div>
                        <div class="space-y-1">
                            <a href="{{ route('warning-letters.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('warning-letters*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                                <span>Surat Peringatan</span>
                            </a>
                        </div>
                    </div>
                @endif

                {{-- Grup 3: Talenta & Struktur (Super Admin & HR) --}}
                @if(in_array(auth()->user()->role, ['admin', 'hr']))
                    <div>
                        <div class="px-3 mb-2 text-[10px] font-bold tracking-wider text-slate-500 uppercase">Talenta & Struktur</div>
                        <div class="space-y-1">
                            <a href="{{ route('onboarding.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('onboarding*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"></path></svg>
                                <span>Onboarding Digital</span>
                            </a>
                            <a href="{{ route('org-chart.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('org-chart*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path></svg>
                                <span>Bagan Organisasi</span>
                            </a>
                            <a href="{{ route('contracts.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('contracts*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                                <span>Kontrak Kerja</span>
                            </a>
                            <a href="{{ route('master-settings.documents.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('master-settings.documents*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                                <span>Master Dokumen & E-Sign</span>
                            </a>
                        </div>
                    </div>
                @endif

                {{-- Grup 4: Administrasi & Finansial (Super Admin, HR, atau Granular Capabilities) --}}
                @if(in_array(auth()->user()->role, ['admin', 'hr', 'brand_admin']) || auth()->user()->hasCapability('employee:manage', 'payroll:manage'))
                    <div>
                        <div class="px-3 mb-2 text-[10px] font-bold tracking-wider text-slate-500 uppercase">Administrasi & Finansial</div>
                        <div class="space-y-1">
                            @if(in_array(auth()->user()->role, ['admin', 'hr', 'brand_admin']) || auth()->user()->hasCapability('employee:manage'))
                                <a href="{{ route('people') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('people*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"></path></svg>
                                    <span>Karyawan</span>
                                </a>
                            @endif

                            @if(in_array(auth()->user()->role, ['admin', 'hr']))
                                <a href="{{ route('branches.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('branches*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path></svg>
                                    <span>Cabang</span>
                                </a>
                                <a href="{{ route('brands.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('brands*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"></path></svg>
                                    <span>Brand</span>
                                </a>
                                <a href="{{ route('positions.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('positions*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 13.255A23.931 23.931 0 0112 15c-3.183 0-6.22-.62-9-1.745M16 6V4a2 2 0 00-2-2h-4a2 2 0 00-2 2v2m4 6h.01M5 20h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path></svg>
                                    <span>Jabatan</span>
                                </a>
                                <a href="{{ route('import') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('import*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12"></path></svg>
                                    <span>Impor Data</span>
                                </a>
                            @endif

                            @if(in_array(auth()->user()->role, ['admin', 'hr', 'brand_admin']) || auth()->user()->hasCapability('payroll:manage'))
                                <a href="{{ route('payroll.index') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('payroll*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                    <span>Payroll</span>
                                </a>
                            @endif

                            @if(in_array(auth()->user()->role, ['admin', 'hr']))
                                <a href="{{ route('settings') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('settings*') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path></svg>
                                    <span>Aturan & Kebijakan</span>
                                </a>
                                <a href="{{ route('audit') }}" class="flex items-center gap-3 px-3 py-2.5 rounded-xl text-sm transition-colors {{ request()->routeIs('audit') ? 'bg-emerald-50 text-emerald-800 border-l-2 border-emerald-600 font-bold' : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 font-medium' }}">
                                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                                    <span>Jejak Audit</span>
                                </a>
                            @endif
                        </div>
                    </div>
                @endif
            </nav>

            {{-- Bagian Bawah: Profil Pengguna & Keluar (Tetap Tersemat di Bawah Layar) --}}
            <div class="p-3.5 border-t border-slate-200/80 bg-slate-50/80 shrink-0">
                <a href="{{ route('people.show', auth()->id()) }}" title="Lihat Profil & Keamanan Akun" class="flex items-center justify-between p-2.5 rounded-xl bg-white hover:bg-slate-50 border border-slate-200 mb-2.5 shadow-2xs group transition-all">
                    <div class="flex items-center gap-2.5 overflow-hidden">
                        <div class="w-9 h-9 rounded-lg bg-emerald-100 group-hover:bg-emerald-200 text-emerald-800 flex items-center justify-center font-bold text-sm shrink-0 border border-emerald-200 transition-colors">
                            {{ strtoupper(substr(auth()->user()->name, 0, 2)) }}
                        </div>
                        <div class="truncate">
                            <span class="block text-xs font-bold text-slate-900 group-hover:text-emerald-700 truncate transition-colors">{{ auth()->user()->name }}</span>
                            @php
                                $roleBadge = [
                                    'admin' => ['label' => 'Super Admin', 'color' => 'bg-emerald-100 text-emerald-800 border-emerald-300'],
                                    'manager' => ['label' => 'Manager', 'color' => 'bg-amber-100 text-amber-800 border-amber-300'],
                                    'employee' => ['label' => 'Karyawan', 'color' => 'bg-sky-100 text-sky-800 border-sky-300']
                                ][auth()->user()->role] ?? ['label' => auth()->user()->role, 'color' => 'bg-slate-100 text-slate-700 border-slate-300'];
                            @endphp
                            <span class="inline-block px-1.5 py-0.5 rounded text-[10px] font-bold border {{ $roleBadge['color'] }}">
                                {{ $roleBadge['label'] }}
                            </span>
                        </div>
                    </div>
                    <svg class="w-4 h-4 text-slate-500 group-hover:text-emerald-600 transition-colors shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path></svg>
                </a>

                <form method="post" action="{{ route('logout') }}" class="w-full">
                    @csrf
                    <button class="w-full flex items-center justify-center gap-2 py-2 px-3 rounded-xl text-xs font-semibold text-rose-700 bg-white hover:bg-rose-50 hover:border-rose-300 transition-colors border border-rose-200 cursor-pointer shadow-2xs">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path></svg>
                        <span>Keluar Akun</span>
                    </button>
                </form>
            </div>
        </aside>

        {{-- Area Konten Utama --}}
        <div class="flex-1 flex flex-col min-w-0 overflow-hidden">
            {{-- Header Top Bar Desktop & Mobile --}}
            <header class="bg-white border-b border-slate-200/80 sticky top-0 z-30 shadow-xs print:hidden">
                <div class="px-4 sm:px-6 lg:px-8 min-h-[4rem] flex items-center justify-between gap-4">
                    <div class="flex items-center gap-3 min-w-0">
                        <button id="open-mobile-sidebar" type="button" class="lg:hidden -ml-2 inline-flex items-center gap-1.5 px-2 min-h-11 rounded-xl text-slate-700 hover:text-slate-900 hover:bg-slate-100 active:bg-slate-200 text-xs font-bold" aria-controls="app-sidebar">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
                            <span>Menu</span>
                        </button>

                        <div class="flex items-center gap-2 text-sm text-slate-500 min-w-0">
                            <span class="font-medium text-slate-500 hidden sm:inline">HR Group</span>
                            <span class="text-slate-300 hidden sm:inline">/</span>
                            <p class="text-sm sm:text-base font-bold text-slate-900 tracking-tight m-0 leading-tight truncate">@yield('title', 'Beranda')</p>
                        </div>
                    </div>

                    <div class="flex items-center gap-2.5">
                        {{-- Tombol Bantuan Pintasan Keyboard --}}
                        <button
                            type="button"
                            data-open-modal="modal-keyboard-shortcuts"
                            class="hidden sm:inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold border border-slate-200/80 transition-colors cursor-pointer"
                            title="Panduan Pintasan Keyboard (Tekan ?)"
                        >
                            <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4"></path></svg>
                            <span>Pintasan</span>
                            <kbd class="px-1 py-0.2 bg-white text-[10px] font-mono text-slate-500 rounded border border-slate-200 font-bold">?</kbd>
                        </button>

            
                        <span class="hidden sm:inline text-xs font-bold bg-emerald-50 text-emerald-800 border border-emerald-200/60 px-2.5 py-1 rounded-lg whitespace-nowrap">
                            {{ ['admin'=>'Super Admin','hr'=>'HR','brand_admin'=>'Admin Brand','manager'=>'Manager','employee'=>'Karyawan'][auth()->user()->role] ?? '' }}
                        </span>
                    </div>
                </div>
            </header>

            {{-- Wadah Isi Halaman --}}
            <main id="main-content" class="flex-1 overflow-y-auto p-4 pb-28 sm:p-6 sm:pb-28 lg:p-8">
                @if(is_array(session('temp_passwords')) && count(session('temp_passwords')))
                    <div role="alert" class="max-w-6xl mx-auto mb-4 rounded-2xl border border-amber-300 bg-amber-50 p-4 text-amber-950">
                        <p class="text-sm font-semibold m-0">Password sementara (hanya tampil sekali)</p>
                        <p class="text-xs m-0 mt-1">Sampaikan langsung ke karyawan, jangan lewat grup. Karyawan wajib menggantinya saat login pertama.</p>
                        <ul class="mt-2 space-y-1 text-sm">
                            @foreach(session('temp_passwords') as $tpName => $tpPass)
                                <li><span class="font-medium">{{ $tpName }}</span>: <code class="font-mono bg-white px-2 py-0.5 rounded border border-amber-200 select-all">{{ $tpPass }}</code></li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                <div class="max-w-7xl mx-auto">
                    @yield('content')
                </div>
            </main>

            {{-- Footer Area Dashboard --}}
            <footer class="hidden lg:flex py-4 px-6 border-t border-slate-200/80 bg-white/50 text-xs text-slate-500 flex-col sm:flex-row items-center justify-between gap-2 print:hidden">
                <div class="flex items-center gap-2">
                    <span>&copy; {{ date('Y') }} HR Group &middot; Sistem Presensi & Penggajian Karyawan</span>
                    <span class="text-slate-300 hidden sm:inline">&middot;</span>
                    <button type="button" data-open-modal="modal-keyboard-shortcuts" class="text-emerald-700 hover:text-emerald-800 font-semibold cursor-pointer hidden sm:inline-flex items-center gap-1">
                        <span>Pintasan Keyboard</span>
                        <kbd class="px-1 py-0.2 bg-slate-100 text-[10px] font-mono text-slate-500 rounded border border-slate-200">?</kbd>
                    </button>
                </div>
                <span class="text-slate-500 text-center sm:text-right">Waktu Server: Asia/Jakarta (WIB)</span>
            </footer>

            {{-- Navigasi bawah HP: tujuan utama karyawan sejangkauan jempol. Menu lengkap tetap di tombol Menu. --}}
            @php
                $bottomNav = [
                    ['home', 'home', 'Beranda', 'M3 12l9-8 9 8M5 10v10h5v-6h4v6h5V10'],
                    ['attendance.today', 'attendance.today', 'Absen', 'M12 8v4l3 2m6-2a9 9 0 11-18 0 9 9 0 0118 0z'],
                    ['leave', 'leave*', 'Izin', 'M8 7V3m8 4V3M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z'],
                    ['overtime.index', 'overtime*', 'Lembur', 'M12 6v6h4M4 12a8 8 0 1016 0 8 8 0 00-16 0z'],
                    ['kpi.index', 'kpi*', 'KPI', 'M4 19h16M7 16V9m5 7V5m5 11v-4'],
                ];
            @endphp
            <nav aria-label="Navigasi utama" class="lg:hidden fixed bottom-0 inset-x-0 z-30 bg-white border-t border-slate-200 print:hidden" style="padding-bottom: env(safe-area-inset-bottom)">
                <ul class="grid grid-cols-5">
                    @foreach($bottomNav as [$route, $pattern, $label, $icon])
                        @php $active = request()->routeIs($pattern); @endphp
                        <li>
                            <a href="{{ route($route) }}" @if($active) aria-current="page" @endif
                               class="flex flex-col items-center justify-center gap-0.5 min-h-14 text-[11px] font-bold {{ $active ? 'text-emerald-800' : 'text-slate-600 hover:text-slate-900 active:bg-slate-100' }}">
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="{{ $active ? '2.4' : '1.8' }}" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $icon }}"></path></svg>
                                <span>{{ $label }}</span>
                                <span class="h-0.5 w-6 rounded-full {{ $active ? 'bg-emerald-700' : 'bg-transparent' }}" aria-hidden="true"></span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </nav>
        </div>
    </div>
@endauth

{{-- Modal Bantuan Pintasan Keyboard Interaktif --}}
<x-detail-modal
    id="modal-keyboard-shortcuts"
    title="Panduan Pintasan Keyboard"
    subtitle="Akses cepat navigasi & pencarian sistem HR Group"
    badge="Pintasan Cepat"
    badgeColor="bg-emerald-50 text-emerald-700 border-emerald-200"
    maxWidth="md"
>
    <div class="space-y-4 text-xs">
        <p class="text-slate-600 m-0">Gunakan tombol pintasan berikut untuk mempercepat navigasi dan pencarian data di seluruh modul:</p>
        
        <div class="rounded-xl border border-slate-200 overflow-hidden">
            <table class="w-full text-left">
                <thead class="bg-slate-50 text-slate-600 border-b border-slate-200 text-[11px] font-bold uppercase tracking-wider">
                    <tr>
                        <th class="py-2.5 px-3.5">Tombol</th>
                        <th class="py-2.5 px-3.5">Fungsi / Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                    <tr>
                        <td class="py-2.5 px-3.5 whitespace-nowrap">
                            <kbd class="px-2 py-1 text-xs font-mono font-bold text-slate-800 bg-slate-100 border border-slate-200 rounded shadow-2xs">/</kbd>
                        </td>
                        <td class="py-2.5 px-3.5 text-slate-700 font-medium">
                            Fokus instan ke kolom pencarian data pada tabel aktif
                        </td>
                    </tr>
                    <tr>
                        <td class="py-2.5 px-3.5 whitespace-nowrap">
                            <kbd class="px-2 py-1 text-xs font-mono font-bold text-slate-800 bg-slate-100 border border-slate-200 rounded shadow-2xs">Esc</kbd>
                        </td>
                        <td class="py-2.5 px-3.5 text-slate-700 font-medium">
                            Tutup modal aktif, hilangkan fokus pencarian, atau dismiss notifikasi
                        </td>
                    </tr>
                    <tr>
                        <td class="py-2.5 px-3.5 whitespace-nowrap">
                            <kbd class="px-2 py-1 text-xs font-mono font-bold text-slate-800 bg-slate-100 border border-slate-200 rounded shadow-2xs">?</kbd> <span class="text-slate-500 text-[10px]">(Shift + /)</span>
                        </td>
                        <td class="py-2.5 px-3.5 text-slate-700 font-medium">
                            Buka / tutup jendela panduan pintasan keyboard ini
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="p-3 bg-emerald-50 rounded-xl border border-emerald-200/80 text-[11px] text-emerald-800 flex items-center gap-2">
            <svg class="w-4 h-4 text-emerald-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
            <span>Pintasan tombol tidak akan terpicu ketika Anda sedang mengetik di dalam kolom isian form.</span>
        </div>
    </div>
</x-detail-modal>

{{-- Global Confirm Modal (Tindakan Penting / Destruktif) --}}
<x-confirm-modal id="global-confirm-modal" />

@stack('scripts')
</body>
</html>
