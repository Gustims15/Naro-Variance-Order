<?php

namespace Database\Factories;

use App\Models\CarMaker;
use App\Models\ImportBatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ImportBatch> */
class ImportBatchFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'CarMakerId' => CarMaker::factory(),
            'UserId' => User::factory(),
            'StagingId' => fake()->uuid(),
            'OriginalFileName' => 'orders.xlsx',
            'FilePath' => 'imports/'.fake()->uuid().'.xlsx',
            'FileHash' => hash('sha256', fake()->uuid()),
            'FileSize' => 0,
            'Status' => 'QUEUED',
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
