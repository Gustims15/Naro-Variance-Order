<?php

namespace App\Support\Monthly;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Master-driven existence lookup; never used for generating report facts. */
final class MonthlyIdentityOptions
{
    public static function query(array $filters): Builder
    {
        if (($filters['report_period'] ?? '') !== 'monthly') {
            throw new InvalidArgumentException('Monthly Report scope required.');
        }

        [$table, $masterId, $label, $scopeId] = match ($filters['kind'] ?? '') {
            'carmakers' => ['dbo.CarMakers as c', 'c.Id', 'c.CarMakerName', 'v.CarMakerId'],
            'models' => ['dbo.CarModels as model', 'model.Id', 'model.CarModelName', 'worksheet.CarModelId'],
            default => throw new InvalidArgumentException('Unsupported identity lookup.'),
        };

        // The master ID is unique. CROSS APPLY TOP(1) needs only a single
        // eligible witness, so no enumeration or DISTINCT of all matches.
        // Reuses the full existing monthly eligibility and historical rules.
        $witness = MonthlyFilterScope::query($filters)
            ->whereColumn($scopeId, $masterId)
            ->selectRaw('1 AS found')->limit(1);

        return DB::table($table)
            ->joinLateral($witness, 'eligible')
            ->select([$masterId.' as id', $label.' as label'])
            ->orderBy($label);
    }
}
