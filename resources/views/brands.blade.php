@extends('layouts.app')
@section('title', 'Brand')

@php $input = 'w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-xs font-semibold text-slate-900 focus:outline-hidden focus:ring-2 focus:ring-emerald-500/20 focus:border-emerald-600'; @endphp

@section('content')
<div class="space-y-6">
    <div class="pb-2 border-b border-slate-200/80">
        <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">Brand</h1>
        <p class="text-sm text-slate-500 mt-1">Anak usaha HR Group. Pilih brand setiap cabang di menu Cabang. Buat Admin Brand dari menu Karyawan dengan peran "Admin Brand"; ia hanya melihat dan mengelola cabang brand-nya.</p>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
        @foreach($brands as $brand)
            <section class="bg-white rounded-2xl border border-slate-200 p-5 space-y-3" aria-labelledby="brand-{{ $brand->id }}">
                <div class="flex items-center justify-between gap-2">
                    <h2 id="brand-{{ $brand->id }}" class="text-base font-bold text-slate-900 m-0">{{ $brand->name }}</h2>
                    <span class="text-[11px] font-mono text-slate-500">{{ $brand->code }}</span>
                </div>
                <p class="text-xs text-slate-600 m-0"><strong>{{ $brand->branches_count }}</strong> cabang:
                    {{ $brand->branches->pluck('name')->implode(', ') ?: 'belum ada' }}</p>
                <p class="text-xs text-slate-600 m-0">Admin Brand:
                    {{ $brand->admins->map(fn ($a) => $a->name)->implode(', ') ?: 'belum ada' }}</p>
                <form method="post" action="{{ route('brands.update', $brand->id) }}" class="flex flex-wrap items-end gap-2 pt-2 border-t border-slate-100">
                    @csrf
                    <label class="sr-only" for="bn-{{ $brand->id }}">Nama brand</label>
                    <input id="bn-{{ $brand->id }}" type="text" name="name" value="{{ $brand->name }}" required maxlength="100" class="{{ $input }} flex-1">
                    <label class="inline-flex items-center gap-1.5 text-xs text-slate-700">
                        <input type="hidden" name="active" value="0">
                        <input type="checkbox" name="active" value="1" @checked($brand->active) class="rounded border-slate-300"> Aktif
                    </label>
                    <button type="submit" class="px-3 py-2 rounded-xl bg-slate-100 border border-slate-200 text-xs font-bold">Simpan</button>
                </form>
            </section>
        @endforeach
    </div>

    <form method="post" action="{{ route('brands.store') }}" class="bg-white rounded-2xl border border-slate-200 p-5 grid grid-cols-1 sm:grid-cols-3 gap-3 items-end" aria-labelledby="brand-new">
        @csrf
        <h2 id="brand-new" class="sm:col-span-3 text-base font-bold text-slate-900 m-0">Tambah brand</h2>
        <div>
            <label for="nb-name" class="block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1">Nama</label>
            <input id="nb-name" type="text" name="name" required maxlength="100" class="{{ $input }}">
        </div>
        <div>
            <label for="nb-code" class="block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1">Kode</label>
            <input id="nb-code" type="text" name="code" required maxlength="30" placeholder="mis. DDOSE" class="{{ $input }}">
        </div>
        <button type="submit" class="px-4 py-2.5 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-bold">Tambah brand</button>
    </form>
</div>
@endsection
