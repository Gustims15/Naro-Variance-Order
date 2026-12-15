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

    public static function fromArray(array $input): self
    {
        $values = Validator::make($input, [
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

        foreach (['customer_ids', 'model_ids', 'cv_ids', 'snapshot_version_ids'] as $key) {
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
            ($this->values['cv_ids'] ?? []) === []
                ? Permission::ExportAll->value
                : Permission::ExportByCv->value,
        );
    }
}
