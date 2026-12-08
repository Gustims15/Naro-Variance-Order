<?php

namespace Database\Factories;

use App\Models\SnapshotVersion;
use App\Models\VarianceRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<VarianceRun> */
class VarianceRunFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'LatestVersionId' => SnapshotVersion::factory(),
            'ActualUntilDate' => '2026-01-01',
            'AlgorithmVersion' => 'test',
            'Status' => 'BASELINE',
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
