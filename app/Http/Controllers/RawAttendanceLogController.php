<?php

namespace App\Http\Controllers;

use App\Models\AttendanceLog;
use App\Models\Device;
use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RawAttendanceLogController extends Controller
{
    public function index(Request $request)
    {
        $endDateRules = ['nullable', 'date'];
        if ($request->filled('start_date')) {
            $endDateRules[] = 'after_or_equal:start_date';
        }

        $filters = $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => $endDateRules,
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'user_id' => ['nullable', 'string', 'max:50'],
            'machine_sn' => ['nullable', 'string', 'max:50'],
        ]);

        $query = AttendanceLog::query()->with(['device.lokasi', 'employee']);

        if (! empty($filters['start_date'])) {
            $query->where('scan_time', '>=', $filters['start_date'] . ' 00:00:00');
        }
        if (! empty($filters['end_date'])) {
            $query->where('scan_time', '<=', $filters['end_date'] . ' 23:59:59');
        }
        if (! empty($filters['employee_id'])) {
            $employee = Employee::findOrFail($filters['employee_id']);
            $query->whereIn('user_id', $employee->getAdmsUserIds());
        }
        if (! empty($filters['user_id'])) {
            $query->where('user_id', 'like', '%' . $filters['user_id'] . '%');
        }
        if (! empty($filters['machine_sn'])) {
            $query->where('machine_sn', $filters['machine_sn']);
        }

        $logs = $query->orderByDesc('scan_time')->orderByDesc('id')
            ->paginate(50)->withQueryString();

        // Mirror the employee matching fallbacks used by the live dashboard.
        $userIds = $logs->getCollection()->pluck('user_id')->unique()->values();
        $numericIds = $userIds->filter(fn ($id) => ctype_digit((string) $id))->map(fn ($id) => (int) $id);
        $paddedIds = $userIds->map(fn ($id) => 'EMP' . str_pad((string) $id, 5, '0', STR_PAD_LEFT));
        $matchedEmployees = Employee::query()
            ->whereIn('employee_id', $userIds->merge($paddedIds)->all())
            ->orWhereIn('id', $numericIds->all())
            ->get()
            ->keyBy('employee_id');
        $employeesById = Employee::whereIn('id', $numericIds->all())->get()->keyBy('id');

        $logs->getCollection()->transform(function (AttendanceLog $log) use ($matchedEmployees, $employeesById) {
            $paddedId = 'EMP' . str_pad((string) $log->user_id, 5, '0', STR_PAD_LEFT);
            $log->matched_employee = $matchedEmployees->get($log->user_id)
                ?? $matchedEmployees->get($paddedId)
                ?? $employeesById->get(ctype_digit((string) $log->user_id) ? (int) $log->user_id : null);

            return $log;
        });

        $databaseStats = DB::table('attendance_logs')
            ->selectRaw('COUNT(*) AS total, MIN(scan_time) AS oldest_scan, MAX(scan_time) AS newest_scan')
            ->first();
        $machines = AttendanceLog::query()->select('machine_sn')->distinct()->orderBy('machine_sn')->pluck('machine_sn');
        $employees = Employee::query()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'employee_id', 'position']);
        $matchingCount = (clone $query)->reorder()->count();

        return view('reports.attendance-raw', compact('logs', 'employees', 'machines', 'databaseStats', 'matchingCount', 'filters'));
    }
}
