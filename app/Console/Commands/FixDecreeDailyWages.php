<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\EmploymentOrder;
use App\Models\EmploymentOrderLine;
use App\Services\SmartPayrollService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Set decree daily_wage / base_salary (= daily × 30) and recalculate smart calendar payroll.
 */
class FixDecreeDailyWages extends Command
{
    protected $signature = 'payroll:fix-decree-daily-wages
        {--year=1405 : سال شمسی برای بازمحاسبه}
        {--from=1 : از ماه}
        {--to=8 : تا ماه}
        {--dry-run : فقط گزارش}';

    protected $description = 'اصلاح دستمزد روزانه حکم (پایه = روزانه × ۳۰) و بازمحاسبه حقوق تقویمی';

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
                $monthly = round($daily * 30, 2);
                $hourly = round($monthly / 220, 2);

                $orders = EmploymentOrder::query()
                    ->where('employee_id', $employeeId)
                    ->where('status', 'approved')
                    ->where('order_type', '!=', 'termination')
                    ->orderBy('effective_date')
                    ->get();

                $employee = Employee::query()->find($employeeId);
                $name = $employee?->full_name ?? '#'.$employeeId;

                foreach ($orders as $order) {
                    $childrenCount = (int) ($order->children_count ?? 0);
                    if ($childrenCount <= 0 && (float) $order->child_allowance > 0) {
                        $childrenCount = $this->inferChildrenCount((float) $order->child_allowance);
                    }

                    $rows[] = [
                        $employeeId,
                        $name,
                        $order->id,
                        formatMoney((float) $order->daily_wage),
                        formatMoney($daily),
                        formatMoney((float) $order->base_salary),
                        formatMoney($monthly),
                        $order->marital_status ?: '-',
                        $childrenCount,
                    ];

                    if ($dryRun) {
                        continue;
                    }

                    $order->update([
                        'daily_wage' => $daily,
                        'base_salary' => $monthly,
                        'hourly_rate' => $hourly,
                        'children_count' => $childrenCount,
                        // topupهای محاسبه هوشمند نباید داخل حکم بمانند
                        'other_non_insurable_benefits' => 0,
                    ]);

                    $this->syncLineAmount($order->id, 'base_salary', $monthly);
                    $this->syncLineAmount($order->id, 'other_non_insurable_benefits', 0, deleteIfZero: true);
                }

                if (! $dryRun && $employee) {
                    // ستون salary در برخی دیتابیس‌ها ظرفیت کم دارد؛ فقط base/hourly به‌روز می‌شود.
                    $employee->update([
                        'base_salary' => $monthly,
                        'hourly_rate' => $hourly,
                    ]);
                }
            }
        });

        $this->table(
            ['emp', 'name', 'order', 'old_daily', 'new_daily', 'old_base', 'new_base', 'marital', 'children'],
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

        $this->info('حکم‌ها و محاسبات حقوق اصلاح شد.');

        return self::SUCCESS;
    }

    private function syncLineAmount(int $orderId, string $code, float $amount, bool $deleteIfZero = false): void
    {
        $line = EmploymentOrderLine::query()
            ->where('employment_order_id', $orderId)
            ->where('code', $code)
            ->first();

        if (! $line) {
            return;
        }

        if ($deleteIfZero && $amount <= 0) {
            $line->delete();

            return;
        }

        $line->update(['amount' => $amount]);
    }

    private function inferChildrenCount(float $childAllowance): int
    {
        foreach ([16_625_550.0, 10_390_968.0] as $unit) {
            $count = (int) round($childAllowance / $unit);
            if ($count > 0 && abs(($count * $unit) - $childAllowance) < 1) {
                return $count;
            }
        }

        return 0;
    }
}
