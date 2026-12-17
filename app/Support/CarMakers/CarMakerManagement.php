<?php

namespace App\Support\CarMakers;

use App\Enums\ActivityEvent;
use App\Enums\Permission;
use App\Models\CarMaker;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class CarMakerManagement
{
    public function __construct(
        private readonly AuditService $audit,
    ) {}

    public function create(
        User $actor,
        string $name,
        bool $isActive = true,
    ): CarMaker {
        return $this->write($actor, function (User $verifiedActor) use ($name, $isActive): CarMaker {
            $carmaker = new CarMaker;

            $carmaker->forceFill([
                'CarMakerName' => $name,
                'IsActive' => $isActive,
            ]);

            $carmaker->save();
            $this->audit->record(ActivityEvent::CarMakerCreated, $verifiedActor, $carmaker->Id, after: $carmaker->getAttributes());

            return $carmaker;
        });
    }

    public function update(
        User $actor,
        CarMaker $carmaker,
        string $name,
        bool $isActive,
    ): CarMaker {
        return $this->write($actor, function (User $verifiedActor) use ($carmaker, $name, $isActive): CarMaker {
            $target = CarMaker::query()
                ->notDeleted()
                ->lockForUpdate()
                ->findOrFail($carmaker->getKey());

            $before = $target->getAttributes();
            $target->forceFill([
                'CarMakerName' => $name,
                'IsActive' => $isActive,
            ]);

            $target->save();
            $this->recordChanges($verifiedActor, $target, $before);

            return $target;
        });
    }

    public function setStatus(
        User $actor,
        CarMaker $carmaker,
        bool $isActive,
    ): CarMaker {
        return $this->write($actor, function (User $verifiedActor) use ($carmaker, $isActive): CarMaker {
            $target = CarMaker::query()
                ->notDeleted()
                ->lockForUpdate()
                ->findOrFail($carmaker->getKey());

            $before = $target->getAttributes();
            $target->forceFill([
                'IsActive' => $isActive,
            ]);

            $target->save();
            $this->recordChanges($verifiedActor, $target, $before);

            return $target;
        });
    }

    public function delete(User $actor, CarMaker $carmaker): CarMaker
    {
        return $this->write($actor, function (User $verifiedActor) use ($carmaker): CarMaker {
            Gate::forUser($verifiedActor)->authorize(Permission::DeleteCarMakers->value);

            $target = CarMaker::query()->notDeleted()->lockForUpdate()->findOrFail($carmaker->getKey());
            $before = $target->getAttributes();
            $target->forceFill(['IsDeleted' => true, 'IsActive' => false])->save();
            $this->audit->record(ActivityEvent::CarMakerDeleted, $verifiedActor, $target->Id, $before, $target->getAttributes());

            return $target;
        });
    }

    /** @param array<string, mixed> $before */
    private function recordChanges(User $actor, CarMaker $carmaker, array $before): void
    {
        foreach ([ActivityEvent::CarMakerEdited, ActivityEvent::CarMakerStatusChanged] as $event) {
            $changed = array_intersect_key($carmaker->getChanges(), array_flip($event->fields()));
            if ($changed !== []) {
                $this->audit->record($event, $actor, $carmaker->Id, array_intersect_key($before, $changed), $changed);
            }
        }
    }

    private function write(
        User $actor,
        Closure $operation,
    ): CarMaker {
        try {
            return DB::transaction(function () use ($actor, $operation): CarMaker {
                $verifiedActor = User::query()
                    ->lockForUpdate()
                    ->findOrFail($actor->getKey());

                Gate::forUser($verifiedActor)
                    ->authorize(Permission::ManageCarMakers->value);

                return $this->audit->runWithContext(
                    new AuditContext($verifiedActor->User),
                    fn (): CarMaker => $operation($verifiedActor),
                );
            });
        } catch (QueryException $exception) {
            $errorCode = (int) ($exception->errorInfo[1] ?? 0);

            if (in_array($errorCode, [2601, 2627], true)) {
                throw ValidationException::withMessages([
                    'name' => 'Nama CarMaker sudah terdaftar.',
                ]);
            }

            throw $exception;
        }
    }
}
