<?php

namespace Database\Factories;

use App\Models\CarModel;
use App\Models\SnapshotVersion;
use App\Models\SnapshotWorksheet;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SnapshotWorksheet> */
class SnapshotWorksheetFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'SnapshotVersionId' => SnapshotVersion::factory(),
            'CarModelId' => fn (array $attributes): int => CarModel::factory()->create([
                'CustomerId' => SnapshotVersion::query()->findOrFail($attributes['SnapshotVersionId'])->CustomerId,
            ])->Id,
            'WorksheetName' => fake()->unique()->bothify('Sheet-####'),
            'WorksheetOrder' => 1,
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
