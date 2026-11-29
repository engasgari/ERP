<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\EmploymentOrder;
use App\Services\SmartPayrollService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Set only employment_orders.daily_wage; keep base/marital/children/allowances unchanged.
 */
class FixDecreeDailyWages extends Command
{
    protected $signature = 'payroll:fix-decree-daily-wages
        {--year=1405 : سال شمسی برای بازمحاسبه}
        {--from=1 : از ماه}
        {--to=8 : تا ماه}
        {--dry-run : فقط گزارش}';

    protected $description = 'فقط اصلاح دستمزد روزانه حکم؛ پایه و تاهل و اولاد دست‌نخورده می‌مانند';

    /** @var array<int, float> employee_id => daily wage IRR */
    private const DAILY_WAGES = [
        540 => 11_450_000.0, // میلاد رحیمی
        551 => 8_550_000.0,  // محسن جانی
        547 => 10_000_000.0, // محسن اخلاصی
        546 => 10_000_000.0, // حمید علیزاده
        548 => 5_541_850.0,  // لیلا جانی
        550 => 5_541_850.0,  // مریم خلیفه
        1 => 9_580_000.0,    // مهدی عسگری
        545 => 5_541_850.0,  // شیما حسنی
        549 => 5_541_850.0,  // محمدحسین نظری
    ];

    public function handle(SmartPayrollService $smartPayroll): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $year = (int) $this->option('year');
        $from = max(1, (int) $this->option('from'));
        $to = min(12, (int) $this->option('to'));

        $rows = [];
        DB::transaction(function () use ($dryRun, &$rows): void {
            foreach (self::DAILY_WAGES as $employeeId => $daily) {
                $orders = EmploymentOrder::query()
                    ->where('employee_id', $employeeId)
                    ->where('status', 'approved')
                    ->where('order_type', '!=', 'termination')
                    ->orderBy('effective_date')
                    ->get();

                $employee = Employee::query()->find($employeeId);
                $name = $employee?->full_name ?? '#'.$employeeId;

                foreach ($orders as $order) {
                    $rows[] = [
                        $employeeId,
                        $name,
                        $order->id,
                        formatMoney((float) $order->daily_wage),
                        formatMoney($daily),
                        formatMoney((float) $order->base_salary),
                        $order->marital_status ?: '-',
                        (int) ($order->children_count ?? 0),
                        formatMoney((float) ($order->child_allowance ?? 0)),
                    ];

                    if ($dryRun) {
                        continue;
                    }

                    $order->update(['daily_wage' => $daily]);
                }
            }
        });

        $this->table(
            ['emp', 'name', 'order', 'old_daily', 'new_daily', 'base_unchanged', 'marital', 'children', 'child_allowance'],
            $rows
        );

        if ($dryRun) {
            $this->info('dry-run — حکم و حقوق ذخیره نشد.');

            return self::SUCCESS;
        }

        $employeeIds = array_keys(self::DAILY_WAGES);
        for ($month = $from; $month <= $to; $month++) {
            $this->info("===== بازمحاسبه {$year}/{$month} =====");
            $results = $smartPayroll->recalculateFromCalendar($year, $month, $employeeIds, forcePaid: true);
            foreach ($results as $row) {
                $this->line(sprintf(
                    '#%d status=%s net=%s ins=%s %s',
                    $row['employee_id'],
                    $row['status'],
                    formatMoney((float) $row['net_payable']),
                    formatMoney((float) $row['insurance_employee']),
                    $row['failure_reason'] ?? ''
                ));
            }
        }

        $this->info('فقط daily_wage اصلاح و حقوق بازمحاسبه شد.');

        return self::SUCCESS;
    }
}
