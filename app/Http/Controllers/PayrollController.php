<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Payroll;
use App\Services\PayrollService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class PayrollController extends Controller
{
    public function __construct(private PayrollService $payrollService)
    {
    }

    public function index(Request $request)
    {
        $year = (int) $request->input('year', now()->year);
        $month = (int) $request->input('month', now()->month);

        $payrolls = Payroll::with(['employee.golongan', 'employee.jabatan', 'employee.lokasi', 'employee.loans.payments'])
            ->where('period_year', $year)
            ->where('period_month', $month)
            ->orderBy('employee_id')
            ->get();

        $employees = Employee::where('status', 'active')
            ->with(['loans' => fn ($q) => $q->where('status', 'active')])
            ->orderBy('name')
            ->get();

        return view('payrolls.index', compact('payrolls', 'employees', 'year', 'month'));
    }

    public function show(Payroll $payroll)
    {
        $payroll->load(['employee.golongan', 'employee.jabatan', 'employee.lokasi', 'employee.loans.payments']);

        if (! auth()->user()->isSuperAdmin() && $payroll->employee?->isMandorOrAdmin()) {
            abort(403, 'Anda tidak memiliki hak akses untuk melihat atau mencetak slip gaji golongan Mandor dan Admin.');
        }

        $sisaPinjaman = $payroll->employee?->getTotalRemainingLoan() ?? 0;

        return view('payrolls.show', compact('payroll', 'sisaPinjaman'));
    }

    public function sendSlip(Payroll $payroll)
    {
        $employee = $payroll->employee;
        abort_unless($employee && filled($employee->phone), 422, 'Nomor telepon karyawan belum tersedia.');
        $url = URL::temporarySignedRoute('public.payrolls.slip', now()->addDays(7), ['payroll' => $payroll]);
        $message = "Slip gaji {$payroll->period_month}/{$payroll->period_year} dapat dilihat di: {$url}";
        $phone = preg_replace('/\\D+/', '', $employee->phone);
        return redirect()->away('https://wa.me/'.$phone.'?text='.rawurlencode($message));
    }

    public function publicSlip(Payroll $payroll)
    {
        abort_unless($payroll->employee, 404);
        $payroll->load(['employee.golongan', 'employee.jabatan', 'employee.lokasi']);
        return view('payrolls.public-slip', compact('payroll'));
    }

    public function generate(Request $request)
    {
        $year = (int) $request->input('year', now()->year);
        $month = (int) $request->input('month', now()->month);

        $this->payrollService->generateAll($year, $month);

        return redirect()
            ->route('payrolls.index', ['year' => $year, 'month' => $month])
            ->with('success', 'Payroll berhasil digenerate');
    }

    public function markPaid(Request $request, Payroll $payroll)
    {
        $this->payrollService->markPaid($payroll);

        return redirect()
            ->route('payrolls.index', [
                'year' => $payroll->period_year,
                'month' => $payroll->period_month,
            ])
            ->with('success', "Payroll {$payroll->employee?->name} ditandai sudah dibayar");
    }

    public function thr(Request $request)
    {
        $year = (int) $request->input('year', now()->year);

        $employees = Employee::where('status', 'active')->orderBy('name')->get();
        if (! auth()->user()->isSuperAdmin()) {
            $employees = $employees->reject(fn ($e) => $e->isMandorOrAdmin());
        }

        $rows = $employees->map(function ($employee) use ($year) {
            $thr = $this->payrollService->calculateThr($employee, $year);

            return [
                'employee_id' => $employee->id,
                'name' => $employee->name,
                'position' => $employee->position,
                'join_date' => $employee->join_date?->format('d M Y'),
                'tenure_months' => $thr['tenure_months'],
                'long_service' => $thr['long_service'],
                'salary' => (float) $employee->salary,
                'thr' => $thr['thr'],
                'rule' => $thr['rule'] ?? 'new',
                'is_mandor_admin' => $employee->isMandorOrAdmin(),
            ];
        })->sortByDesc('thr');

        return view('payrolls.thr', compact('rows', 'year'));
    }

    public function updateThrRule(Request $request, Employee $employee)
    {
        abort_unless(auth()->user()->isSuperAdmin(), 403);
        abort_unless($employee->isMandorOrAdmin(), 404);
        $validated = $request->validate(['thr_rule' => 'required|in:old,new']);
        $employee->update(['thr_rule' => $validated['thr_rule']]);
        return redirect()->route('payrolls.thr', ['year' => $request->input('year', now()->year)])->with('success', 'Aturan THR karyawan diperbarui.');
    }
}
