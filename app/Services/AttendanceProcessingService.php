<?php

namespace App\Services;

use App\Models\AttendanceLog;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\SeasonalSchedule;
use App\Models\Permit;
use App\Models\WorkSetting;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AttendanceProcessingService
{
    public const MIN_BREAK_IN_MARGIN_MINUTES = 15;

    /**
     * Proses absensi harian satu karyawan.
     *
     * @return array{
     *   date: string,
     *   present: bool,
     *   schedule: array,
     *   check_locks: array<string, ?array>,
     *   late_minutes: int,
     *   early_leave_minutes: int,
     *   total_work_minutes: int,
     *   ignored_scans: array
     * }
     */
    public function prepareReportContext(Collection $employees, Carbon $start, Carbon $end): array
    {
        $employeeIds = $employees->pluck('id')->all();
        $userIds = $employees->flatMap(fn (Employee $employee) => $employee->getAdmsUserIds())->unique()->values();

        $logs = AttendanceLog::query()
            ->whereIn('user_id', $userIds)
            ->whereBetween('scan_time', [$start->copy()->startOfDay(), $end->copy()->addDay()->setTime(7, 0)])
            ->orderBy('scan_time')
            ->get();

        $employeeIdsByUser = [];
        foreach ($employees as $employee) {
            foreach ($employee->getAdmsUserIds() as $userId) {
                $employeeIdsByUser[(string) $userId][] = $employee->id;
            }
        }

        $logsByEmployeeDate = [];
        foreach ($logs as $log) {
            foreach ($employeeIdsByUser[(string) $log->user_id] ?? [] as $employeeId) {
                $logsByEmployeeDate[$employeeId][$log->scan_time->toDateString()][] = $log;
            }
        }
        $logsByEmployeeDate = collect($logsByEmployeeDate)
            ->map(fn ($days) => collect($days)->map(fn ($dayLogs) => collect($dayLogs)));

        $permitsByEmployeeDate = Permit::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('permit_date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->groupBy('employee_id')
            ->map(fn ($permits) => $permits->groupBy(fn (Permit $permit) => $permit->permit_date->toDateString()));

        $employeeSchedules = EmployeeSchedule::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('effective_from')->orWhere('effective_from', '<=', $end->toDateString()))
            ->orderByDesc('effective_from')
            ->get()
            ->groupBy('employee_id');

        $workSettings = WorkSetting::query()
            ->with('golongans')
            ->where('is_active', true)
            ->orderByRaw('CASE WHEN day IS NULL THEN 1 ELSE 0 END ASC')
            ->get();

        $seasonalSchedules = SeasonalSchedule::query()
            ->active()
            ->where('start_date', '<=', $end->toDateString())
            ->where(fn ($query) => $query->whereNull('end_date')->orWhere('end_date', '>=', $start->toDateString()))
            ->orderByDesc('start_date')
            ->get();

        return compact('logsByEmployeeDate', 'permitsByEmployeeDate', 'employeeSchedules', 'workSettings', 'seasonalSchedules');
    }

    public function processDay(Employee $employee, Carbon $date, ?array $reportContext = null): array
    {
        if ($employee->is_night_guard) {
            return $this->processNight($employee, $date, $reportContext);
        }
        $userIds = $employee->getAdmsUserIds();

        $logs = $reportContext
            ? $this->reportLogs($employee, $date->copy()->startOfDay(), $date->copy()->endOfDay(), $reportContext)
            : AttendanceLog::whereIn('user_id', $userIds)
                ->whereBetween('scan_time', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
                ->orderBy('scan_time')
                ->get();

        $schedule = $this->resolveSchedule($employee, $date, $reportContext);

        $result = [
            'date' => $date->toDateString(),
            'present' => false,
            'schedule' => $schedule,
            'check_locks' => [
                'check_in' => null,
                'break_out' => null,
                'break_in' => null,
                'check_out' => null,
            ],
            'late_minutes' => 0,
            'late_break_in_minutes' => 0,
            'early_leave_minutes' => 0,
            'overtime_minutes' => 0,
            'total_work_minutes' => 0,
            'is_anomaly' => false,
            'anomaly_reason' => null,
            'ignored_scans' => [],
        ];

        if ($logs->isEmpty()) {
            return $result;
        }

        $result['present'] = true;

        $checkInTime = $date->copy()->setTimeFromTimeString($schedule['check_in_time']);
        $breakOutTime = $date->copy()->setTimeFromTimeString($schedule['break_out_time']);
        $breakInTime = $date->copy()->setTimeFromTimeString($schedule['break_in_time']);
        $checkOutTime = $date->copy()->setTimeFromTimeString($schedule['check_out_time']);
        $tolerance = (int) $schedule['late_tolerance_minutes'];
        $minBreakIn = $breakInTime->copy()->subMinutes(self::MIN_BREAK_IN_MARGIN_MINUTES);

        [$checkLocks, $ignored, $isAnomaly, $anomalyReason] = $this->classifyCheckLocksWithBriefing(
            $logs,
            $date,
            $schedule,
            $minBreakIn,
            $breakOutTime
        );

        $result['check_locks'] = $checkLocks;
        $result['ignored_scans'] = $ignored;
        $result['is_anomaly'] = $isAnomaly;
        $result['anomaly_reason'] = $anomalyReason;

        if ($schedule['source'] === 'jaga_malam') {
            $result['check_locks'] = $checkLocks;
            $result['is_anomaly'] = $isAnomaly;
            $result['anomaly_reason'] = $anomalyReason;
            $result['present'] = (bool) $checkLocks['check_in'];
            if ($checkLocks['check_in']) {
                $result['late_minutes'] = $checkLocks['check_in']['scan_time']->gt($checkInTime)
                    ? (int) $checkInTime->diffInMinutes($checkLocks['check_in']['scan_time']) : 0;
            }
            if ($checkLocks['check_out']) {
                $result['early_leave_minutes'] = $checkLocks['check_out']['scan_time']->lt($checkOutTime)
                    ? (int) $checkLocks['check_out']['scan_time']->diffInMinutes($checkOutTime) : 0;
            }
            if ($checkLocks['check_in'] && $checkLocks['check_out']) {
                $result['total_work_minutes'] = (int) $checkLocks['check_in']['scan_time']->diffInMinutes($checkLocks['check_out']['scan_time']);
            }
            return $result;
        }

        if ($checkLocks['check_in']) {
            $expectedCheckIn = $checkInTime->copy()->addMinutes($tolerance);
            if ($checkLocks['check_in']['scan_time']->gt($expectedCheckIn)) {
                $result['late_minutes'] = (int) $expectedCheckIn->diffInMinutes($checkLocks['check_in']['scan_time']);
            }
        }

        if ($checkLocks['check_out']) {
            if ($checkLocks['check_out']['scan_time']->lt($checkOutTime)) {
                $result['early_leave_minutes'] = (int) $checkLocks['check_out']['scan_time']->diffInMinutes($checkOutTime);
            }

            // Aturan Lembur Briefing: Lembur dihitung jika jam pulang > 1 jam setelah jadwal pulang
            $otThreshold = (int) config('payroll_rules.overtime_threshold_minutes', 60);
            $overtimeStartTime = $checkOutTime->copy()->addMinutes($otThreshold);
            if ($checkLocks['check_out']['scan_time']->gte($overtimeStartTime)) {
                $result['overtime_minutes'] = (int) $checkOutTime->diffInMinutes($checkLocks['check_out']['scan_time']);
            }
        }

        if ($checkLocks['break_in']) {
            if ($checkLocks['break_in']['scan_time']->gt($breakInTime)) {
                $result['late_break_in_minutes'] = (int) $breakInTime->diffInMinutes($checkLocks['break_in']['scan_time']);
            }
        }

        $result['total_work_minutes'] = $this->computeWorkMinutes($checkLocks);

        return $result;
    }


    /**
     * Proses absensi jaga malam (17:00 - 07:00 keesokan harinya).
     */
    public function processNight(Employee $employee, Carbon $date, ?array $reportContext = null): array
    {
        $result = [
            'date' => $date->toDateString(),
            'present' => false,
            'schedule' => [
                'check_in_time' => '17:00:00',
                'check_out_time' => '07:00:00',
                'late_tolerance_minutes' => 0,
                'source' => 'jaga_malam',
            ],
            'check_locks' => [
                'check_in' => null,
                'break_out' => null,
                'break_in' => null,
                'check_out' => null,
            ],
            'late_minutes' => 0,
            'late_break_in_minutes' => 0,
            'early_leave_minutes' => 0,
            'overtime_minutes' => 0,
            'total_work_minutes' => 0,
            'is_anomaly' => false,
            'anomaly_reason' => null,
            'ignored_scans' => [],
        ];

        $windowStart = $date->copy()->setTime(16, 0);
        $windowEnd = $date->copy()->addDay()->setTime(7, 0);

        $userIds = $employee->getAdmsUserIds();

        $logs = $reportContext
            ? $this->reportLogs($employee, $windowStart, $windowEnd, $reportContext)
            : AttendanceLog::whereIn('user_id', $userIds)
                ->whereBetween('scan_time', [$windowStart, $windowEnd])
                ->orderBy('scan_time')
                ->get();

        if ($logs->isEmpty()) {
            return $result;
        }

        $result['check_locks']['check_in'] = $this->mapLog($logs->first());

        $outLogs = $logs->filter(fn ($log) => $log->scan_time->gte($date->copy()->addDay()->startOfDay()));
        if ($outLogs->isNotEmpty()) {
            $result['check_locks']['check_out'] = $this->mapLog($outLogs->last());
        }

        $result['present'] = (bool) $result['check_locks']['check_in'];

        if (! $result['present']) {
            return $result;
        }

        $expectedIn = $date->copy()->setTime(17, 0);
        $expectedOut = $date->copy()->addDay()->setTime(7, 0);

        if ($result['check_locks']['check_in']) {
            $scanIn = $result['check_locks']['check_in']['scan_time'];
            if ($scanIn->gt($expectedIn)) {
                $result['late_minutes'] = (int) $expectedIn->diffInMinutes($scanIn);
            }
        }

        if ($result['check_locks']['check_out']) {
            $scanOut = $result['check_locks']['check_out']['scan_time'];
            if ($scanOut->lt($expectedOut)) {
                $result['early_leave_minutes'] = (int) $scanOut->diffInMinutes($expectedOut);
            }
        }

        if ($result['check_locks']['check_in'] && $result['check_locks']['check_out']) {
            $result['total_work_minutes'] = max(0, (int) $result['check_locks']['check_in']['scan_time']
                ->diffInMinutes($result['check_locks']['check_out']['scan_time']));
        }

        return $result;
    }

    /**
     * Proses absensi satu bulan untuk satu karyawan (untuk laporan rincian & payroll).
     */
    public function processMonth(Employee $employee, int $year, int $month, ?array $reportContext = null): array
    {
        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $report = [
            'schedule' => $this->resolveSchedule($employee, $start, $reportContext),
            'total_days' => 0,
            'days_present' => 0,
            'total_late_minutes' => 0,
            'days_late' => 0,
            'total_late_break_in_minutes' => 0,
            'days_late_break_in' => 0,
            'total_early_leave_minutes' => 0,
            'total_work_minutes' => 0,
            'daily_details' => [],
        ];

        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $day = $this->processDay($employee, $date->copy(), $reportContext);
            $day['is_weekend'] = $date->isWeekend();

            if ($day['present']) {
                $report['days_present']++;
                $report['total_late_minutes'] += $day['late_minutes'];
                if ($day['late_minutes'] > 0) {
                    $report['days_late']++;
                }
                $report['total_late_break_in_minutes'] += $day['late_break_in_minutes'];
                if ($day['late_break_in_minutes'] > 0) {
                    $report['days_late_break_in']++;
                }
                $report['total_early_leave_minutes'] += $day['early_leave_minutes'];
                $report['total_work_minutes'] += $day['total_work_minutes'];
            }

            $report['daily_details'][] = $day;
        }

        $report['total_days'] = $end->day;

        return $report;
    }

    /**
     * Resolve jadwal kerja untuk tanggal tertentu dengan hirarki:
     * 1. Jam Kerja Musiman (SeasonalSchedule aktif) — force jam masuk / delta menit,
     *    diterapkan paling akhir sehingga menang atas jadwal lain untuk jam masuk/pulang.
     * 2. Jam Kerja Khusus (EmployeeSchedule aktif & sudah efektif) — override per field.
     * 3. Setting Jam Kerja per Golongan (WorkSetting) — fallback terakhir.
     * Keterlambatan, lembur, dan checklock selalu dihitung dari hasil hirarki ini (processDay).
     */
    public function resolveSchedule(Employee $employee, Carbon $date, ?array $reportContext = null): array
    {
        if ($employee->is_night_guard) {
            return [
                'check_in_time' => '17:00:00',
                'check_out_time' => '07:00:00',
                'break_out_time' => '00:00:00',
                'break_in_time' => '00:00:00',
                'late_tolerance_minutes' => 0,
                'source' => 'jaga_malam',
            ];
        }
        $default = $reportContext
            ? $this->reportWorkSetting($employee->golongan_id, $date, $reportContext['workSettings'])
            : WorkSetting::getActiveForGolongan($employee->golongan_id, $date);

        $schedule = $reportContext
            ? ($reportContext['employeeSchedules']->get($employee->id, collect())->first(fn ($item) => ! $item->effective_from || $item->effective_from->lte($date)))
            : $employee->activeSchedule()
                ->where(function ($q) use ($date) {
                    $q->whereNull('effective_from')->orWhere('effective_from', '<=', $date->toDateString());
                })
                ->first();

        $data = [
            'check_in_time' => $schedule?->check_in_time ?? $default?->check_in_time ?? '08:00:00',
            'break_out_time' => $schedule?->break_out_time ?? $default?->break_out_time ?? '12:00:00',
            'break_in_time' => $schedule?->break_in_time ?? $default?->break_in_time ?? '13:00:00',
            'check_out_time' => $schedule?->check_out_time ?? $default?->check_out_time ?? '17:00:00',
            'late_tolerance_minutes' => $schedule?->late_tolerance_minutes ?? $default?->late_tolerance_minutes ?? 15,
            'source' => $schedule ? 'employee_schedule' : 'global',
        ];

        $seasonal = $reportContext
            ? $reportContext['seasonalSchedules']->first(fn ($item) => $item->start_date->lte($date) && (! $item->end_date || $item->end_date->gte($date)))
            : SeasonalSchedule::forDate($date);
        if ($seasonal) {
            $data['seasonal'] = $seasonal->name;

            $checkIn = Carbon::parse($data['check_in_time']);
            $checkOut = Carbon::parse($data['check_out_time']);

            if ($seasonal->force_check_in_time) {
                $checkIn = Carbon::parse($seasonal->force_check_in_time);
            } else {
                $checkIn->addMinutes((int) $seasonal->check_in_delta_minutes);
            }

            $checkOut->addMinutes((int) $seasonal->check_out_delta_minutes);

            $data['check_in_time'] = $checkIn->format('H:i:s');
            $data['check_out_time'] = $checkOut->format('H:i:s');
        }

        return $data;
    }

    private function reportLogs(Employee $employee, Carbon $start, Carbon $end, array $reportContext): Collection
    {
        $employeeDays = $reportContext['logsByEmployeeDate']->get($employee->id, collect());

        if (! $employee->is_night_guard) {
            return $employeeDays->get($start->toDateString(), collect());
        }

        $todayLogs = $employeeDays->get($start->toDateString(), collect())
            ->filter(fn (AttendanceLog $log) => $log->scan_time->gte($start));
        $tomorrowLogs = $employeeDays->get($start->copy()->addDay()->toDateString(), collect())
            ->filter(fn (AttendanceLog $log) => $log->scan_time->lte($end));

        return $todayLogs->concat($tomorrowLogs)->values();
    }

    private function reportWorkSetting(?int $golonganId, Carbon $date, Collection $workSettings): ?WorkSetting
    {
        $dayName = match ($date->dayOfWeek) {
            1 => 'Senin',
            2 => 'Selasa',
            3 => 'Rabu',
            4 => 'Kamis',
            5 => 'Jumat',
            6 => 'Sabtu',
            0 => 'Minggu',
        };

        foreach ($golonganId ? [$golonganId, null] : [null] as $candidateGolongan) {
            foreach ($workSettings as $setting) {
                $matchesGolongan = $candidateGolongan === null
                    ? $setting->golongan_id === null
                    : ((int) $setting->golongan_id === $candidateGolongan || $setting->golongans->contains('id', $candidateGolongan));

                if (! $matchesGolongan) {
                    continue;
                }

                if ($setting->day && ! in_array($dayName, explode(',', $setting->day), true)) {
                    continue;
                }

                return $setting;
            }
        }

        return null;
    }

    /**
     * Helper untuk klasifikasi range waktu check-lock berdasarkan konfigurasi briefing
     */
    public function classifyTimeRanges(array $times): array
    {
        $ranges = config('payroll_rules.checklock_ranges', [
            'masuk' => ['start' => '06:00:00', 'end' => '09:00:00'],
            'istirahat' => ['start' => '11:00:00', 'end' => '12:29:59'],
            'masuk_istirahat' => ['start' => '12:30:00', 'end' => '13:30:00'],
            'pulang' => ['start' => '15:30:00', 'end' => '20:00:00'],
        ]);

        $result = [
            'check_in' => null,
            'break_out' => null,
            'break_in' => null,
            'check_out' => null,
        ];

        foreach ($times as $time) {
            $t = is_string($time) ? $time : $time->format('H:i:s');
            if ($t >= $ranges['masuk']['start'] && $t <= $ranges['masuk']['end']) {
                $result['check_in'] = $result['check_in'] ?? $t;
            } elseif ($t >= $ranges['istirahat']['start'] && $t <= $ranges['istirahat']['end']) {
                $result['break_out'] = $result['break_out'] ?? $t;
            } elseif ($t >= $ranges['masuk_istirahat']['start'] && $t <= $ranges['masuk_istirahat']['end']) {
                $result['break_in'] = $result['break_in'] ?? $t;
            } elseif ($t >= $ranges['pulang']['start'] && $t <= $ranges['pulang']['end']) {
                $result['check_out'] = $result['check_out'] ?? $t;
            }
        }

        return $result;
    }

    /**
     * Hitung menit lembur jika jam pulang >= 60 menit setelah jadwal pulang (briefing rule)
     */
    public function calculateOvertimeMinutes($actualCheckOut, $scheduledCheckOut): int
    {
        $actual = is_string($actualCheckOut) ? Carbon::parse($actualCheckOut) : $actualCheckOut;
        $sched = is_string($scheduledCheckOut) ? Carbon::parse($scheduledCheckOut) : $scheduledCheckOut;

        $otThreshold = (int) config('payroll_rules.overtime_threshold_minutes', 60);
        $overtimeStart = $sched->copy()->addMinutes($otThreshold);

        if ($actual->gte($overtimeStart)) {
            return (int) $sched->diffInMinutes($actual);
        }

        return 0;
    }

    /**
     * Klasifikasikan scan menjadi 4 check-lock sesuai range briefing & deteksi anomali:
     * 1. Masuk           : 06:00 - 09:00
     * 2. Istirahat       : 11:00 - 12:29:59
     * 3. Masuk Istirahat : 12:30 - 13:30
     * 4. Pulang          : 15:30 - 20:00
     */
    private function classifyCheckLocksWithBriefing(
        Collection $logs,
        Carbon $date,
        array $schedule,
        Carbon $minBreakIn,
        Carbon $breakOutTime
    ): array {
        if (($schedule['source'] ?? null) === 'jaga_malam') {
            $checkLocks = ['check_in' => null, 'break_out' => null, 'break_in' => null, 'check_out' => null];
            $in = $logs->filter(fn ($log) => $log->scan_time->betweenIncluded($date->copy()->setTime(16, 0), $date->copy()->setTime(23, 59, 59)));
            $out = $logs->filter(fn ($log) => $log->scan_time->betweenIncluded($date->copy()->addDay()->startOfDay(), $date->copy()->addDay()->setTime(7, 0)));
            if ($in->isNotEmpty()) $checkLocks['check_in'] = $this->mapLog($in->first());
            if ($out->isNotEmpty()) $checkLocks['check_out'] = $this->mapLog($out->last());
            return [$checkLocks, [], ! $checkLocks['check_in'] || ! $checkLocks['check_out'], ! $checkLocks['check_in'] || ! $checkLocks['check_out'] ? 'Checklock jaga malam tidak lengkap' : null];
        }
        $ranges = config('payroll_rules.checklock_ranges', [
            'masuk' => ['start' => '06:00:00', 'end' => '09:00:00'],
            'istirahat' => ['start' => '11:00:00', 'end' => '12:29:59'],
            'masuk_istirahat' => ['start' => '12:30:00', 'end' => '13:30:00'],
            'pulang' => ['start' => '15:30:00', 'end' => '20:00:00'],
        ]);

        if ($schedule['source'] === 'jaga_malam') {
            $checkLocks = ['check_in' => null, 'break_out' => null, 'break_in' => null, 'check_out' => null];
            $in = $logs->filter(fn ($log) => $log->scan_time->betweenIncluded($date->copy()->setTime(16, 0), $date->copy()->setTime(23, 59, 59)));
            $out = $logs->filter(fn ($log) => $log->scan_time->betweenIncluded($date->copy()->addDay()->startOfDay(), $date->copy()->addDay()->setTime(7, 0)));
            if ($in->isNotEmpty()) $checkLocks['check_in'] = $this->mapLog($in->first());
            if ($out->isNotEmpty()) $checkLocks['check_out'] = $this->mapLog($out->last());
            $missing = ! $checkLocks['check_in'] || ! $checkLocks['check_out'];
            return [$checkLocks, [], $missing, $missing ? 'Checklock jaga malam tidak lengkap' : null];
        }

        if ($schedule['source'] === 'employee_schedule') {
            [$checkLocks, $ignored] = $this->classifyCheckLocks($logs, $minBreakIn, $breakOutTime);
            $isAnomaly = $logs->count() < 4;
            $anomalyReason = $isAnomaly ? "Checklock hanya {$logs->count()} kali" : null;

            return [$checkLocks, $ignored, $isAnomaly, $anomalyReason];
        }

        $rInStart = $date->copy()->setTimeFromTimeString($ranges['masuk']['start']);
        $rInEnd = $date->copy()->setTimeFromTimeString($ranges['masuk']['end']);
        $rOutBreakStart = $date->copy()->setTimeFromTimeString($ranges['istirahat']['start']);
        $rOutBreakEnd = $date->copy()->setTimeFromTimeString($ranges['istirahat']['end']);
        $rInBreakStart = $date->copy()->setTimeFromTimeString($ranges['masuk_istirahat']['start']);
        $rInBreakEnd = $date->copy()->setTimeFromTimeString($ranges['masuk_istirahat']['end']);
        $rOutStart = $date->copy()->setTimeFromTimeString($ranges['pulang']['start']);
        $rOutEnd = $date->copy()->setTimeFromTimeString($ranges['pulang']['end']);

        // Adaptasi dinamis untuk Jam Kerja Musiman & Khusus
        if (! empty($schedule['check_out_time'])) {
            $schedOut = $date->copy()->setTimeFromTimeString($schedule['check_out_time']);
            if ($schedOut->copy()->subMinutes(30)->lt($rOutStart)) {
                $rOutStart = $schedOut->copy()->subMinutes(30);
            }
        }
        if (! empty($schedule['check_in_time'])) {
            $schedIn = $date->copy()->setTimeFromTimeString($schedule['check_in_time']);
            if ($schedIn->copy()->subMinutes(60)->lt($rInStart)) {
                $rInStart = $schedIn->copy()->subMinutes(60);
            }
            if ($schedIn->copy()->addMinutes(60)->gt($rInEnd)) {
                $rInEnd = $schedIn->copy()->addMinutes(60);
            }
        }

        $checkLocks = [
            'check_in' => null,
            'break_out' => null,
            'break_in' => null,
            'check_out' => null,
        ];

        // Cari match pada range briefing
        $inCandidates = $logs->filter(fn ($l) => $l->scan_time->betweenIncluded($rInStart, $rInEnd));
        $breakOutCandidates = $logs->filter(fn ($l) => $l->scan_time->betweenIncluded($rOutBreakStart, $rOutBreakEnd) && ! $l->is($logs->first()));
        $breakInCandidates = $logs->filter(fn ($l) => $l->scan_time->betweenIncluded($rInBreakStart, $rInBreakEnd));
        $outCandidates = $logs->filter(fn ($l) => $l->scan_time->betweenIncluded($rOutStart, $rOutEnd));

        if ($inCandidates->isNotEmpty()) {
            $checkLocks['check_in'] = $this->mapLog($inCandidates->first());
        }
        if ($breakOutCandidates->isNotEmpty()) {
            $checkLocks['break_out'] = $this->mapLog($breakOutCandidates->first());
        }
        if ($breakInCandidates->isNotEmpty()) {
            $checkLocks['break_in'] = $this->mapLog($breakInCandidates->first());
        }
        if ($outCandidates->isNotEmpty()) {
            $checkLocks['check_out'] = $this->mapLog($outCandidates->last());
        }

        // Kumpulkan ignored scans
        $ignored = [];
        foreach ($logs as $log) {
            $isUsed = array_filter($checkLocks, fn ($c) => $c && $c['scan_time']->equalTo($log->scan_time));
            if (empty($isUsed)) {
                $ignored[] = [
                    'scan_time' => $log->scan_time->format('Y-m-d H:i:s'),
                    'status' => $log->status,
                ];
            }
        }

        // Deteksi Anomali sesuai briefing:
        $isAnomaly = false;
        $reasons = [];

        if ($logs->count() < 4) {
            $isAnomaly = true;
            $reasons[] = "Checklock hanya {$logs->count()} kali (kurang dari 4x)";
        }

        $outsideRange = $logs->filter(function ($l) use ($rInStart, $rInEnd, $rOutBreakStart, $rOutBreakEnd, $rInBreakStart, $rInBreakEnd, $rOutStart, $rOutEnd) {
            return ! (
                $l->scan_time->betweenIncluded($rInStart, $rInEnd) ||
                $l->scan_time->betweenIncluded($rOutBreakStart, $rOutBreakEnd) ||
                $l->scan_time->betweenIncluded($rInBreakStart, $rInBreakEnd) ||
                $l->scan_time->betweenIncluded($rOutStart, $rOutEnd)
            );
        });

        if ($outsideRange->isNotEmpty()) {
            $isAnomaly = true;
            $reasons[] = 'Checklock di luar range jam';
        }

        if (
            ($checkLocks['check_in'] && $checkLocks['break_out'] && $checkLocks['check_in']['scan_time']->gte($checkLocks['break_out']['scan_time'])) ||
            ($checkLocks['break_out'] && $checkLocks['break_in'] && $checkLocks['break_out']['scan_time']->gte($checkLocks['break_in']['scan_time'])) ||
            ($checkLocks['break_in'] && $checkLocks['check_out'] && $checkLocks['break_in']['scan_time']->gte($checkLocks['check_out']['scan_time']))
        ) {
            $isAnomaly = true;
            $reasons[] = 'Urutan checklock tidak sesuai';
        }

        if (empty($checkLocks['check_in']) || empty($checkLocks['check_out'])) {
            $isAnomaly = true;
            $reasons[] = 'Checklock tidak lengkap';
        }

        return [$checkLocks, $ignored, $isAnomaly, implode(', ', array_unique($reasons)) ?: null];
    }

    /**
     * Klasifikasikan scan menjadi 4 check-lock dengan proteksi anti-kecurangan.
     *
     * Aturan:
     * - check_in  = scan pertama hari itu
     * - break_out = scan yang paling dekat dengan jam keluar istirahat
     *               (scan curang seperti 12:30 tidak akan terpilih karena
     *                jaraknya lebih jauh dari break_out 12:00)
     * - break_in  = scan pertama >= batas minimal masuk istirahat (12:45)
     * - check_out = scan terakhir setelah break_in
     * - scan yang tidak masuk slot dianggap tidak sah / di-skip
     */
    private function classifyCheckLocks(Collection $logs, Carbon $minBreakIn, Carbon $breakOutTime): array
    {
        $checkLocks = [
            'check_in' => null,
            'break_out' => null,
            'break_in' => null,
            'check_out' => null,
        ];
        $ignored = [];

        $checkLocks['check_in'] = $this->mapLog($logs->first());

        $lunchRegion = $logs->filter(fn ($log) => $log->scan_time->lt($minBreakIn) && ! $log->is($logs->first()));
        $afterBreakIn = $logs->filter(fn ($log) => $log->scan_time->gte($minBreakIn));

        if ($lunchRegion->isNotEmpty()) {
            $checkLocks['break_out'] = $lunchRegion->sortBy(
                fn ($log) => abs($log->scan_time->diffInMinutes($breakOutTime))
            )->first();
        }

        if ($afterBreakIn->isNotEmpty()) {
            $checkLocks['break_in'] = $this->mapLog($afterBreakIn->first());
            $checkLocks['check_out'] = $this->mapLog($afterBreakIn->last());
        }

        // Scan yang tidak masuk slot dianggap tidak sah (anti-fraud).
        foreach ($logs as $log) {
            $isUsed = array_filter($checkLocks, fn ($c) => $c && $c['scan_time']->equalTo($log->scan_time));
            if (empty($isUsed)) {
                $ignored[] = [
                    'scan_time' => $log->scan_time->format('Y-m-d H:i:s'),
                    'status' => $log->status,
                ];
            }
        }

        return [$checkLocks, $ignored];
    }

    private function mapLog(AttendanceLog $log): array
    {
        return [
            'scan_time' => $log->scan_time,
            'status' => $log->status,
            'log_id' => $log->id,
        ];
    }

    private function computeWorkMinutes(array $checkLocks): int
    {
        $total = 0;

        if ($checkLocks['check_in'] && $checkLocks['break_out']) {
            $total += (int) $checkLocks['check_in']['scan_time']->diffInMinutes($checkLocks['break_out']['scan_time']);
        }

        if ($checkLocks['break_in'] && $checkLocks['check_out']) {
            $total += (int) $checkLocks['break_in']['scan_time']->diffInMinutes($checkLocks['check_out']['scan_time']);
        }

        // Jika tidak ada punch istirahat, hitung langsung masuk -> pulang.
        if ($checkLocks['check_in'] && $checkLocks['check_out'] && ! $checkLocks['break_in']) {
            $total = (int) $checkLocks['check_in']['scan_time']->diffInMinutes($checkLocks['check_out']['scan_time']);
        }

        return max(0, $total);
    }
}
