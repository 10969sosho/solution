@extends('layouts.app')

@section('title', 'Log RAW Mesin')

@section('content')
<div class="container mx-auto px-4 py-6 space-y-5">
    <div>
        <h1 class="text-2xl font-bold text-gray-800">Log RAW Mesin Absensi</h1>
        <p class="mt-1 text-sm text-gray-500">Data scan yang diterima aplikasi dari mesin. ID/PIN dan payload ditampilkan apa adanya untuk penelusuran.</p>
    </div>

    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <div class="rounded-xl border bg-white p-4">
            <p class="text-xs font-medium uppercase tracking-wide text-gray-500">Total log tersimpan</p>
            <p class="mt-1 text-2xl font-bold text-gray-900">{{ number_format((int) $databaseStats->total) }}</p>
        </div>
        <div class="rounded-xl border bg-white p-4">
            <p class="text-xs font-medium uppercase tracking-wide text-gray-500">Scan paling awal</p>
            <p class="mt-1 font-semibold text-gray-900">{{ $databaseStats->oldest_scan ? \Carbon\Carbon::parse($databaseStats->oldest_scan)->format('d/m/Y H:i:s') : '-' }}</p>
        </div>
        <div class="rounded-xl border bg-white p-4">
            <p class="text-xs font-medium uppercase tracking-wide text-gray-500">Scan paling baru</p>
            <p class="mt-1 font-semibold text-gray-900">{{ $databaseStats->newest_scan ? \Carbon\Carbon::parse($databaseStats->newest_scan)->format('d/m/Y H:i:s') : '-' }}</p>
        </div>
    </div>

    <form method="GET" class="grid grid-cols-1 gap-3 rounded-xl border bg-white p-4 sm:grid-cols-2 lg:grid-cols-6">
        <label class="text-xs font-medium text-gray-600">Dari tanggal
            <input type="date" name="start_date" value="{{ $filters['start_date'] ?? '' }}" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
        </label>
        <label class="text-xs font-medium text-gray-600">Sampai tanggal
            <input type="date" name="end_date" value="{{ $filters['end_date'] ?? '' }}" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
        </label>
        <label class="text-xs font-medium text-gray-600">Nama karyawan
            <select name="employee_id" class="mt-1 w-full rounded-lg border-gray-300 text-sm" data-searchable="true">
                <option value="">Semua karyawan</option>
                @foreach($employees as $employee)
                    <option value="{{ $employee->id }}" @selected(($filters['employee_id'] ?? '') == $employee->id)>{{ $employee->name }} — {{ $employee->employee_id }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-xs font-medium text-gray-600">ID / PIN mesin
            <input type="search" name="user_id" value="{{ $filters['user_id'] ?? '' }}" placeholder="Contoh: 375" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
        </label>
        <label class="text-xs font-medium text-gray-600">Mesin
            <select name="machine_sn" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
                <option value="">Semua mesin</option>
                @foreach($machines as $machine)
                    <option value="{{ $machine }}" @selected(($filters['machine_sn'] ?? '') === $machine)>{{ $machine }}</option>
                @endforeach
            </select>
        </label>
        <div class="flex items-end gap-2">
            <button type="submit" class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800">Filter</button>
            <a href="{{ route('reports.attendanceRaw') }}" class="rounded-lg border px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">Reset</a>
        </div>
    </form>

    <div class="flex items-center justify-between text-sm text-gray-600">
        <span>{{ number_format($matchingCount) }} log cocok · halaman {{ $logs->currentPage() }} dari {{ max(1, $logs->lastPage()) }}</span>
        <span>50 baris per halaman</span>
    </div>

    <div class="overflow-x-auto rounded-xl border bg-white shadow-sm">
        <table class="min-w-full text-left text-sm">
            <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-600">
                <tr>
                    <th class="px-4 py-3">Waktu Scan</th>
                    <th class="px-4 py-3">Nama Terpetakan</th>
                    <th class="px-4 py-3">ID / PIN Raw</th>
                    <th class="px-4 py-3">Mesin</th>
                    <th class="px-4 py-3">Status Raw</th>
                    <th class="px-4 py-3">IP Pengirim</th>
                    <th class="px-4 py-3">Payload</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($logs as $log)
                    <tr class="align-top hover:bg-blue-50/40">
                        <td class="whitespace-nowrap px-4 py-3 font-medium text-gray-900">{{ $log->scan_time?->format('d/m/Y H:i:s') ?? '-' }}</td>
                        <td class="px-4 py-3">
                            <div class="font-medium text-gray-900">{{ $log->matched_employee?->name ?? 'Tidak terpetakan' }}</div>
                            @if($log->matched_employee)
                                <div class="text-xs text-gray-500">{{ $log->matched_employee->position ?? $log->matched_employee->department ?? '-' }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 font-mono">{{ $log->user_id }}</td>
                        <td class="px-4 py-3">
                            <div>{{ $log->device?->name ?? 'Mesin belum terdaftar' }}</div>
                            <div class="font-mono text-xs text-gray-500">{{ $log->machine_sn }}</div>
                        </td>
                        <td class="px-4 py-3"><span class="rounded bg-gray-100 px-2 py-1 font-mono text-xs">{{ $log->status }}</span></td>
                        <td class="px-4 py-3 font-mono text-xs text-gray-600">{{ $log->ip_address ?? '-' }}</td>
                        <td class="px-4 py-3">
                            <details>
                                <summary class="cursor-pointer font-medium text-blue-700">Lihat data raw</summary>
                                <pre class="mt-2 max-w-xl overflow-x-auto rounded-lg bg-gray-900 p-3 text-xs text-green-100">{{ json_encode($log->raw_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '-' }}</pre>
                            </details>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-4 py-12 text-center text-gray-500">Tidak ada log untuk filter ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>{{ $logs->links() }}</div>
</div>
@endsection
