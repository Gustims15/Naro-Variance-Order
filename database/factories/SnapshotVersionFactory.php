<?php

namespace Database\Factories;

use App\Models\ImportBatch;
use App\Models\Snapshot;
use App\Models\SnapshotVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SnapshotVersion> */
class SnapshotVersionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'SnapshotId' => Snapshot::factory(),
            'CustomerId' => fn (array $attributes): int => Snapshot::query()->findOrFail($attributes['SnapshotId'])->CustomerId,
            'ImportBatchId' => fn (array $attributes): int => ImportBatch::factory()
                ->create(['CustomerId' => $attributes['CustomerId']])->Id,
            'VersionNumber' => 1,
            'ReceivedDate' => '2026-01-01',
            'ActualUntilDate' => '2026-01-01',
            'NormalizedDataHash' => hash('sha256', fake()->uuid()),
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
