@extends('layouts.app')

@section('title', !empty($incompleteOnly) ? 'Laporan Absen Tidak Lengkap - ADMS' : 'Laporan Absensi Rinci - ADMS')
@section('page-title', !empty($incompleteOnly) ? 'Laporan Absen Tidak Lengkap' : 'Laporan Absensi Rinci')
@section('page-subtitle', !empty($incompleteOnly) ? 'Hanya menampilkan hari dengan jam Masuk, Istirahat, Masuk Istirahat, atau Pulang yang kosong' : 'Detail absensi karyawan per hari')

@section('content')
<div class="space-y-6">
    <div class="bg-white rounded-xl shadow-sm p-6">
        <form method="GET" action="{{ !empty($incompleteOnly) ? route('reports.attendanceIncomplete') : route('reports.attendanceDetail') }}" class="grid grid-cols-1 md:grid-cols-6 gap-4">
            <input type="date" name="start_date" value="{{ $startDate }}" required class="w-full px-4 py-2 border rounded-lg">
            <input type="date" name="end_date" value="{{ $endDate }}" required class="w-full px-4 py-2 border rounded-lg">
            <select name="location" class="w-full px-4 py-2 border rounded-lg"><option value="">Semua lokasi</option>@foreach($locations as $loc)<option value="{{ $loc }}" @selected($location == $loc)>{{ $loc }}</option>@endforeach</select>
            <select name="position" class="w-full px-4 py-2 border rounded-lg"><option value="">Semua jabatan</option>@foreach($positions as $pos)<option value="{{ $pos }}" @selected($position == $pos)>{{ $pos }}</option>@endforeach</select>
            <select name="employee_id" class="w-full px-4 py-2 border rounded-lg" data-searchable="true"><option value="">Semua karyawan</option>@foreach($employeeOptions as $emp)<option value="{{ $emp->id }}" @selected($employeeId == $emp->id)>{{ $emp->name }}</option>@endforeach</select>
            <input type="search" name="search" value="{{ request('search') }}" placeholder="Cari nama" class="w-full px-4 py-2 border rounded-lg">
            <button class="px-6 py-2 bg-blue-600 text-white rounded-lg">Filter</button>
        </form>
    </div>

    <div class="bg-white rounded-xl shadow-sm px-6 py-4">
        <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
            <div>
                <p class="font-semibold text-gray-800">Periode halaman ini: {{ $displayStart->format('d/m/Y') }} – {{ $displayEnd->format('d/m/Y') }}</p>
                <p class="text-sm text-gray-500">{{ $employeePaginator->firstItem() ?? 0 }}–{{ $employeePaginator->lastItem() ?? 0 }} dari {{ number_format($employeePaginator->total()) }} karyawan · {{ $dayPage }} dari {{ $totalDayPages }} halaman tanggal</p>
            </div>
            @if($totalDayPages > 1)
                <div class="flex items-center gap-2">
                    <a href="{{ request()->fullUrlWithQuery(['day_page' => max(1, $dayPage - 1)]) }}" class="rounded-lg border px-3 py-2 text-sm {{ $dayPage <= 1 ? 'pointer-events-none opacity-40' : 'hover:bg-gray-50' }}">Sebelumnya</a>
                    <a href="{{ request()->fullUrlWithQuery(['day_page' => min($totalDayPages, $dayPage + 1)]) }}" class="rounded-lg border px-3 py-2 text-sm {{ $dayPage >= $totalDayPages ? 'pointer-events-none opacity-40' : 'hover:bg-gray-50' }}">Berikutnya</a>
                </div>
            @endif
        </div>
        @if($employeePaginator->hasPages())
            <div class="mt-3 border-t pt-3">{{ $employeePaginator->links() }}</div>
        @endif
    </div>

    <div class="bg-white rounded-xl shadow-sm overflow-x-auto">
        @forelse($reportData as $data)
        <div class="border-b border-gray-200 min-w-[1100px]">
            <div class="px-6 py-3 bg-gray-50">
                <h4 class="font-semibold text-gray-800">{{ $data['employee']->name }}</h4>
                <p class="text-sm text-gray-500">{{ $data['employee']->jabatan->name ?? '-' }} | {{ $data['employee']->lokasi->name ?? '-' }}</p>
            </div>
            <table class="w-full text-sm">
                <thead class="bg-gray-100"><tr>
                    <th class="px-4 py-2 text-left">Tanggal</th><th class="px-4 py-2">Status</th><th class="px-4 py-2">Masuk</th><th class="px-4 py-2">Istirahat</th><th class="px-4 py-2">Masuk Istirahat</th><th class="px-4 py-2">Pulang</th><th class="px-4 py-2">Total Jam Kerja</th><th class="px-4 py-2">Terlambat Masuk</th><th class="px-4 py-2">Terlambat Istirahat</th><th class="px-4 py-2">Pulang Awal</th>
                </tr></thead>
                <tbody class="divide-y">
                @foreach($data['daily_details'] as $day)
                <tr class="hover:bg-gray-50">
                    <td class="px-4 py-2">{{ \Carbon\Carbon::parse($day['date'])->format('d/m/Y') }}</td>
                    <td class="px-4 py-2 text-center">{{ $day['status'] }}</td>
                    <td class="px-4 py-2 text-center">{{ $day['check_in'] }}</td><td class="px-4 py-2 text-center">{{ $day['break_out'] }}</td><td class="px-4 py-2 text-center">{{ $day['break_in'] }}</td><td class="px-4 py-2 text-center">{{ $day['check_out'] }}</td>
                    <td class="px-4 py-2 text-center">{{ $day['work_minutes'] ? number_format($day['work_minutes'] / 60, 1) . ' jam' : '-' }}</td>
                    <td class="px-4 py-2 text-center">{{ $day['late_minutes'] ?: '-' }}{{ $day['late_minutes'] ? ' m' : '' }}</td><td class="px-4 py-2 text-center">{{ $day['late_break_in_minutes'] ?: '-' }}{{ $day['late_break_in_minutes'] ? ' m' : '' }}</td><td class="px-4 py-2 text-center">{{ $day['early_leave_minutes'] ?: '-' }}{{ $day['early_leave_minutes'] ? ' m' : '' }}</td>
                </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @empty
        <p class="p-12 text-center text-gray-500">{{ !empty($incompleteOnly) ? 'Tidak ada absensi bolong untuk filter yang dipilih.' : 'Tidak ada data absensi untuk filter yang dipilih.' }}</p>
        @endforelse
    </div>
</div>
@endsection
