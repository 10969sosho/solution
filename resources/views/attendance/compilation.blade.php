@extends('layouts.app')

@section('title', 'List Kompilasi Harian')

@section('content')
<div class="container mx-auto px-4 py-6">
    <!-- Header -->
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-800">List Kompilasi Harian</h1>
            <p class="text-sm text-gray-500">Daftar tanggal absensi harian. Periksa data pada Absen Daily sebelum menarik rekap ke penggajian.</p>
        </div>

        <!-- Filter Bulan/Tahun -->
        <form method="GET" action="{{ route('attendance.compilation') }}" class="flex items-center gap-2">
            <select name="month" class="rounded-lg border-gray-300 text-sm focus:ring-blue-500 focus:border-blue-500">
                @for($m = 1; $m <= 12; $m++)
                    <option value="{{ $m }}" {{ $month == $m ? 'selected' : '' }}>
                        {{ \Carbon\Carbon::create(null, $m, 1)->locale('id')->isoFormat('MMMM') }}
                    </option>
                @endfor
            </select>
            <select name="year" class="rounded-lg border-gray-300 text-sm focus:ring-blue-500 focus:border-blue-500">
                @for($y = now()->year - 2; $y <= now()->year + 1; $y++)
                    <option value="{{ $y }}" {{ $year == $y ? 'selected' : '' }}>{{ $y }}</option>
                @endfor
            </select>
            <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg text-sm hover:bg-blue-700 transition">
                <i class="fas fa-filter mr-1"></i> Filter
            </button>
        </form>
    </div>

    <div class="bg-blue-50 border-l-4 border-blue-500 p-4 mb-6 rounded-r-lg flex items-center justify-between">
        <p class="text-sm text-blue-800">Data tetap perlu ditinjau di Absen Daily sebelum rekap digunakan untuk penggajian.</p>
        <a href="{{ route('attendance.monthly-recap', ['year' => $year, 'month' => $month]) }}" class="px-4 py-2 bg-blue-600 text-white text-xs font-semibold rounded-lg">Buka Rekap Absensi</a>
    </div>

    <!-- Tabel Daftar Tanggal -->
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead class="bg-gray-50 text-gray-600 font-semibold uppercase text-xs">
                <tr>
                    <th class="px-6 py-3 text-left">Tanggal</th>
                    <th class="px-6 py-3 text-left">Hari</th>
                    <th class="px-6 py-3 text-right">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @foreach($days as $item)
                    <tr class="hover:bg-blue-50/50 transition {{ $item['is_weekend'] ? 'bg-gray-50/70' : '' }}">
                        <td class="px-6 py-4 font-medium text-gray-900">
                            {{ \Carbon\Carbon::parse($item['date'])->format('d/m/Y') }}
                        </td>
                        <td class="px-6 py-4 text-gray-600">
                            {{ $item['day_name'] }}
                        </td>
                        <td class="px-6 py-4 text-right">
                            <a href="{{ route('attendance.daily', ['date' => $item['date']]) }}" class="inline-flex items-center px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white rounded-md text-xs font-medium transition shadow-sm">
                                <i class="fas fa-sign-in-alt mr-1.5"></i> Masuk Absen Daily
                            </a>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
