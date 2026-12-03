@extends('layouts.app')

@section('title', 'Log RAW Mesin')
@section('page-title', 'Log RAW Mesin')
@section('page-subtitle', 'Riwayat scan yang diterima langsung dari mesin absensi')

@section('content')
<div class="space-y-6">
    <div class="grid grid-cols-1 gap-6 md:grid-cols-2 xl:grid-cols-3">
        <div class="rounded-xl border-l-4 border-blue-500 bg-white p-6 shadow-sm">
            <div class="flex items-center justify-between">
                <div>
                    <p class="mb-1 text-sm text-gray-500">Log sesuai filter</p>
                    <p class="text-3xl font-bold text-gray-800">{{ number_format($matchingCount) }}</p>
                    <p class="mt-2 text-xs text-gray-400"><i class="fas fa-list mr-1"></i>{{ !empty($filters['start_date']) || !empty($filters['end_date']) ? 'Rentang tanggal terpilih' : 'Semua tanggal' }}</p>
                </div>
                <div class="flex h-12 w-12 items-center justify-center rounded-lg bg-blue-100"><i class="fas fa-fingerprint text-xl text-blue-600"></i></div>
            </div>
        </div>
        <div class="rounded-xl border-l-4 border-green-500 bg-white p-6 shadow-sm">
            <div class="flex items-center justify-between">
                <div>
                    <p class="mb-1 text-sm text-gray-500">Total log tersimpan</p>
                    <p class="text-3xl font-bold text-gray-800">{{ number_format((int) $databaseStats->total) }}</p>
                    <p class="mt-2 text-xs text-gray-400"><i class="fas fa-database mr-1"></i>Data scan di database</p>
                </div>
                <div class="flex h-12 w-12 items-center justify-center rounded-lg bg-green-100"><i class="fas fa-server text-xl text-green-600"></i></div>
            </div>
        </div>
        <div class="rounded-xl border-l-4 border-orange-500 bg-white p-6 shadow-sm">
            <div class="flex items-center justify-between">
                <div>
                    <p class="mb-1 text-sm text-gray-500">Scan Terakhir</p>
                    <p class="text-xl font-bold text-gray-800">{{ $databaseStats->newest_scan ? \Carbon\Carbon::parse($databaseStats->newest_scan)->format('d/m/Y H:i:s') : '-' }}</p>
                    <p class="mt-2 text-xs text-gray-400"><i class="fas fa-clock mr-1"></i>Waktu dari log mesin</p>
                </div>
                <div class="flex h-12 w-12 items-center justify-center rounded-lg bg-orange-100"><i class="fas fa-history text-xl text-orange-600"></i></div>
            </div>
        </div>
    </div>

    <div class="overflow-hidden rounded-xl bg-white shadow-sm">
        <div class="border-b border-gray-200 px-6 py-4">
            <h3 class="text-lg font-semibold text-gray-800"><i class="fas fa-filter mr-2 text-blue-600"></i>Filter Log Absensi</h3>
            <p class="mt-1 text-sm text-gray-500">Pilih tanggal, karyawan, ID/PIN, atau mesin untuk menelusuri scan.</p>
        </div>
        <form method="GET" class="grid grid-cols-1 gap-4 p-6 sm:grid-cols-2 lg:grid-cols-6">
            <label class="text-sm font-medium text-gray-700">Dari tanggal
                <input type="date" name="start_date" value="{{ $filters['start_date'] ?? '' }}" class="mt-1 w-full rounded-lg border-gray-300 text-sm focus:border-blue-500 focus:ring-blue-500">
            </label>
            <label class="text-sm font-medium text-gray-700">Sampai tanggal
                <input type="date" name="end_date" value="{{ $filters['end_date'] ?? '' }}" class="mt-1 w-full rounded-lg border-gray-300 text-sm focus:border-blue-500 focus:ring-blue-500">
            </label>
            <label class="text-sm font-medium text-gray-700">Nama karyawan
                <select name="employee_id" class="mt-1 w-full rounded-lg border-gray-300 text-sm" data-searchable="true">
                    <option value="">Semua karyawan</option>
                    @foreach($employees as $employee)
                        <option value="{{ $employee->id }}" @selected(($filters['employee_id'] ?? '') == $employee->id)>{{ $employee->name }} — {{ $employee->employee_id }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-sm font-medium text-gray-700">ID / PIN mesin
                <input type="search" name="user_id" value="{{ $filters['user_id'] ?? '' }}" placeholder="Contoh: 375" class="mt-1 w-full rounded-lg border-gray-300 text-sm focus:border-blue-500 focus:ring-blue-500">
            </label>
            <label class="text-sm font-medium text-gray-700">Mesin
                <select name="machine_sn" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
                    <option value="">Semua mesin</option>
                    @foreach($machines as $machine)
                        <option value="{{ $machine }}" @selected(($filters['machine_sn'] ?? '') === $machine)>{{ $machine }}</option>
                    @endforeach
                </select>
            </label>
            <div class="flex items-end gap-2">
                <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-blue-700"><i class="fas fa-search mr-1"></i>Filter</button>
                <a href="{{ route('reports.attendanceRaw') }}" class="rounded-lg border border-gray-300 px-4 py-2 text-sm text-gray-700 transition-colors hover:bg-gray-50">Reset</a>
            </div>
        </form>
    </div>

    <div class="overflow-hidden rounded-xl bg-white shadow-sm">
        <div class="flex flex-col gap-2 border-b border-gray-200 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h3 class="text-lg font-semibold text-gray-800"><i class="fas fa-stream mr-2 text-blue-600"></i>Riwayat Scan Mesin</h3>
                <p class="mt-1 text-sm text-gray-500">Menampilkan {{ $logs->firstItem() ?? 0 }}–{{ $logs->lastItem() ?? 0 }} dari {{ number_format($matchingCount) }} log</p>
            </div>
            <span class="text-sm text-gray-500">50 baris per halaman</span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead class="border-b border-gray-200 bg-gray-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500"><i class="fas fa-clock mr-2"></i>Waktu Scan</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500"><i class="fas fa-user mr-2"></i>Karyawan</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500"><i class="fas fa-id-badge mr-2"></i>ID / PIN Mesin</th>
                        <th class="px-6 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500"><i class="fas fa-fingerprint mr-2"></i>Mesin</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200">
                    @forelse($logs as $log)
                        <tr class="transition-colors hover:bg-gray-50">
                            <td class="whitespace-nowrap px-6 py-4 text-gray-700">{{ $log->scan_time?->format('d/m/Y H:i:s') ?? '-' }}</td>
                            <td class="px-6 py-4">
                                <div class="flex items-center">
                                    <div class="mr-3 flex h-8 w-8 items-center justify-center rounded-full bg-blue-100"><i class="fas fa-user text-sm text-blue-600"></i></div>
                                    <div>
                                        <div class="font-medium text-gray-800">{{ $log->matched_employee?->name ?? 'Tidak terpetakan' }}</div>
                                        <div class="text-xs text-gray-500">{{ $log->matched_employee?->position ?? $log->matched_employee?->department ?? '-' }}</div>
                                    </div>
                                </div>
                            </td>
                            <td class="px-6 py-4 font-mono text-gray-700">{{ $log->user_id }}</td>
                            <td class="px-6 py-4">
                                <span class="inline-flex items-center rounded-full border border-blue-200 bg-blue-50 px-2.5 py-1 text-xs font-medium text-blue-700" title="Serial: {{ $log->machine_sn }}">
                                    <i class="fas fa-fingerprint mr-1.5 text-blue-500"></i>{{ $log->device?->name ?? 'Mesin belum terdaftar' }}
                                </span>
                                <div class="mt-1 pl-1 font-mono text-xs text-gray-500">{{ $log->machine_sn }}</div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-6 py-12 text-center"><i class="fas fa-inbox mb-3 text-4xl text-gray-300"></i><p class="text-gray-500">Tidak ada data scan untuk filter ini.</p></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($logs->hasPages())
            <div class="border-t border-gray-200 px-6 py-4">{{ $logs->links() }}</div>
        @endif
    </div>
</div>
@endsection
