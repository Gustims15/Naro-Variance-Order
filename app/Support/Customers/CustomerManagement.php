<?php

namespace App\Support\Customers;

use App\Enums\ActivityEvent;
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
        return $this->write($actor, function (User $verifiedActor) use ($name, $isActive): Customer {
            $customer = new Customer;

            $customer->forceFill([
                'CustomerName' => $name,
                'IsActive' => $isActive,
            ]);

            $customer->save();
            $this->audit->record(ActivityEvent::CustomerCreated, $verifiedActor, $customer->Id, after: $customer->getAttributes());

            return $customer;
        });
    }

    public function update(
        User $actor,
        Customer $customer,
        string $name,
        bool $isActive,
    ): Customer {
        return $this->write($actor, function (User $verifiedActor) use ($customer, $name, $isActive): Customer {
            $target = Customer::query()
                ->notDeleted()
                ->lockForUpdate()
                ->findOrFail($customer->getKey());

            $before = $target->getAttributes();
            $target->forceFill([
                'CustomerName' => $name,
                'IsActive' => $isActive,
            ]);

            $target->save();
            $this->recordChanges($verifiedActor, $target, $before);

            return $target;
        });
    }

    public function setStatus(
        User $actor,
        Customer $customer,
        bool $isActive,
    ): Customer {
        return $this->write($actor, function (User $verifiedActor) use ($customer, $isActive): Customer {
            $target = Customer::query()
                ->notDeleted()
                ->lockForUpdate()
                ->findOrFail($customer->getKey());

            $before = $target->getAttributes();
            $target->forceFill([
                'IsActive' => $isActive,
            ]);

            $target->save();
            $this->recordChanges($verifiedActor, $target, $before);

            return $target;
        });
    }

    public function delete(User $actor, Customer $customer): Customer
    {
        return $this->write($actor, function (User $verifiedActor) use ($customer): Customer {
            Gate::forUser($verifiedActor)->authorize(Permission::DeleteCustomers->value);

            $target = Customer::query()->notDeleted()->lockForUpdate()->findOrFail($customer->getKey());
            $before = $target->getAttributes();
            $target->forceFill(['IsDeleted' => true, 'IsActive' => false])->save();
            $this->audit->record(ActivityEvent::CustomerDeleted, $verifiedActor, $target->Id, $before, $target->getAttributes());

            return $target;
        });
    }

    /** @param array<string, mixed> $before */
    private function recordChanges(User $actor, Customer $customer, array $before): void
    {
        foreach ([ActivityEvent::CustomerEdited, ActivityEvent::CustomerStatusChanged] as $event) {
            $changed = array_intersect_key($customer->getChanges(), array_flip($event->fields()));
            if ($changed !== []) {
                $this->audit->record($event, $actor, $customer->Id, array_intersect_key($before, $changed), $changed);
            }
        }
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
                    fn (): Customer => $operation($verifiedActor),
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
