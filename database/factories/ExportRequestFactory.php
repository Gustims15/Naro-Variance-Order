<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\ExportRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExportRequest> */
class ExportRequestFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'UserId' => User::factory(),
            'CustomerId' => Customer::factory(),
            'ReportType' => 'VARIANCE',
            'Status' => 'QUEUED',
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
