<?php

namespace App\Support\Customers;

use App\Enums\Permission;
use App\Models\Customer;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class CustomerManagement
{
    public function __construct(
        private readonly AuditService $audit,
    ) {}

    public function create(
        User $actor,
        string $name,
        bool $isActive = true,
    ): Customer {
        return $this->write($actor, function () use ($name, $isActive): Customer {
            $customer = new Customer;

            $customer->forceFill([
                'CustomerName' => $name,
                'IsActive' => $isActive,
            ]);

            $customer->save();

            return $customer;
        });
    }

    public function update(
        User $actor,
        Customer $customer,
        string $name,
        bool $isActive,
    ): Customer {
        return $this->write($actor, function () use ($customer, $name, $isActive): Customer {
            $target = Customer::query()
                ->lockForUpdate()
                ->findOrFail($customer->getKey());

            $target->forceFill([
                'CustomerName' => $name,
                'IsActive' => $isActive,
            ]);

            $target->save();

            return $target;
        });
    }

    public function setStatus(
        User $actor,
        Customer $customer,
        bool $isActive,
    ): Customer {
        return $this->write($actor, function () use ($customer, $isActive): Customer {
            $target = Customer::query()
                ->lockForUpdate()
                ->findOrFail($customer->getKey());

            $target->forceFill([
                'IsActive' => $isActive,
            ]);

            $target->save();

            return $target;
        });
    }

    private function write(
        User $actor,
        Closure $operation,
    ): Customer {
        try {
            return DB::transaction(function () use ($actor, $operation): Customer {
                $verifiedActor = User::query()
                    ->lockForUpdate()
                    ->findOrFail($actor->getKey());

                Gate::forUser($verifiedActor)
                    ->authorize(Permission::ManageCustomers->value);

                return $this->audit->runWithContext(
                    new AuditContext($verifiedActor->User),
                    $operation,
                );
            });
        } catch (QueryException $exception) {
            $errorCode = (int) ($exception->errorInfo[1] ?? 0);

            if (in_array($errorCode, [2601, 2627], true)) {
                throw ValidationException::withMessages([
                    'name' => 'Nama Customer sudah terdaftar.',
                ]);
            }

            throw $exception;
        }
    }
}
