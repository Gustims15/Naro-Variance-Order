<?php

namespace Database\Factories;

use App\Models\SnapshotOrderDetail;
use App\Models\VarianceDetail;
use App\Models\VarianceResult;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<VarianceDetail> */
class VarianceDetailFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'VarianceResultId' => VarianceResult::factory(),
            'LatestOrderDetailId' => fn (array $attributes): int => SnapshotOrderDetail::factory()->create([
                'SnapshotProductId' => VarianceResult::query()->findOrFail($attributes['VarianceResultId'])->LatestProductId,
            ])->Id,
            'SrIssueDate' => fn (array $attributes): string => SnapshotOrderDetail::query()
                ->with('snapshotPeriod')->findOrFail($attributes['LatestOrderDetailId'])->snapshotPeriod->SrIssueDate->toDateString(),
            'ComparisonStatus' => 'TEST',
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
