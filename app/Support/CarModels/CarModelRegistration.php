<?php

declare(strict_types=1);

namespace App\Support\CarModels;

use App\Enums\ActivityEvent;
use App\Enums\Permission;
use App\Models\CarModel;
use App\Models\Customer;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class CarModelRegistration
{
    public function __construct(
        private readonly AuditService $audit,
    ) {}

    /**
     * Resolve existing Car Models or register new Car Models
     * within the selected Customer scope.
     *
     * @param  array<array-key, mixed>  $carModelNames
     * @return list<array{
     *     CarModelName: string,
     *     CarModelId: int
     * }>
     */
    public function resolveOrCreate(
        User $actor,
        int $customerId,
        array $carModelNames,
    ): array {
        if ($customerId <= 0) {
            throw ValidationException::withMessages([
                'customer_id' => 'Customer tidak valid.',
            ]);
        }

        if ($carModelNames === []) {
            throw ValidationException::withMessages([
                'car_model' => 'Car Model tidak ditemukan.',
            ]);
        }

        $normalizedNames = [];

        foreach ($carModelNames as $name) {
            $normalizedNames[] = CarModelName::normalize($name);
        }

        return DB::transaction(function () use (
            $actor,
            $customerId,
            $normalizedNames,
        ): array {
            $verifiedActor = User::query()
                ->lockForUpdate()
                ->findOrFail($actor->getKey());

            if (! $verifiedActor->IsActive) {
                throw new AuthorizationException(
                    'Akun pengguna tidak aktif.'
                );
            }

            Gate::forUser($verifiedActor)
                ->authorize(Permission::ImportOrders->value);

            $customer = Customer::query()
                ->lockForUpdate()
                ->find($customerId);

            if ($customer === null) {
                throw ValidationException::withMessages([
                    'customer_id' => 'Customer tidak ditemukan.',
                ]);
            }

            if (! $customer->IsActive) {
                throw ValidationException::withMessages([
                    'customer_id' => 'Customer tidak aktif.',
                ]);
            }

            return $this->audit->runWithContext(
                new AuditContext($verifiedActor->User),
                function () use (
                    $customer,
                    $normalizedNames,
                    $verifiedActor,
                ): array {
                    $resolved = [];
                    $results = [];
                    $registered = 0;

                    foreach ($normalizedNames as $name) {
                        $cacheKey = 'name:'.$name;

                        if (! isset($resolved[$cacheKey])) {
                            $carModel = CarModel::query()
                                ->where(
                                    'CustomerId',
                                    $customer->getKey()
                                )
                                ->where('CarModelName', $name)
                                ->first(['Id']);

                            if ($carModel === null) {
                                $carModel = new CarModel;

                                $carModel->forceFill([
                                    'CustomerId' => $customer->getKey(),
                                    'CarModelName' => $name,
                                ]);

                                $carModel->save();
                                $registered++;
                            }

                            $resolved[$cacheKey] =
                                (int) $carModel->getKey();
                        }

                        $results[] = [
                            'CarModelName' => $name,
                            'CarModelId' => $resolved[$cacheKey],
                        ];
                    }

                    if ($registered > 0) {
                        $this->audit->record(ActivityEvent::CarModelsRegistered, $verifiedActor, (int) $customer->getKey(),
                            after: ['RegisteredModels' => $registered]);
                    }

                    return $results;
                },
            );
        });
    }
}
