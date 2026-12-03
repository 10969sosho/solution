<?php

namespace App\Http\Controllers;

use App\Models\AttendanceCompilation;
use App\Models\DailyAttendance;
use App\Models\Employee;
use App\Models\Permit;
use App\Models\PotonganTerlambat;
use App\Services\AttendanceProcessingService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AttendanceDailyController extends Controller
{
    public function __construct(private AttendanceProcessingService $attendanceService) {}

    /**
     * MODUL 5: List Kompilasi Harian
     * Menampilkan daftar seluruh tanggal dalam 1 bulan beserta status datanya (Draft, Lock, Fix).
     */
    public function compilation(Request $request)
    {
        $year = (int) $request->input('year', now()->year);
        $month = (int) $request->input('month', now()->month);

        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $days = [];
        $totalDays = $end->day;

        for ($d = 1; $d <= $totalDays; $d++) {
            $date = Carbon::create($year, $month, $d);
            $dateStr = $date->toDateString();
            $status = 'asli';

            $days[] = [
                'day' => $d,
                'date' => $dateStr,
                'day_name' => $date->locale('id')->isoFormat('dddd'),
                'is_weekend' => $date->isWeekend(),
                'status' => $status,
                'compilation' => null,
            ];
        }

        return view('attendance.compilation', compact(
            'days',
            'year',
            'month',
            'totalDays'
        ));
    }

    /**
     * MODUL 4: Absen Daily (Harian Seluruh Karyawan)
     * Data absensi seluruh karyawan dalam 1 hari dengan deteksi anomali (highlight kuning),
     * edit manual, keterangan izin, dan penanda sumber data.
     */
    public function daily(Request $request)
    {
        $dateStr = $request->input('date', now()->toDateString());
        $date = Carbon::parse($dateStr);

        $compilation = null;

        $filter = $request->input('filter', 'all');
        $selectedMachine = $request->input('machine', 'all');

        $devices = \App\Models\Device::with('lokasi')->orderBy('name')->get();
        $registeredSns = $devices->pluck('serial_number')->filter()->toArray();
        $otherSns = \App\Models\AttendanceLog::whereNotNull('machine_sn')
            ->where('machine_sn', '!=', '')
            ->whereNotIn('machine_sn', $registeredSns)
            ->distinct()
            ->pluck('machine_sn')
            ->toArray();

        $employees = Employee::query()
            ->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->search.'%'))
            ->with(['golongan', 'jabatan', 'lokasi'])
            ->orderBy('name')
            ->get();

        $permits = Permit::whereDate('permit_date', $dateStr)->get();
        $permitsByEmployee = $permits->groupBy('employee_id');

        $logsOnDate = \App\Models\AttendanceLog::with('device.lokasi')
            ->where(function ($q) use ($dateStr) {
                $q->whereDate('scan_time', $dateStr)
                    ->orWhere(function ($overnight) use ($dateStr) {
                        $overnight->whereDate('scan_time', Carbon::parse($dateStr)->addDay()->toDateString())
                            ->whereTime('scan_time', '<=', '07:00:00');
                    });
            })->get();

        $logsByUserId = [];
        foreach ($logsOnDate as $log) {
            $uid = trim((string) $log->user_id);
            $logsByUserId[$uid][] = $log;

            $digits = preg_replace('/\D/', '', $uid);
            if ($digits !== '') {
                $cleanDigits = ltrim($digits, '0') ?: '0';
                $logsByUserId['num_'.$cleanDigits][] = $log;
            }
        }

        // Sinkronkan atau ambil data absensi harian karyawan
        $dailyRecords = [];
        foreach ($employees as $employee) {
            $employeeLogsById = $logsByUserId;
            $record = DailyAttendance::where('date', $dateStr)
                ->where('employee_id', $employee->id)
                ->first();

            if (! $record) {
                $record = $this->createDailyRecord($employee, $date, $permits);
            } elseif (empty($record->edited_fields) && ! $record->is_fixed) {
                $record = $this->syncDailyRecord($record, $employee, $date, $permits);
            }

            if (($filter === 'anomaly' && ! $record->is_anomaly) || ($filter === 'normal' && $record->is_anomaly)) {
                continue;
            }

            // Ambil logs untuk employee ini
            $empLogs = collect();
            foreach ($employee->getAdmsUserIds() as $uid) {
                if (isset($employeeLogsById[$uid])) {
                    $empLogs = $empLogs->merge($employeeLogsById[$uid]);
                }
            }
            if ($empLogs->isEmpty() && isset($employeeLogsById[$employee->employee_id])) {
                $empLogs = collect($employeeLogsById[$employee->employee_id]);
            }
            if ($empLogs->isEmpty() && isset($employeeLogsById[(string) $employee->id])) {
                $empLogs = collect($employeeLogsById[(string) $employee->id]);
            }
            $empLogs = $empLogs->unique('id');
            $machines = $empLogs->map(function ($log) {
                $dev = $log->device;
                if ($dev) {
                    $name = $dev->name;
                    $lokasi = ($dev->lokasi) ? $dev->lokasi->name : null;
                    $display = ($lokasi && !str_contains(strtolower($name), strtolower($lokasi)))
                        ? "{$name} ({$lokasi})"
                        : $name;
                } else {
                    $name = 'Mesin Belum Terdaftar';
                    $lokasi = null;
                    $display = $name;
                }
                return [
                    'sn' => $log->machine_sn,
                    'name' => $name,
                    'location' => $lokasi,
                    'display' => $display,
                ];
            })->unique('sn')->values()->toArray();

            // Filter berdasarkan mesin jika dipilih
            if ($selectedMachine !== 'all' && ! empty($selectedMachine)) {
                $hasScanned = collect($machines)->contains(fn ($m) => $m['sn'] === $selectedMachine);
                if (! $hasScanned) {
                    continue;
                }
            }

            $dailyRecords[] = [
                'employee' => $employee,
                'attendance' => $record,
                'machines' => $machines,
            ];
        }

        return view('attendance.daily', compact(
            'compilation',
            'dailyRecords',
            'dateStr',
            'filter',
            'permitsByEmployee',
            'devices',
            'otherSns',
            'selectedMachine'
        ));
    }

    /**
     * Simpan edit manual per karyawan beserta Izin / Jam / Keterangan
     */
    public function saveRow(Request $request, DailyAttendance $daily)
    {
        $validated = $request->validate([
            'keterangan' => 'nullable|in:hadir,izin,libur,alpha',
            'tipe_nominal_izin' => 'nullable|in:potong_gaji,tambah_gaji,tidak_potong',
            'nominal_izin' => 'nullable|numeric|min:0',
            'check_in' => 'nullable|date_format:H:i',
            'break_out' => 'nullable|date_format:H:i',
            'break_in' => 'nullable|date_format:H:i',
            'check_out' => 'nullable|date_format:H:i',
            'overtime_minutes' => 'nullable|integer|min:0',
            'anomaly_reason' => 'nullable|string|max:500',
        ]);

        if ($daily->employee?->is_night_guard && $request->filled('check_out')) {
            $submittedOut = Carbon::parse($daily->date->toDateString().' '.$validated['check_out']);
            if ($submittedOut->lt(Carbon::parse($daily->date->toDateString().' 12:00'))) {
                $submittedOut->addDay();
            }
            $validated['check_out'] = $submittedOut->format('H:i');
        }

        $updateData = [
            'keterangan' => $validated['keterangan'] ?? $daily->keterangan,
            'tipe_nominal_izin' => $validated['tipe_nominal_izin'] ?? $daily->tipe_nominal_izin,
            'nominal_izin' => $validated['nominal_izin'] ?? $daily->nominal_izin,
            'is_fixed' => false,
        ];

        // Lacak kolom jam yang diubah manual (Kelola Jam) agar bisa ditandai di Absen Daily.
        $edited = is_array($daily->edited_fields) ? $daily->edited_fields : [];

        $fields = $daily->employee?->is_night_guard ? ['check_in', 'check_out'] : ['check_in', 'break_out', 'break_in', 'check_out'];
        foreach ($fields as $field) {
            if ($request->has($field)) {
                $submitted = $validated[$field] ? $validated[$field].':00' : null;
                $current = $daily->{$field};

                if ($submitted !== $current) {
                    $edited[$field] = true;
                } else {
                    unset($edited[$field]);
                }

                $updateData[$field] = $submitted;
            }
        }

        if ($daily->employee?->is_night_guard && $request->filled('check_out')) {
            $edited['check_out'] = true;
        }

        $updateData['edited_fields'] = ! empty($edited) ? $edited : null;

        if ($request->has('overtime_minutes')) {
            $updateData['overtime_minutes'] = (int) $validated['overtime_minutes'];
        }
        if ($request->has('anomaly_reason')) {
            $updateData['anomaly_reason'] = $validated['anomaly_reason'];
        }

        $updateData['is_anomaly'] = false;

        $daily->update($updateData);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => $daily]);
        }

        return back()->with('success', 'Data absensi karyawan berhasil diperbarui');
    }

    /**
     * Endpoint lama dipertahankan untuk kompatibilitas; status lama tidak diubah.
     */
    public function updateStatus(Request $request)
    {
        $request->validate(['date' => 'required|date']);
        return back()->with('success', 'Data absensi tersimpan.');
    }

    /**
     * MODUL 3: Detail Absen Karyawan
     * Menampilkan detail absensi per nama karyawan dalam 1 bulan (tanggal 1 - 30/31).
     */
    public function employeeDetail(Request $request)
    {
        $year = (int) $request->input('year', now()->year);
        $month = (int) $request->input('month', now()->month);
        $employeeId = $request->input('employee_id');
        $search = $request->input('search');

        $employees = Employee::query()
            ->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->when($search, fn ($q) => $q->where('name', 'like', '%'.$search.'%'))
            ->orderBy('name')
            ->get();
        $employeeOptions = Employee::query()->where('status', 'active')
            ->when(! auth()->user()->isSuperAdmin() && ! auth()->user()->isAdmin(), fn ($q) => $q->whereIn('position', config('hrms.operational_positions', [])))
            ->orderBy('name')->get();

        $selectedEmployee = $employeeId ? $employeeOptions->firstWhere('id', (int) $employeeId) : $employees->first();

        $rows = [];
        $totalLateIn = 0;
        $totalLateBreakIn = 0;
        $totalLibur = 0;

        if ($selectedEmployee) {
            $start = Carbon::create($year, $month, 1)->startOfMonth();
            $end = $start->copy()->endOfMonth();

            $monthlyLogs = \App\Models\AttendanceLog::with('device.lokasi')
                ->whereIn('user_id', $selectedEmployee->getAdmsUserIds())
                ->whereBetween('scan_time', [$start->copy()->startOfDay(), $end->copy()->addDay()->endOfDay()])
                ->get()
                ->groupBy(fn ($log) => $log->scan_time->toDateString());
            for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
                $dateStr = $date->toDateString();
                $dayLogs = $monthlyLogs->get($dateStr, collect());
                if ($selectedEmployee->is_night_guard) {
                    $dayLogs = $dayLogs->merge($monthlyLogs->get($date->copy()->addDay()->toDateString(), collect())
                        ->filter(fn ($log) => $log->scan_time->format('H:i:s') <= '07:00:00'));
                }
                $dayMachines = $dayLogs->map(function ($log) {
                    $dev = $log->device;
                    if ($dev) {
                        $name = $dev->name;
                        $lokasi = ($dev->lokasi) ? $dev->lokasi->name : null;
                        return ($lokasi && !str_contains(strtolower($name), strtolower($lokasi)))
                            ? "{$name} ({$lokasi})"
                            : $name;
                    }
                    return 'Mesin Belum Terdaftar';
                })->unique()->implode(', ');
                $record = DailyAttendance::where('date', $dateStr)
                    ->where('employee_id', $selectedEmployee->id)
                    ->first();

                if (! $record) {
                    $dayData = $selectedEmployee->is_night_guard
                        ? $this->attendanceService->processNight($selectedEmployee, $date)
                        : $this->attendanceService->processDay($selectedEmployee, $date);
                    $checkIn = $dayData['check_locks']['check_in'] ? $dayData['check_locks']['check_in']['scan_time']->format('H:i') : '-';
                    $breakOut = $dayData['check_locks']['break_out'] ? $dayData['check_locks']['break_out']['scan_time']->format('H:i') : '-';
                    $breakIn = $dayData['check_locks']['break_in'] ? $dayData['check_locks']['break_in']['scan_time']->format('H:i') : '-';
                    $checkOut = $dayData['check_locks']['check_out'] ? $dayData['check_locks']['check_out']['scan_time']->format('H:i') : '-';
                    $lateIn = $dayData['late_minutes'];
                    $lateBreakIn = $dayData['late_break_in_minutes'];
                    $ket = $dayData['present'] ? 'Hadir' : ($date->isWeekend() ? 'Libur' : 'Alpha');
                } else {
                    $checkIn = $record->check_in ? substr($record->check_in, 0, 5) : '-';
                    $breakOut = $record->break_out ? substr($record->break_out, 0, 5) : '-';
                    $breakIn = $record->break_in ? substr($record->break_in, 0, 5) : '-';
                    $checkOut = $record->check_out ? substr($record->check_out, 0, 5) : '-';
                    $lateIn = $record->late_check_in_minutes;
                    $lateBreakIn = $record->late_break_in_minutes;
                    $ket = ucfirst($record->keterangan);
                }

                if ($selectedEmployee->is_night_guard && $checkOut !== '-') {
                    $checkOut .= ' (hari berikutnya)';
                }

                if (strtolower($ket) === 'libur') {
                    $totalLibur++;
                }

                $totalLateIn += $lateIn;
                $totalLateBreakIn += $lateBreakIn;

                $rows[] = [
                    'date' => $dateStr,
                    'day_num' => $date->day,
                    'day_name' => $date->locale('id')->isoFormat('dddd'),
                    'check_in' => $checkIn,
                    'break_out' => $breakOut,
                    'break_in' => $breakIn,
                    'check_out' => $checkOut,
                    'late_in' => $lateIn,
                    'late_break_in' => $lateBreakIn,
                    'keterangan' => $ket,
                    'total_libur_cumulative' => $totalLibur,
                    'machines' => $dayMachines ?: '-',
                ];
            }
        }

        return view('attendance.employee_detail', compact(
            'employees',
            'employeeOptions',
            'selectedEmployee',
            'year',
            'month',
            'rows',
            'totalLateIn',
            'totalLateBreakIn',
            'totalLibur',
            'search'
        ));
    }

    /**
     * MODUL 6: Rekap Bulanan
     * Menampilkan rekap absensi bulanan untuk ditarik secara manual ke payroll.
     */
    public function monthlyRecap(Request $request)
    {
        $year = (int) $request->input('year', now()->year);
        $month = (int) $request->input('month', now()->month);

        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $totalDays = $end->day;

        $permits = Permit::whereBetween('permit_date', [$start->toDateString(), $end->toDateString()])->get();

        $employees = Employee::query()
            ->where('status', 'active')
            ->with(['golongan', 'jabatan'])
            ->orderBy('name')
            ->get();

        // Role & Hak Akses Admin: Menu Rekap Bulanan tidak bisa melihat sesama Admin dan Mandor
        if (! auth()->user()->isSuperAdmin()) {
            $employees = $employees->reject(fn ($e) => $e->isMandorOrAdmin());
        }

        // Payroll must never depend on somebody opening every daily page first.
        foreach ($employees as $employee) {
            for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
                $datePermits = $permits->where('permit_date', $date->toDateString());
                $rec = DailyAttendance::where('date', $date->toDateString())->where('employee_id', $employee->id)->first();
                if (! $rec) {
                    $this->createDailyRecord($employee, $date, $datePermits);
                } elseif (empty($rec->edited_fields) && ! $rec->is_fixed) {
                    $this->syncDailyRecord($rec, $employee, $date, $datePermits);
                }
            }
        }
        $potonganMasters = PotonganTerlambat::all();

        $recap = [];

        foreach ($employees as $employee) {
            $dailies = DailyAttendance::whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->where('employee_id', $employee->id)
                ->get();

            $totalLateInMinutes = 0;
            $totalLateBreakInMinutes = 0;
            $nominalIzinTambah = 0;
            $nominalIzinPotong = 0;
            $totalLiburDays = 0.0;
            $totalOvertimeMinutes = 0;

            foreach ($dailies as $d) {
                // Hari dengan izin: keterlambatan diabaikan (tanpa potongan terlambat
                // otomatis). Nominal potong izin dihitung dari menit izin harian.
                if ($d->isLateIgnored()) {
                    if ($d->tipe_nominal_izin === 'tambah_gaji') {
                        $nominalIzinTambah += (float) $d->nominal_izin;
                    } elseif ($d->tipe_nominal_izin === 'potong_gaji') {
                        $nominalIzinPotong += (float) $d->nominal_izin;
                    }
                } else {
                    $totalLateInMinutes += $d->late_check_in_minutes;
                    $totalLateBreakInMinutes += $d->late_break_in_minutes;
                }

                if ($d->keterangan === 'libur') {
                    $dateStr = $d->date instanceof \DateTimeInterface ? $d->date->format('Y-m-d') : substr((string) $d->date, 0, 10);
                    $p = $permits->first(fn ($item) => $item->employee_id == $employee->id && $item->permit_date->format('Y-m-d') === $dateStr && $item->type === \App\Models\Permit::TYPE_LIBUR);
                    if ($p && $p->leave_duration === 'setengah_hari') {
                        $totalLiburDays += 0.5;
                    } else {
                        $totalLiburDays += 1.0;
                    }
                }

                $totalOvertimeMinutes += $d->overtime_minutes;
            }

            // Hitung potongan terlambat dari akumulasi sebulan vs master potongan
            $nominalPotonganMasukKerja = $this->lookupPotonganFine($employee, $totalLateInMinutes, 'masuk_kerja', $potonganMasters);
            $nominalPotonganSetelahIstirahat = $this->lookupPotonganFine($employee, $totalLateBreakInMinutes, 'setelah_istirahat', $potonganMasters);
            $totalNominalTerlambat = $nominalPotonganMasukKerja + $nominalPotonganSetelahIstirahat;

            // Aturan Jatah Libur & Potongan Libur (reset tiap tanggal 1 tanpa menghilangkan sisa libur bulan lalu)
            $quota = $employee->getEffectiveLeaveQuotaForMonth($year, $month);
            $hariPotongMasuk = max(0, $totalLiburDays - $quota);
            $sisaLibur = max(0, $quota - $totalLiburDays);

            $dailyRate = ((float) $employee->salary) / (int) config('payroll_rules.potongan_masuk.divider', 30);
            $nominalPotongMasuk = round($dailyRate * $hariPotongMasuk, 2);

            // Perhitungan Bonus Libur (Section 13 & 14 briefing) - variabel dari Master Bonus Libur
            $bonusSetting = \App\Models\BonusLiburSetting::current();
            $bonusLibur = 0;
            if ($sisaLibur > 0) {
                if ((float) $employee->salary >= (float) $bonusSetting->batas_gaji) {
                    $bonusLibur = round($dailyRate * (float) $bonusSetting->pengali_bonus * $sisaLibur, 2);
                } else {
                    $fullDays = floor($sisaLibur);
                    $hasHalf = ($sisaLibur - $fullDays) >= 0.5;
                    $bonusLibur = round(
                        ($fullDays * (float) $bonusSetting->bonus_satu_hari)
                        + ($hasHalf ? (float) $bonusSetting->bonus_setengah_hari : 0),
                        2
                    );
                }
            }

            // Uang Jaga Malam: nominal dari Data Karyawan (fallback ke ketentuan config)
            $uangJagaMalam = 0;
            if ($employee->is_night_guard) {
                if ((float) $employee->uang_jaga_malam > 0) {
                    $uangJagaMalam = (float) $employee->uang_jaga_malam;
                } elseif ($employee->isMandor()) {
                    $uangJagaMalam = (float) config('payroll_rules.uang_jaga_malam.mandor_bonus', 600000);
                } else {
                    $uangJagaMalam = (float) config('payroll_rules.uang_jaga_malam.default_bonus', 0);
                }
            }

            // Nominal Lembur (fleksibel: default per jam = Gaji / 173)
            $overtimeHours = $totalOvertimeMinutes / 60;
            $hourlyRate = ((float) $employee->salary > 0) ? round(((float) $employee->salary) / 173, 2) : 0;
            $nominalLembur = round($overtimeHours * $hourlyRate, 2);

            $recap[] = [
                'employee' => $employee,
                'total_late_in_minutes' => $totalLateInMinutes,
                'total_late_break_in_minutes' => $totalLateBreakInMinutes,
                'nominal_potongan_masuk_kerja' => $nominalPotonganMasukKerja,
                'nominal_potongan_setelah_istirahat' => $nominalPotonganSetelahIstirahat,
                'total_nominal_terlambat' => $totalNominalTerlambat,
                'nominal_izin_tambah' => $nominalIzinTambah,
                'nominal_izin_potong' => $nominalIzinPotong,
                'total_libur_days' => $totalLiburDays,
                'leave_quota' => $quota,
                'hari_potong_masuk' => $hariPotongMasuk,
                'nominal_potong_masuk' => $nominalPotongMasuk,
                'total_overtime_minutes' => $totalOvertimeMinutes,
                'nominal_lembur' => $nominalLembur,
                'bonus_libur' => $bonusLibur,
                'uang_jaga_malam' => $uangJagaMalam,
            ];
        }

        return view('attendance.monthly_recap', compact(
            'recap',
            'year',
            'month',
            'totalDays'
        ));
    }

    private function lookupPotonganFine(Employee $employee, int $minutes, string $type, $potonganMasters): float
    {
        if ($minutes <= 0 || ! $employee->golongan_id) {
            return 0;
        }

        $match = $potonganMasters->filter(function ($item) use ($employee, $minutes, $type) {
            if ($item->golongan_id !== $employee->golongan_id || $item->type !== $type) {
                return false;
            }
            if ($minutes < $item->min_minutes) {
                return false;
            }
            if (! is_null($item->max_minutes) && $minutes > $item->max_minutes) {
                return false;
            }

            return true;
        })->sortByDesc('min_minutes')->first();

        return $match ? (float) $match->amount : 0;
    }

    private function syncDailyRecord(DailyAttendance $record, Employee $employee, Carbon $date, $permits): DailyAttendance
    {
        if ($employee->is_night_guard) {
            $hasNightLogs = \App\Models\AttendanceLog::whereIn('user_id', $employee->getAdmsUserIds())
                ->whereBetween('scan_time', [$date->copy()->setTime(16, 0), $date->copy()->addDay()->setTime(7, 0)])->exists();
            if (! $hasNightLogs) return $record;
            $data = $this->attendanceService->processNight($employee, $date);
            $locks = $data['check_locks'];
            $record->update([
                'check_in' => $locks['check_in'] ? $locks['check_in']['scan_time']->format('H:i:s') : null,
                'check_out' => $locks['check_out'] ? $locks['check_out']['scan_time']->format('H:i:s') : null,
                'break_out' => null, 'break_in' => null,
                'late_check_in_minutes' => $data['late_minutes'], 'late_break_in_minutes' => 0,
                'overtime_minutes' => 0, 'is_anomaly' => false, 'anomaly_reason' => null,
                'keterangan' => $data['present'] ? 'hadir' : ($date->isWeekend() ? 'libur' : 'alpha'),
            ]);
            return $record;
        }
        $hasLogs = \App\Models\AttendanceLog::whereIn('user_id', $employee->getAdmsUserIds())
            ->whereBetween('scan_time', $employee->is_night_guard
                ? [$date->copy()->setTime(16, 0), $date->copy()->addDay()->setTime(7, 0)]
                : [$date->copy()->startOfDay(), $date->copy()->endOfDay()])->exists();

        if (! $hasLogs) {
            return $record;
        }

        $dayData = $this->attendanceService->processDay($employee, $date);
        $employeePermits = $permits->where('employee_id', $employee->id);
        $summary = Permit::summaryFor($employeePermits);
        $checkLocks = $dayData['check_locks'];

        $edited = is_array($record->edited_fields) ? $record->edited_fields : [];
        $updateData = [];

        if (empty($edited['check_in'])) {
            $updateData['check_in'] = $checkLocks['check_in'] ? $checkLocks['check_in']['scan_time']->format('H:i:s') : null;
        }
        if (empty($edited['break_out'])) {
            $updateData['break_out'] = $checkLocks['break_out'] ? $checkLocks['break_out']['scan_time']->format('H:i:s') : null;
        }
        if (empty($edited['break_in'])) {
            $updateData['break_in'] = $checkLocks['break_in'] ? $checkLocks['break_in']['scan_time']->format('H:i:s') : null;
        }
        if (empty($edited['check_out'])) {
            $updateData['check_out'] = $checkLocks['check_out'] ? $checkLocks['check_out']['scan_time']->format('H:i:s') : null;
        }

        $updateData['late_check_in_minutes'] = $dayData['late_minutes'];
        $updateData['late_break_in_minutes'] = $dayData['late_break_in_minutes'];
        $updateData['overtime_minutes'] = $dayData['overtime_minutes'];
        $updateData['is_anomaly'] = $dayData['is_anomaly'];
        $updateData['anomaly_reason'] = $dayData['anomaly_reason'];

        if ($employeePermits->isNotEmpty()) {
            $updateData['keterangan'] = 'izin';
            $updateData['nominal_izin'] = $summary['nominal'];
            $updateData['tipe_nominal_izin'] = in_array($summary['tipe'], ['potong_gaji', 'tambah_gaji']) ? $summary['tipe'] : null;
        } else {
            $updateData['keterangan'] = $dayData['present'] ? 'hadir' : ($date->isWeekend() ? 'libur' : 'alpha');
        }

        $record->update($updateData);

        return $record;
    }

    private function createDailyRecord(Employee $employee, Carbon $date, $permits): DailyAttendance
    {
        $dateStr = $date->toDateString();
        $existing = DailyAttendance::where('date', $dateStr)->where('employee_id', $employee->id)->first();
        if ($existing) {
            return $existing;
        }

        $dayData = $employee->is_night_guard
            ? $this->attendanceService->processNight($employee, $date)
            : $this->attendanceService->processDay($employee, $date);
        return $this->createDailyRecordFromData($employee, $date, $permits, $dayData);
    }

    private function createDailyRecordFromData(Employee $employee, Carbon $date, $permits, array $dayData): DailyAttendance
    {
        $dateStr = $date->toDateString();
        $employeePermits = $permits->where('employee_id', $employee->id);
        $summary = Permit::summaryFor($employeePermits);
        $checkLocks = $dayData['check_locks'];

        return DailyAttendance::create([
            'date' => $dateStr,
            'employee_id' => $employee->id,
            'check_in' => $checkLocks['check_in'] ? $checkLocks['check_in']['scan_time']->format('H:i:s') : null,
            'break_out' => $employee->is_night_guard ? null : ($checkLocks['break_out'] ? $checkLocks['break_out']['scan_time']->format('H:i:s') : null),
            'break_in' => $employee->is_night_guard ? null : ($checkLocks['break_in'] ? $checkLocks['break_in']['scan_time']->format('H:i:s') : null),
            'check_out' => $checkLocks['check_out'] ? $checkLocks['check_out']['scan_time']->format('H:i:s') : null,
            'late_check_in_minutes' => $dayData['late_minutes'],
            'late_break_in_minutes' => $employee->is_night_guard ? 0 : $dayData['late_break_in_minutes'],
            'overtime_minutes' => $dayData['overtime_minutes'],
            'is_anomaly' => $dayData['is_anomaly'],
            'anomaly_reason' => $dayData['anomaly_reason'],
            'keterangan' => $employeePermits->isNotEmpty()
                ? 'izin'
                : ($dayData['present'] ? 'hadir' : ($date->isWeekend() ? 'libur' : 'alpha')),
            'nominal_izin' => $summary['nominal'],
            'tipe_nominal_izin' => in_array($summary['tipe'], ['potong_gaji', 'tambah_gaji']) ? $summary['tipe'] : null,
            'is_fixed' => false,
        ]);
    }

}
