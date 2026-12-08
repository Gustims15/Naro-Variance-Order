<?php

namespace Database\Factories;

use App\Models\SnapshotProduct;
use App\Models\SnapshotWorksheet;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SnapshotProduct> */
class SnapshotProductFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'SnapshotWorksheetId' => SnapshotWorksheet::factory(),
            'ProductNo' => fake()->unique()->numerify('00########'),
            'SourceRowNumber' => fake()->unique()->numberBetween(1, 1000000),
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
