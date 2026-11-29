<x-erp.ui.page-shell :title="$title">
    <x-erp.ui.panel>
        <x-erp.ui.page-header
            :title="$title"
            :actions="[
                ['label' => 'خلاصه بدهی بیمه', 'url' => route('management-reports.insurance-summary'), 'class' => 'erp-action-detail'],
                ['label' => 'مرکز گزارش‌ها', 'url' => route('management-reports.index'), 'class' => 'erp-action-detail'],
            ]"
        />

        <x-erp.ui.filter-bar method="GET" action="{{ route('management-reports.insurance-employees') }}" data-erp-auto-filter>
            <div class="erp-filter-row insurance-employees-filter-row">
                <label class="erp-filter-field">جستجو
                    <input name="search" value="{{ $filters['search'] ?? '' }}" placeholder="نام، کد پرسنلی یا شماره بیمه">
                </label>
                <label class="erp-filter-field">سال
                    <select name="year">
                        <option value="">همه</option>
                        @foreach($years as $year)
                            <option value="{{ $year }}" @selected((string) ($filters['year'] ?? '') === (string) $year)>
                                {{ $year }}
                            </option>
                        @endforeach
                    </select>
                </label>
                <label class="erp-filter-field">دوره حقوق
                    <select name="payroll_period_id">
                        <option value="">همه</option>
                        @foreach($periods as $period)
                            <option value="{{ $period->id }}" @selected((string) ($filters['payroll_period_id'] ?? '') === (string) $period->id)>
                                {{ $period->persian_title }}
                            </option>
                        @endforeach
                    </select>
                </label>
                <div class="erp-filter-actions">
                    <a href="{{ route('management-reports.insurance-employees') }}" wire:navigate class="erp-action-btn">حذف فیلترها</a>
                </div>
            </div>
        </x-erp.ui.filter-bar>

        <div class="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                <div class="text-xs text-slate-500">تعداد ردیف</div>
                <div class="mt-1 font-semibold text-slate-900" dir="ltr">{{ number_format($summary['rows_count']) }}</div>
            </div>
            <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                <div class="text-xs text-slate-500">جمع مزد مشمول</div>
                <div class="mt-1 font-semibold text-slate-900" dir="ltr">{{ formatMoney($summary['insurance_wage']) }}</div>
            </div>
            <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                <div class="text-xs text-slate-500">جمع سهم کارمند</div>
                <div class="mt-1 font-semibold text-slate-900" dir="ltr">{{ formatMoney($summary['employee_share']) }}</div>
            </div>
            <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                <div class="text-xs text-slate-500">جمع سهم کارفرما</div>
                <div class="mt-1 font-semibold text-slate-900" dir="ltr">{{ formatMoney($summary['employer_share']) }}</div>
            </div>
            <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2">
                <div class="text-xs text-emerald-700">جمع کل بیمه</div>
                <div class="mt-1 font-semibold text-emerald-800" dir="ltr">{{ formatMoney($summary['total_insurance']) }}</div>
            </div>
        </div>

        <x-erp.ui.data-table :headers="$headers" :colspan="count($headers)" empty-message="داده‌ای برای نمایش وجود ندارد. ابتدا حقوق دوره را محاسبه کنید.">
            @forelse($rows as $row)
                <tr>
                    @foreach($mapper($row) as $cell)
                        <td>{{ $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($headers) }}" class="px-3 py-8 text-center text-slate-500">داده‌ای برای نمایش وجود ندارد. ابتدا حقوق دوره را محاسبه کنید.</td></tr>
            @endforelse
        </x-erp.ui.data-table>

        <div class="mt-4">{{ $rows->links() }}</div>
    </x-erp.ui.panel>

    <style>
        .erp-shell .insurance-employees-filter-row {
            grid-template-columns: minmax(0, 1.4fr) minmax(0, 0.7fr) minmax(0, 1fr) auto;
        }

        .erp-shell .insurance-employees-filter-row .erp-filter-actions {
            flex-wrap: nowrap;
        }
    </style>
</x-erp.ui.page-shell>
