<?php

namespace App\Support\Monthly;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final readonly class MonthlyReportFilter
{
    private function __construct(public array $values) {}

    public static function isSummary(array $input): bool
    {
        return ($input['report_period'] ?? null) === 'monthly_summary'
            || ($input['report_type'] ?? $input['ReportType'] ?? null) === 'MONTHLY_SUMMARY';
    }

    public static function summaryUsesCv(array $input): bool
    {
        return self::isSummary($input) && ($input['summary_grouping'] ?? 'family') === 'family_cv';
    }

    public static function fromArray(array $input): self
    {
        $summary = self::isSummary($input);
        if ($summary && isset($input['ReportType']) && ! isset($input['report_type'])) {
            throw ValidationException::withMessages(['export' => 'Monthly Summary lama. Silakan export ulang.']);
        }
        $values = Validator::make($input, [
            'summary_grouping' => ['sometimes', 'required', 'in:family,family_cv'],
            'customer_ids' => ['sometimes', 'array', 'max:1000'],
            'customer_ids.*' => ['required', 'integer', 'min:1', 'max:2147483647', 'distinct'],
            'model_ids' => ['sometimes', 'array', 'max:1000'],
            'model_ids.*' => ['required', 'integer', 'min:1', 'max:2147483647', 'distinct'],
            'families' => ['sometimes', 'array', 'max:1000'],
            'families.*' => ['required', 'string', 'max:100'],
            'cv_ids' => ['sometimes', 'array', 'max:1000'],
            'cv_ids.*' => ['required', 'integer', 'min:1', 'max:2147483647', 'distinct'],
            'snapshot_version_ids' => ['sometimes', 'array', 'max:10000'],
            'snapshot_version_ids.*' => ['required', 'integer', 'min:1', 'max:2147483647', 'distinct'],
            'start_period' => ['required', 'regex:/\A\d{4}-(0[1-9]|1[0-2])\z/'],
            'end_period' => ['required', 'regex:/\A\d{4}-(0[1-9]|1[0-2])\z/'],
        ])->validate();

        if ($values['end_period'] < $values['start_period']) {
            throw ValidationException::withMessages([
                'end_period' => 'Periode akhir mendahului periode awal.',
            ]);
        }

        if ($summary) {
            $values['report_type'] = 'MONTHLY_SUMMARY';
            $values['summary_grouping'] ??= 'family';
            $withCv = self::summaryUsesCv($values);
            $first = (int) substr($values['start_period'], 0, 4) * 12 + (int) substr($values['start_period'], 5, 2);
            $last = (int) substr($values['end_period'], 0, 4) * 12 + (int) substr($values['end_period'], 5, 2);
            if ($first < 13 || $last - $first >= ($withCv ? 16378 : 16379)) {
                throw ValidationException::withMessages(['end_period' => 'Rentang bulan di luar kapasitas Excel.']);
            }
            if (! $withCv && ! empty($values['cv_ids'])) {
                throw ValidationException::withMessages(['cv_ids' => 'CV hanya digunakan pada pengelompokan Family + CV.']);
            }
            if (! $withCv) {
                unset($values['cv_ids']);
            }
        } else {
            unset($values['summary_grouping']);
        }

        foreach (['customer_ids', 'model_ids', ...($summary && ! self::summaryUsesCv($values) ? [] : ['cv_ids']), 'snapshot_version_ids'] as $key) {
            $values[$key] = array_map(intval(...), array_values($values[$key] ?? []));
            sort($values[$key], SORT_NUMERIC);
        }
        $values['families'] = array_values(array_unique($values['families'] ?? [], SORT_STRING));
        sort($values['families'], SORT_STRING);

        return new self($values);
    }

    public function authorize(User $actor): void
    {
        Gate::forUser($actor)->authorize(Permission::SelectExportFilters->value);
        Gate::forUser($actor)->authorize(
            ($this->values['cv_ids'] ?? []) === [] && ! self::summaryUsesCv($this->values)
                ? Permission::ExportAll->value
                : Permission::ExportByCv->value,
        );
    }
}
