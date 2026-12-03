@extends('layouts.app')
@section('title', 'Slip Gaji')
@section('content')
<div class="mx-auto max-w-3xl py-8">
    <div class="mb-4 print:hidden"><button onclick="window.print()" class="rounded bg-gray-800 px-4 py-2 text-white">Cetak Slip Gaji</button></div>
    <div class="rounded-xl bg-white p-8 shadow print:shadow-none">
        <h1 class="border-b pb-3 text-2xl font-bold">SLIP GAJI</h1>
        <p class="mt-2">Periode: {{ \Carbon\Carbon::create($payroll->period_year, $payroll->period_month, 1)->locale('id')->isoFormat('MMMM Y') }}</p>
        <p class="mt-4">Nama: <strong>{{ $payroll->employee->name }}</strong></p>
        <p>ID: {{ $payroll->employee->employee_id }} · {{ $payroll->employee->jabatan?->name ?? $payroll->employee->position }}</p>
        <div class="mt-8 border-y py-5"><div class="flex justify-between"><span>Gaji bersih</span><strong>Rp {{ number_format($payroll->grand_total, 0, ',', '.') }}</strong></div></div>
        <div class="mt-12 grid grid-cols-2 gap-12 text-center text-sm"><div>Diterima oleh,<div class="h-24"></div><p class="border-t pt-2">{{ $payroll->employee->name }}</p></div><div>Dibayarkan oleh,<div class="h-24"></div><p class="border-t pt-2">(............................)</p></div></div>
    </div>
</div>
@endsection
@push('styles')
<style>@media print { @page { size: F4 portrait; margin: 12mm; } }</style>
@endpush
