<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Services\SmartPayrollService;
use Illuminate\Console\Command;

/**
 * Recalculate a Jalali month with calendar/shift hours (no punches).
 * Optional --net applies agreed topup; without it, amounts come from decrees.
 */
class RunSmartPayrollMonth extends Command
{
    protected $signature = 'payroll:smart-month
        {year : سال شمسی}
        {month : ماه شمسی}
        {--employee=* : شناسه پرسنل (خالی = همه فعال)}
        {--net=* : خالص هدف به شکل employeeId=amount (ریال) — اختیاری}
        {--force : حتی در صورت پرداخت، مبلغ را از روی حکم بازمحاسبه کن}
        {--dry-run : فقط گزارش بدون ذخیره}';

    protected $description = 'محاسبه هوشمند ماهانه: کارکرد تقویم+شیفت، بدون کسری/اضافه‌کار (خالص از حکم مگر --net)';

    public function handle(SmartPayrollService $smartPayroll): int
    {
        $year = (int) $this->argument('year');
        $month = (int) $this->argument('month');
        $dryRun = (bool) $this->option('dry-run');
        $forcePaid = (bool) $this->option('force');

        $employeeIds = collect($this->option('employee'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $agreed = [];
        foreach ($this->option('net') as $pair) {
            if (! str_contains((string) $pair, '=')) {
                $this->error("فرمت نامعتبر --net={$pair} (باید employeeId=amount باشد)");

                return self::FAILURE;
            }
            [$id, $amount] = explode('=', (string) $pair, 2);
            $agreed[(int) $id] = (float) normalizeMoneyValue($amount);
        }

        if ($dryRun) {
            $employees = $employeeIds === []
                ? $smartPayroll->listActiveEmployees()
                : Employee::query()->whereIn('id', $employeeIds)->orderBy('id')->get();
            $this->table(
                ['employee_id', 'name'],
                $employees->map(fn (Employee $e) => [$e->id, $e->full_name])->all()
            );
            $this->info('dry-run — ذخیره‌ای انجام نشد.');

            return self::SUCCESS;
        }

        if ($agreed === []) {
            $results = $smartPayroll->recalculateFromCalendar($year, $month, $employeeIds, $forcePaid);
        } else {
            // اگر فقط بعضی‌ها net دارند، بقیه را اول از حکم حساب کن و بعد topup بزن
            $base = $smartPayroll->recalculateFromCalendar($year, $month, $employeeIds, $forcePaid);
            $targets = [];
            foreach ($base as $row) {
                $id = (int) $row['employee_id'];
                $targets[$id] = $agreed[$id] ?? (float) $row['net_payable'];
            }
            foreach ($agreed as $id => $net) {
                $targets[(int) $id] = (float) $net;
            }
            $results = $smartPayroll->run($year, $month, $targets, true, null);
        }

        foreach ($results as $row) {
            $this->line(sprintf(
                '#%d status=%s net=%s ins=%s topup=%s %s',
                $row['employee_id'],
                $row['status'],
                formatMoney((float) $row['net_payable']),
                formatMoney((float) $row['insurance_employee']),
                formatMoney((float) ($row['topup'] ?? 0)),
                $row['failure_reason'] ?? ''
            ));
        }

        $this->info('انجام شد: ' . $results->where('status', '!=', 'failed')->count() . ' موفق');

        return self::SUCCESS;
    }
}
