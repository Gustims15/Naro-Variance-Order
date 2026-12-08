<?php

namespace Database\Factories;

use App\Models\ImportBatch;
use App\Models\ImportValidation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ImportValidation> */
class ImportValidationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'ImportBatchId' => ImportBatch::factory(),
            'Severity' => 'WARNING',
            'ValidationCode' => 'TEST',
            'Message' => fake()->sentence(),
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
