<?php

namespace Database\Factories;

use App\Models\SnapshotPeriod;
use App\Models\SnapshotWorksheet;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SnapshotPeriod> */
class SnapshotPeriodFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'SnapshotWorksheetId' => SnapshotWorksheet::factory(),
            'SrIssueDate' => '2026-01-02',
            'SourceColumnNumber' => 1,
            'PeriodOrder' => 1,
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
