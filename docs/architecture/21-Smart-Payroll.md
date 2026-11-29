# Smart Payroll (محاسبه هوشمند)

## Purpose

Register monthly payroll for active employees using:

1. Full **work calendar** days × **shift daily hours** — ignores device punches / work-log gaps
2. No overtime, deficit, delay, or early-leave in this path
3. Insurance days = Jalali month length (**31** for months 1–6, **30** for 7–11, Esfand 29/30) — not incomplete punches
4. Insurance list wage = `(daily_wage × insurance_days) + fixed insurable allowances`
   - Only daily/base scales with days (Mehr 30 ≠ Tir/Shahrivar 31)
   - Housing/food/marriage are **not** prorated by days/30
5. Decree `daily_wage` may be corrected independently; **base_salary / marital / children stay as stored on the decree**
6. Optional `--net` target net payable (topup); default path uses decree amounts only
7. After payroll recalc, insurance periods/liabilities/payment lines must be re-synced from `insurance_records` totals

Insurance employee share stays based on insurable earnings from the employment order; optional gap to target net is posted as `other_non_insurable_benefits` (non-insurable, taxable).

## Entry points

- Service: `App\Services\SmartPayrollService`
- UI: `payroll/smart-calculation` (`payroll.smart-calculation.index`)
- CLI: `php artisan payroll:smart-month {year} {month}`
- Menu: حقوق و دستمزد → بعد از «پرداخت بیمه» → «محاسبه هوشمند»
- Permission: `payroll.calculate`

## Flow

Period → calendar `AttendanceSummary` + `MonthlyAttendance` (shift hours) → `NewPayrollEngineService::calculateEmployee` → apply agreed net → accounting repost.

## Notes

- Does not permanently rewrite employment-order base salary.
- Blocks employees that already have payroll payments in the period.
- Posted salary documents are refreshed through the existing payroll accounting path.
- Default agreed nets in CLI: employee `549` / `550` → `250,000,000` IRR (۲۵ میلیون تومان).
