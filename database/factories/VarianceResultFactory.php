<?php

namespace Database\Factories;

use App\Models\SnapshotProduct;
use App\Models\SnapshotWorksheet;
use App\Models\VarianceResult;
use App\Models\VarianceRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<VarianceResult> */
class VarianceResultFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'VarianceRunId' => VarianceRun::factory(),
            'LatestProductId' => fn (array $attributes): int => SnapshotProduct::factory()->create([
                'SnapshotWorksheetId' => SnapshotWorksheet::factory()->create([
                    'SnapshotVersionId' => VarianceRun::query()->findOrFail($attributes['VarianceRunId'])->LatestVersionId,
                ])->Id,
            ])->Id,
            'Classification' => 'BASELINE',
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
