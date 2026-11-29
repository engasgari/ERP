<?php

namespace App\Console\Commands;

use App\Models\InsuranceLiability;
use App\Models\InsurancePayment;
use App\Models\InsurancePaymentLine;
use App\Models\InsuranceRecord;
use App\Models\PayrollPeriod;
use App\Services\AccountingPostingService;
use App\Services\InsuranceLiabilityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Rebuild insurance period liabilities (and optionally payment lines) from insurance_records.
 */
class SyncInsurancePeriodsFromPayroll extends Command
{
    protected $signature = 'insurance:sync-periods
        {--year=1405 : سال شمسی}
        {--align-payments : مبالغ ردیف/سند پرداخت را با بدهی نهایی هم‌تراز کن}
        {--dry-run : فقط گزارش}';

    protected $description = 'همگام‌سازی دوره‌های بدهی/پرداخت بیمه با جمع لیست بیمه (insurance_records)';

    public function handle(
        InsuranceLiabilityService $liabilities,
        AccountingPostingService $posting,
    ): int {
        $year = (int) $this->option('year');
        $dryRun = (bool) $this->option('dry-run');
        $alignPayments = (bool) $this->option('align-payments');

        $periods = PayrollPeriod::query()
            ->where('year', $year)
            ->orderBy('month')
            ->get();

        $rows = [];
        foreach ($periods as $period) {
            if (! InsuranceRecord::query()->where('payroll_period_id', $period->id)->exists()) {
                continue;
            }

            $totals = InsuranceRecord::query()
                ->where('payroll_period_id', $period->id)
                ->selectRaw('COALESCE(SUM(employee_share),0) as employee_share')
                ->selectRaw('COALESCE(SUM(employer_share),0) as employer_share')
                ->selectRaw('COALESCE(SUM(unemployment_share),0) as unemployment_share')
                ->first();

            $principal = round(
                (float) $totals->employee_share
                + (float) $totals->employer_share
                + (float) $totals->unemployment_share,
                2
            );

            $rows[] = [$period->month, $period->persian_title, formatMoney($principal)];

            if ($dryRun) {
                continue;
            }

            $liabilities->syncFromPayrollPeriod($period);
        }

        $this->table(['month', 'title', 'principal_from_list'], $rows);

        if ($dryRun) {
            $this->info('dry-run — ذخیره‌ای انجام نشد.');

            return self::SUCCESS;
        }

        if ($alignPayments) {
            DB::transaction(function () use ($year, $posting): void {
                $payments = InsurancePayment::query()
                    ->with(['lines.liability.period'])
                    ->whereHas('lines.period', fn ($q) => $q->where('year', $year))
                    ->orderBy('id')
                    ->get();

                foreach ($payments as $payment) {
                    $principal = 0.0;
                    $penalty = 0.0;
                    $other = 0.0;

                    foreach ($payment->lines as $line) {
                        $liability = $line->liability;
                        if (! $liability) {
                            continue;
                        }

                        $linePrincipal = round((float) $liability->principal_amount, 2);
                        $linePenalty = round((float) $liability->penalty_amount, 2);
                        $lineOther = round((float) $liability->other_amount, 2);
                        $lineTotal = round($linePrincipal + $linePenalty + $lineOther, 2);

                        $line->update([
                            'principal_amount' => $linePrincipal,
                            'penalty_amount' => $linePenalty,
                            'other_amount' => $lineOther,
                            'total_amount' => $lineTotal,
                        ]);

                        $principal += $linePrincipal;
                        $penalty += $linePenalty;
                        $other += $lineOther;
                    }

                    $payment->update([
                        'principal_amount' => round($principal, 2),
                        'penalty_amount' => round($penalty, 2),
                        'other_amount' => round($other, 2),
                        'total_amount' => round($principal + $penalty + $other, 2),
                    ]);
                }

                foreach (InsuranceLiability::query()->with(['period', 'paymentLines'])->whereHas('period', fn ($q) => $q->where('year', $year))->get() as $liability) {
                    $paid = round((float) $liability->paymentLines->sum('total_amount'), 2);
                    $due = round(
                        (float) $liability->principal_amount
                        + (float) $liability->penalty_amount
                        + (float) $liability->other_amount,
                        2
                    );
                    $balance = max(0, round($due - $paid, 2));
                    $status = $due <= 0.009 || $balance <= 0.009
                        ? 'settled'
                        : ($paid <= 0.009 ? 'unpaid' : 'partial');

                    $liability->update([
                        'paid_amount' => $paid,
                        'balance_amount' => $balance,
                        'status' => $status,
                        'synced_at' => now(),
                    ]);
                }

                foreach (InsurancePayment::query()->with(['lines.period', 'bankAccount', 'cashbox'])->whereHas('lines.period', fn ($q) => $q->where('year', $year))->get() as $payment) {
                    $posting->deleteSourceAccountingDocuments(
                        InsurancePayment::class,
                        $payment->id,
                        $payment->accounting_document_id,
                        $payment->created_by
                    );
                    $posting->fromInsurancePayment($payment->fresh(['lines.period', 'bankAccount', 'cashbox']), $payment->created_by);
                }
            });

            $this->info('ردیف‌ها و اسناد پرداخت بیمه نیز با بدهی نهایی هم‌تراز شدند.');
        }

        $this->info('همگام‌سازی دوره‌های بیمه انجام شد.');

        return self::SUCCESS;
    }
}