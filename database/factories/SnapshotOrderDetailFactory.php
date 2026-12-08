<?php

namespace Database\Factories;

use App\Models\SnapshotOrderDetail;
use App\Models\SnapshotPeriod;
use App\Models\SnapshotProduct;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SnapshotOrderDetail> */
class SnapshotOrderDetailFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'SnapshotProductId' => SnapshotProduct::factory(),
            'SnapshotWorksheetId' => fn (array $attributes): int => SnapshotProduct::query()
                ->findOrFail($attributes['SnapshotProductId'])->SnapshotWorksheetId,
            'SnapshotPeriodId' => fn (array $attributes): int => SnapshotPeriod::factory()
                ->create(['SnapshotWorksheetId' => $attributes['SnapshotWorksheetId']])->Id,
            'CumValidationStatus' => 'TEST',
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
