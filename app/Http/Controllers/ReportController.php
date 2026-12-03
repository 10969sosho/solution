<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Permit;
use App\Models\PotonganTerlambat;
use App\Models\WorkSetting;
use App\Services\AttendanceProcessingService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function __construct(private AttendanceProcessingService $attendanceService) {}

    public function monthly(Request $request)
    {
        $year = (int) $request->input('year', now()->year);
        $month = (int) $request->input('month', now()->month);
        $employeeId = $request->input('employee_id');
        $location = $request->input('location');
        $position = $request->input('position');

        $employees = Employee::query()
            ->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->when($location, fn ($q) => $q->where('location', $location))
            ->when($position, fn ($q) => $q->where('position', $position))
            ->orderBy('name')
            ->get();

        $selectedEmployee = null;
        $report = null;

        if ($employeeId) {
            $selectedEmployee = $employees->firstWhere('employee_id', $employeeId)
                ?? Employee::where('employee_id', $employeeId)->first();
            if ($selectedEmployee && ! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin()
                && ! in_array($selectedEmployee->position, config('hrms.operational_positions', []), true)) {
                abort(403, 'Anda tidak memiliki akses ke laporan karyawan non-operasional.');
            }
            if ($selectedEmployee) {
                $report = $this->attendanceService->processMonth($selectedEmployee, $year, $month);
            }
        }

        $workSetting = WorkSetting::getActive();

        return view('reports.monthly', compact(
            'employees',
            'selectedEmployee',
            'report',
            'year',
            'month',
            'location',
            'position',
            'workSetting'
        ));
    }

    public function summary(Request $request)
    {
        $year = (int) $request->input('year', now()->year);
        $month = (int) $request->input('month', now()->month);
        $location = $request->input('location');
        $position = $request->input('position');

        $employees = Employee::query()
            ->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->when($location, fn ($q) => $q->where('location', $location))
            ->when($position, fn ($q) => $q->where('position', $position))
            ->orderBy('name')
            ->get();

        $workSetting = WorkSetting::getActive();

        $summary = [];

        foreach ($employees as $employee) {
            $report = $this->attendanceService->processMonth($employee, $year, $month);

            $summary[] = [
                'employee_id' => $employee->employee_id,
                'name' => $employee->name,
                'department' => $employee->department,
                'location' => $employee->location,
                'position' => $employee->position,
                'days_present' => $report['days_present'],
                'total_work_minutes' => $report['total_work_minutes'],
                'total_late_minutes' => $report['total_late_minutes'],
                'days_late' => $report['days_late'],
                'total_early_leave_minutes' => $report['total_early_leave_minutes'],
            ];
        }

        return view('reports.summary', compact('summary', 'year', 'month', 'location', 'position', 'workSetting'));
    }

    public function attendanceDetail(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->input('end_date', now()->toDateString());
        $location = $request->input('location');
        $position = $request->input('position');
        $employeeId = $request->input('employee_id');

        $query = Employee::query()
            ->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->when($location, fn ($q) => $q->where('location', $location))
            ->when($position, fn ($q) => $q->where('position', $position))
            ->when($employeeId, fn ($q) => $q->where('id', $employeeId))
            ->orderBy('name');

        $employees = $query->with(['jabatan', 'golongan', 'lokasi'])->get();
        $employeeOptions = Employee::query()->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->orderBy('name')->get();

        $start = Carbon::parse($startDate);
        $end = Carbon::parse($endDate);

        $reportData = [];

        foreach ($employees as $employee) {
            $dailyDetails = [];
            $totalWorkMinutes = 0;
            $totalLateMinutes = 0;
            $totalEarlyLeaveMinutes = 0;

            $permitsByDate = Permit::where('employee_id', $employee->id)
                ->whereBetween('permit_date', [$start->toDateString(), $end->toDateString()])
                ->get()
                ->groupBy(fn ($permit) => $permit->permit_date->toDateString());

            for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
                $day = $this->attendanceService->processDay($employee, $date->copy());

                $permits = $permitsByDate->get($date->toDateString(), collect());

                $izinNoDeduction = $permits->where('type', 'no_deduction')->sum('duration_minutes');
                $izinSalaryDeduction = $permits->where('type', 'salary_deduction')->sum('duration_minutes');
                $izinTerlambat = $permits->where('category', 'terlambat')->sum('late_minutes');
                $izinPulangAwal = $permits->where('category', 'pulang_awal')->sum('duration_minutes');

                $dailyDetails[] = [
                    'date' => $date->toDateString(),
                    'status' => $this->attendanceStatus($day, $permits),
                    'check_in' => $day['check_locks']['check_in']
                        ? $day['check_locks']['check_in']['scan_time']->format('H:i')
                        : '-',
                    'check_out' => $day['check_locks']['check_out']
                        ? $day['check_locks']['check_out']['scan_time']->format('H:i')
                        : '-',
                    'break_out' => $day['check_locks']['break_out']
                        ? $day['check_locks']['break_out']['scan_time']->format('H:i')
                        : '-',
                    'break_in' => $day['check_locks']['break_in']
                        ? $day['check_locks']['break_in']['scan_time']->format('H:i')
                        : '-',
                    'work_minutes' => $this->spanMinutes($day),
                    'late_minutes' => $day['late_minutes'],
                    'late_break_in_minutes' => $day['late_break_in_minutes'] ?? 0,
                    'early_leave_minutes' => $day['early_leave_minutes'],
                    'izin_no_deduction' => $izinNoDeduction,
                    'izin_salary_deduction' => $izinSalaryDeduction,
                    'izin_terlambat' => $izinTerlambat,
                    'izin_pulang_awal' => $izinPulangAwal,
                ];

                $totalWorkMinutes += $day['total_work_minutes'];
                $totalLateMinutes += $day['late_minutes'];
                $totalEarlyLeaveMinutes += $day['early_leave_minutes'];
            }

            $reportData[] = [
                'employee' => $employee,
                'daily_details' => $dailyDetails,
                'total_work_minutes' => $totalWorkMinutes,
                'total_late_minutes' => $totalLateMinutes,
                'total_early_leave_minutes' => $totalEarlyLeaveMinutes,
            ];
        }

        $locations = Employee::where('status', 'active')->distinct()->pluck('location')->filter()->values();
        $positions = Employee::where('status', 'active')->distinct()->pluck('position')->filter()->values();
        $potonganTerlamats = PotonganTerlambat::with('golongan')->get();

        return view('reports.attendance-detail', compact(
            'reportData',
            'startDate',
            'endDate',
            'location',
            'position',
            'employeeId',
            'locations',
            'positions',
            'employees',
            'employeeOptions',
            'potonganTerlamats'
        ));
    }

    public function attendanceSummary(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->input('end_date', now()->toDateString());
        $location = $request->input('location');
        $position = $request->input('position');
        $employeeId = $request->input('employee_id');

        $query = Employee::query()
            ->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->when($location, fn ($q) => $q->where('location', $location))
            ->when($position, fn ($q) => $q->where('position', $position))
            ->when($employeeId, fn ($q) => $q->where('id', $employeeId))
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->input('search').'%'))
            ->orderBy('name');

        $employees = $query->with(['jabatan', 'golongan', 'lokasi'])->get();
        $employeeOptions = Employee::query()->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->orderBy('name')->get();

        $start = Carbon::parse($startDate);
        $end = Carbon::parse($endDate);

        $summary = [];

        foreach ($employees as $employee) {
            $totalIzinNoDeduction = 0;
            $totalIzinSalaryDeduction = 0;
            $totalIzinTerlambat = 0;
            $totalIzinPulangAwal = 0;
            $totalLateMinutes = 0;
            $totalLateBreakInMinutes = 0;
            $totalEarlyLeaveMinutes = 0;

            $permitsByDate = Permit::where('employee_id', $employee->id)
                ->whereBetween('permit_date', [$start->toDateString(), $end->toDateString()])
                ->get()
                ->groupBy(fn ($permit) => $permit->permit_date->toDateString());

            for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
                $day = $this->attendanceService->processDay($employee, $date->copy());

                $permits = $permitsByDate->get($date->toDateString(), collect());
                $latePermits = $permits->where('category', 'terlambat');
                $lateInPermit = $latePermits->whereIn('late_type', [null, 'masuk_kerja'])->sum('late_minutes');
                $lateBreakPermit = $latePermits->where('late_type', 'setelah_istirahat')->sum('late_minutes');
                $earlyPermit = $permits->where('category', 'pulang_awal')->sum('duration_minutes');

                $totalIzinNoDeduction += $permits->where('type', 'no_deduction')->sum('duration_minutes');
                $totalIzinSalaryDeduction += $permits->where('type', 'salary_deduction')->sum('duration_minutes');
                $totalIzinTerlambat += $lateInPermit;
                $totalIzinPulangAwal += $earlyPermit;
                $totalLateMinutes += max(0, $day['late_minutes'] - $lateInPermit);
                $totalLateBreakInMinutes += max(0, ($day['late_break_in_minutes'] ?? 0) - $lateBreakPermit);
                $totalEarlyLeaveMinutes += max(0, $day['early_leave_minutes'] - $earlyPermit);
            }

            $summary[] = [
                'employee' => $employee,
                'total_izin_no_deduction' => $totalIzinNoDeduction,
                'total_izin_salary_deduction' => $totalIzinSalaryDeduction,
                'total_izin_terlambat' => $totalIzinTerlambat,
                'total_izin_pulang_awal' => $totalIzinPulangAwal,
                'total_late_minutes' => $totalLateMinutes,
                'total_late_break_in_minutes' => $totalLateBreakInMinutes,
                'total_early_leave_minutes' => $totalEarlyLeaveMinutes,
                'total_terlambat_dengan_izin' => $totalIzinTerlambat,
                'total_terlambat_potong_gaji' => $totalLateMinutes,
            ];
        }

        $locations = Employee::where('status', 'active')->distinct()->pluck('location')->filter()->values();
        $positions = Employee::where('status', 'active')->distinct()->pluck('position')->filter()->values();
        $employeeOptions = Employee::query()->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->orderBy('name')->get();

        return view('reports.attendance-summary', compact(
            'summary',
            'startDate',
            'endDate',
            'location',
            'position',
            'employeeId',
            'locations',
            'positions',
            'employees',
            'employeeOptions'
        ));
    }

    private function spanMinutes(array $day): int
    {
        $checkIn = $day['check_locks']['check_in']['scan_time'] ?? null;
        $checkOut = $day['check_locks']['check_out']['scan_time'] ?? null;

        return $checkIn && $checkOut ? (int) $checkIn->diffInMinutes($checkOut) : 0;
    }

    private function attendanceStatus(array $day, $permits): string
    {
        if ($permits->isNotEmpty()) {
            return 'Izin';
        }

        if ($day['present']) {
            return ($day['is_anomaly'] ?? false) ? 'Anomali' : 'Hadir';
        }

        return 'Alpha';
    }

    /**
     * MODUL 7: Laporan Tahunan
     * Fokus utama: Pencatatan hari libur karyawan per periode 6 bulan:
     * - Semester 1: Januari - Juni
     * - Semester 2: Juli - Desember
     */
    public function incompleteAttendance(Request $request)
    {
        $date = Carbon::parse($request->input('date', now()->toDateString()));
        $employeeFilter = $request->input('employee_id');
        $employeeSearch = $request->input('search');
        $employeeList = Employee::query()->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->orderBy('name')->get();
        $employees = Employee::query()->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('id', $employeeFilter))
            ->when($employeeSearch, fn ($q) => $q->where('name', 'like', '%'.$employeeSearch.'%'))
            ->when($request->filled('location'), fn ($q) => $q->where('location', $request->input('location')))
            ->when($request->filled('position'), fn ($q) => $q->where('position', $request->input('position')))
            ->with(['jabatan', 'lokasi'])->orderBy('name')->get();
        $incomplete = [];
        foreach ($employees as $employee) {
            $record = \App\Models\DailyAttendance::whereDate('date', $date->toDateString())->where('employee_id', $employee->id)->first();
            if ($record) {
                $times = collect(['check_in' => $record->check_in, 'break_out' => $record->break_out, 'break_in' => $record->break_in, 'check_out' => $record->check_out]);
            } else {
                $day = $this->attendanceService->processDay($employee, $date->copy());
                $times = collect($day['check_locks'])->map(fn ($lock) => $lock['scan_time'] ?? null);
            }
            $missing = $times->filter(fn ($time) => ! $time)->keys()->all();
            if ($missing) $incomplete[] = ['employee' => $employee, 'missing' => $missing];
        }
        $locations = Employee::where('status', 'active')->distinct()->pluck('location')->filter()->values();
        $positions = Employee::where('status', 'active')->distinct()->pluck('position')->filter()->values();
        return view('reports.attendance-incomplete', ['date' => $date, 'incomplete' => $incomplete, 'employees' => $employeeList, 'locations' => $locations, 'positions' => $positions]);
    }

    public function yearly(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfYear()->toDateString());
        $endDate = $request->input('end_date', now()->toDateString());
        $location = $request->input('location');
        $position = $request->input('position');
        $employeeId = $request->input('employee_id');
        $search = $request->input('search');

        $query = Employee::query()
            ->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->when($location, fn ($q) => $q->where('location', $location))
            ->when($position, fn ($q) => $q->where('position', $position))
            ->when($employeeId, fn ($q) => $q->where('id', $employeeId))
            ->when($search, fn ($q) => $q->where('name', 'like', '%'.$search.'%'))
            ->orderBy('name');

        $employees = $query->get();
        $employeeOptions = Employee::query()->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->orderBy('name')->get();

        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->endOfDay();
        abort_if($end->lt($start), 422, 'Sampai tanggal harus sama atau setelah dari tanggal.');

        $reportData = [];

        foreach ($employees as $employee) {
            // Cek di DailyAttendance
            $totalLibur = \App\Models\DailyAttendance::where('employee_id', $employee->id)
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->where('keterangan', 'libur')
                ->count();

            $reportData[] = [
                'employee' => $employee,
                'total_libur' => $totalLibur,
            ];
        }

        $locations = Employee::where('status', 'active')->distinct()->pluck('location')->filter()->values();
        $positions = Employee::where('status', 'active')->distinct()->pluck('position')->filter()->values();

        $employeeOptions = Employee::query()->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->orderBy('name')->get();
        return view('reports.yearly', compact('reportData', 'startDate', 'endDate', 'location', 'position', 'employeeId', 'positions', 'locations', 'employeeOptions'));
    }
}
