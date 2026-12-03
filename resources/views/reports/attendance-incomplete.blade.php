@extends('layouts.app')

@section('title', 'Laporan Absen Tidak Lengkap')

@section('content')
<div class="container mx-auto px-4 py-6">
    <div class="mb-5"><h1 class="text-2xl font-bold text-gray-800">Laporan Absen Tidak Lengkap</h1><p class="text-sm text-gray-500">Menampilkan karyawan dengan satu atau lebih catatan checklock yang kosong.</p></div>
    <form method="GET" class="grid grid-cols-2 md:grid-cols-5 gap-3 mb-5">
        <input type="date" name="date" value="{{ $date->toDateString() }}" class="rounded-lg border-gray-300 text-sm">
        <input type="search" name="search" value="{{ request('search') }}" placeholder="Ketik nama karyawan" class="rounded-lg border-gray-300 text-sm">
        <select name="employee_id" class="rounded-lg border-gray-300 text-sm" data-searchable="true"><option value="">Semua Karyawan</option>@foreach($employees as $emp)<option value="{{ $emp->id }}" @selected(request('employee_id') == $emp->id)>{{ $emp->name }}</option>@endforeach</select>
        <select name="position" class="rounded-lg border-gray-300 text-sm"><option value="">Semua Jabatan</option>@foreach($positions as $pos)<option value="{{ $pos }}" @selected(request('position') == $pos)>{{ $pos }}</option>@endforeach</select>
        <select name="location" class="rounded-lg border-gray-300 text-sm"><option value="">Semua Lokasi</option>@foreach($locations as $loc)<option value="{{ $loc }}" @selected(request('location') == $loc)>{{ $loc }}</option>@endforeach</select>
        <button class="rounded-lg bg-blue-600 px-4 py-2 text-sm text-white">Tampilkan</button>
    </form>
    <div class="overflow-x-auto rounded-xl border bg-white"><table class="min-w-full text-sm"><thead class="bg-gray-50"><tr><th class="px-4 py-3 text-left">Nama Karyawan</th><th class="px-4 py-3 text-left">Jabatan</th><th class="px-4 py-3 text-left">Lokasi</th><th class="px-4 py-3 text-left">Kolom Kosong</th><th class="px-4 py-3 text-left">Tindakan</th></tr></thead><tbody class="divide-y">
    @forelse($incomplete as $row)<tr><td class="px-4 py-3 font-medium">{{ $row['employee']->name }}</td><td class="px-4 py-3">{{ $row['employee']->jabatan?->name ?? $row['employee']->position ?? '-' }}</td><td class="px-4 py-3">{{ $row['employee']->lokasi?->name ?? $row['employee']->location ?? '-' }}</td><td class="px-4 py-3 text-red-700">{{ collect($row['missing'])->map(fn($field) => ['check_in'=>'Masuk','break_out'=>'Istirahat','break_in'=>'Masuk Istirahat','check_out'=>'Pulang'][$field] ?? $field)->implode(', ') }}</td><td class="px-4 py-3"><a class="text-blue-600" href="{{ route('attendance.daily', ['date'=>$date->toDateString(),'search'=>$row['employee']->name]) }}">Buka Absen Daily</a></td></tr>
    @empty<tr><td colspan="5" class="px-4 py-8 text-center text-gray-500">Tidak ada absensi bolong untuk filter ini.</td></tr>@endforelse
    </tbody></table></div>
</div>
@endsection
