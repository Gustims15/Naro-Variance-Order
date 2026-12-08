<?php

namespace Database\Factories;

use App\Models\CvVersion;
use App\Models\SnapshotCvBindingChange;
use App\Models\SnapshotVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SnapshotCvBindingChange> */
class SnapshotCvBindingChangeFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'SnapshotVersionId' => SnapshotVersion::factory(),
            'PreviousCvVersionId' => fn (array $attributes): ?int => SnapshotVersion::query()
                ->findOrFail($attributes['SnapshotVersionId'])->CvVersionId,
            'NewCvVersionId' => CvVersion::factory(),
            'ChangeReason' => 'Fixture binding correction',
        ];
    }
}
