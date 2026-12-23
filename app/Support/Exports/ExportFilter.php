<?php

namespace App\Support\Exports;

use App\Enums\Permission;
use App\Models\User;
use App\Support\Cv\CvIdentifier;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class ExportFilter
{
    private function __construct(public array $values) {}

    public static function fromArray(array $input): self
    {
        if (in_array($input['report_type'] ?? $input['ReportType'] ?? null, FirstOccurrence::TYPES, true)) {
            if (($input['mode'] ?? 'all') !== 'all' || ! empty($input['product_nos'])
                || ! empty($input['cv_ids']) || isset($input['cv_id'])) {
                throw ValidationException::withMessages(['mode' => 'New Product dan New Order mencakup seluruh Product No sesuai filter.']);
            }
            $input['mode'] = 'all';
        }

        if (array_key_exists('cv_id', $input)) {
            if (array_key_exists('cv_ids', $input)) {
                throw ValidationException::withMessages(['cv_ids' => 'Gunakan satu daftar CV.']);
            }
            $input['cv_ids'] = [$input['cv_id']];
            unset($input['cv_id']);
        }
        $values = Validator::make($input, [
            'customer_ids' => ['present', 'array', 'max:1000'],
            'customer_ids.*' => ['integer', 'min:1', 'max:2147483647', 'distinct'],
            'model_ids' => ['present', 'array', 'max:1000'],
            'model_ids.*' => ['integer', 'min:1', 'max:2147483647', 'distinct'],
            'families' => ['sometimes', 'array', 'max:1000'],
            'families.*' => ['required', 'string', 'max:100'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'mode' => ['required', 'in:all,products,cv'],
            'product_nos' => ['required_if:mode,products', 'prohibited_unless:mode,products', 'array', 'min:1', 'max:10000'],
            'product_nos.*' => ['required', 'string', 'max:100'],
            'cv_ids' => ['required_if:mode,cv', 'prohibited_unless:mode,cv', 'array', 'min:1', 'max:1000'],
            'cv_ids.*' => ['required', 'integer', 'min:1', 'max:2147483647', 'distinct'],
        ])->validate();
        foreach (['customer_ids', 'model_ids'] as $key) {
            $values[$key] = array_map(intval(...), array_values($values[$key]));
            sort($values[$key], SORT_NUMERIC);
        }
        if (isset($values['families'])) {
            $values['families'] = array_values(array_unique($values['families'], SORT_STRING));
            sort($values['families'], SORT_STRING);
        }
        if ($values['mode'] === 'products') {
            try {
                $values['product_nos'] = array_values(array_unique(array_map(CvIdentifier::productNo(...), $values['product_nos'])));
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['product_nos' => $exception->getMessage()]);
            }
        }
        if ($values['mode'] === 'cv') {
            $values['cv_ids'] = array_map(intval(...), array_values($values['cv_ids']));
            // Preserve selection order: it defines CV block order in the export.
        }

        return new self($values);
    }

    public function authorize(User $actor): void
    {
        Gate::forUser($actor)->authorize(Permission::SelectExportFilters->value);
        Gate::forUser($actor)->authorize(match ($this->values['mode']) {
            'all' => Permission::ExportAll->value,
            'products' => Permission::ExportSelected->value,
            'cv' => Permission::ExportByCv->value,
        });
    }
}
