@extends('layouts.app')

@section('title', 'Laporan Tahunan - Rekapitulasi Libur Karyawan')

@section('content')
<div class="container mx-auto px-4 py-6">
    <!-- Header -->
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-800">Laporan Tahunan: Pencatatan Hari Libur</h1>
            <p class="text-sm text-gray-500">Total hari libur per karyawan sesuai rentang tanggal dan filter.</p>
        </div>

        <form method="GET" action="{{ route('reports.yearly') }}" class="grid grid-cols-2 md:grid-cols-5 gap-2">
            <input type="date" name="start_date" value="{{ $startDate }}" class="rounded-lg border-gray-300 text-sm">
            <input type="date" name="end_date" value="{{ $endDate }}" class="rounded-lg border-gray-300 text-sm">
            <select name="employee_id" class="rounded-lg border-gray-300 text-sm" data-searchable="true">
                <option value="">Semua Karyawan</option>
                @foreach($employeeOptions as $emp)<option value="{{ $emp->id }}" @selected($employeeId == $emp->id)>{{ $emp->name }}</option>@endforeach
            </select>
            <select name="position" class="rounded-lg border-gray-300 text-sm">
                <option value="">Semua Jabatan</option>@foreach($positions as $pos)<option value="{{ $pos }}" @selected($position == $pos)>{{ $pos }}</option>@endforeach
            </select>
            <select name="location" class="rounded-lg border-gray-300 text-sm">
                    <option value="">Semua Lokasi</option>
                    @foreach($locations as $loc)
                        <option value="{{ $loc }}" {{ $location == $loc ? 'selected' : '' }}>{{ $loc }}</option>
                    @endforeach
            </select>
            <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg text-sm">
                <i class="fas fa-filter mr-1"></i> Filter
            </button>
        </form>
    </div>

    <!-- Tabel Hari Libur -->
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead class="bg-gray-50 text-gray-700 font-semibold uppercase text-xs">
                <tr>
                    <th class="px-6 py-3 text-left">Nama Karyawan</th>
                    <th class="px-6 py-3 text-left">Jabatan / Posisi</th>
                    <th class="px-6 py-3 text-left">Lokasi</th>
                    <th class="px-6 py-3 text-center">Total Hari Libur ({{ $startDate }} – {{ $endDate }})</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($reportData as $row)
                    @php $emp = $row['employee']; @endphp
                    <tr class="hover:bg-blue-50/50 transition">
                        <td class="px-6 py-4 font-medium text-gray-900">
                            <div>{{ $emp->name }}</div>
                            <div class="text-xs text-gray-500">{{ $emp->employee_id }}</div>
                        </td>
                        <td class="px-6 py-4 text-gray-600">
                            {{ $emp->position ?? $emp->department ?? '-' }}
                        </td>
                        <td class="px-6 py-4 text-gray-600">{{ $emp->location ?? '-' }}</td>
                        <td class="px-6 py-4 text-center font-bold text-gray-800">
                            {{ $row['total_libur'] }} Hari
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="px-6 py-8 text-center text-gray-400">Belum ada data untuk rentang tanggal ini.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
