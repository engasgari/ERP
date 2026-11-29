<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Services\NewPayrollEngineService;
use App\Services\PayrollCalculationService;
use App\Services\SmartPayrollService;
use Illuminate\Console\Command;

/**
 * Recalculate a Jalali month with calendar/shift hours (no punches) and optional agreed nets.
 */
class RunSmartPayrollMonth extends Command
{
    protected $signature = 'payroll:smart-month
        {year : سال شمسی}
        {month : ماه شمسی}
        {--employee=* : شناسه پرسنل (خالی = همه فعال)}
        {--net=* : خالص هدف به شکل employeeId=amount (ریال)}
        {--dry-run : فقط گزارش بدون ذخیره}';

    protected $description = 'محاسبه هوشمند ماهانه: کارکرد تقویم+شیفت، بدون کسری/اضافه‌کار، با خالص هدف توافقی';

    /** Default agreed nets (IRR) previously confirmed for specific staff. */
    private const DEFAULT_AGREED_NETS = [
        549 => 250_000_000.0, // محمدحسین نظری — ۲۵ میلیون تومان
        550 => 250_000_000.0, // مریم خلیفه — ۲۵ میلیون تومان
    ];

    public function handle(
        SmartPayrollService $smartPayroll,
        PayrollCalculationService $periods,
        NewPayrollEngineService $engine,
    ): int {
        $year = (int) $this->argument('year');
        $month = (int) $this->argument('month');
        $dryRun = (bool) $this->option('dry-run');

        $employeeIds = collect($this->option('employee'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->values();

        $agreed = self::DEFAULT_AGREED_NETS;
        foreach ($this->option('net') as $pair) {
            if (! str_contains((string) $pair, '=')) {
                $this->error("فرمت نامعتبر --net={$pair} (باید employeeId=amount باشد)");

                return self::FAILURE;
            }
            [$id, $amount] = explode('=', (string) $pair, 2);
            $agreed[(int) $id] = (float) normalizeMoneyValue($amount);
        }

        // با --employee حتی پرسنل خاتمه‌یافته (مثل لیلا جانی) قابل محاسبه هستند.
        if ($employeeIds->isNotEmpty()) {
            $employees = Employee::query()
                ->with(['party', 'employmentOrders' => fn ($q) => $q->where('status', 'approved')->orderByDesc('id')])
                ->whereIn('id', $employeeIds->all())
                ->orderBy('id')
                ->get();
        } else {
            $employees = $smartPayroll->listActiveEmployees();
        }

        if ($employees->isEmpty()) {
            $this->warn('پرسنلی برای محاسبه پیدا نشد.');

            return self::SUCCESS;
        }

        $period = $periods->createOrGetPeriod($year, $month, null);
        $targets = [];

        foreach ($employees as $employee) {
            /** @var Employee $employee */
            if (! empty($agreed[$employee->id]) && $agreed[$employee->id] > 0) {
                $targets[$employee->id] = round((float) $agreed[$employee->id], 2);
                continue;
            }

            $attendance = $smartPayroll->seedCalendarAttendance($period, $employee);
            $calc = $engine->calculateEmployee(
                $period,
                $attendance->fresh(['employee.party', 'employee.employmentOrders'])
            );

            if ($calc->status === 'failed') {
                $existingNet = \App\Models\PayrollCalculation::query()
                    ->where('payroll_period_id', $period->id)
                    ->where('employee_id', $employee->id)
                    ->value('net_payable');
                if ($existingNet !== null && (float) $existingNet > 0) {
                    // کارکرد تقویمی ذخیره شده؛ مبلغ قبلی به‌عنوان هدف نگه داشته می‌شود.
                    $targets[$employee->id] = round((float) $existingNet, 2);
                    $this->warn("پیش‌محاسبه ناموفق برای {$employee->full_name} — ادامه با خالص قبلی و کارکرد تقویمی.");
                    continue;
                }
                $this->warn("ناموفق پیش‌محاسبه: {$employee->full_name} — {$calc->failure_reason}");
                continue;
            }

            $targets[$employee->id] = round((float) $calc->net_payable, 2);
        }

        $this->table(
            ['employee_id', 'name', 'target_net'],
            collect($targets)->map(function ($net, $id) use ($employees) {
                $emp = $employees->firstWhere('id', $id);

                return [$id, $emp?->full_name ?? '#'.$id, formatMoney((float) $net)];
            })->values()->all()
        );

        if ($dryRun) {
            $this->info('dry-run — ذخیره‌ای انجام نشد.');

            return self::SUCCESS;
        }

        if ($targets === []) {
            $this->warn('هیچ هدف خالصی برای اجرا باقی نماند.');

            return self::SUCCESS;
        }

        $results = $smartPayroll->run($year, $month, $targets, true, null);
        foreach ($results as $row) {
            $this->line(sprintf(
                '#%d status=%s net=%s ins=%s topup=%s %s',
                $row['employee_id'],
                $row['status'],
                formatMoney((float) $row['net_payable']),
                formatMoney((float) $row['insurance_employee']),
                formatMoney((float) $row['topup']),
                $row['failure_reason'] ?? ''
            ));
        }

        $this->info('انجام شد: ' . $results->where('status', '!=', 'failed')->count() . ' موفق');

        return self::SUCCESS;
    }
}
