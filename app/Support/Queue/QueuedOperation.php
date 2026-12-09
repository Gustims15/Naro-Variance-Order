<?php

namespace App\Support\Queue;

use App\Enums\ActivityEvent;
use App\Enums\Permission;
use App\Enums\ProcessingStatus;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use LogicException;
use RuntimeException;
use Throwable;

abstract class QueuedOperation implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public const string CONNECTION = 'foundation';

    public const string QUEUE = 'foundation';

    public const int TIMEOUT = 55;

    public const int RETRY_AFTER = 120;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 30];

    final public function __construct(
        public readonly int $operationId,
        public readonly int $actorId,
    ) {}

    abstract protected function operationQuery(): Builder;

    abstract protected function permission(): Permission;

    /**
     * The adapter owns object-level authorization and database work. Publish external artifacts
     * idempotently because only writes on the operation connection participate in rollback.
     *
     * @return array<string, mixed>
     */
    abstract protected function process(Model $operation, User $actor): array;

    protected function queueName(): string
    {
        return self::QUEUE;
    }

    protected function lockDependencies(Connection $connection): void {}

    protected function outcomeEvent(ProcessingStatus $status): ?ActivityEvent
    {
        return null;
    }

    final public function displayName(): string
    {
        return static::class.':'.$this->operationId;
    }

    final public function submit(bool $background): void
    {
        $connection = $this->connectionForOperation();
        if (! $background) {
            if ($connection->transactionLevel() !== 0) {
                throw new LogicException('Run synchronous operations after the calling transaction commits.');
            }

            Bus::dispatchSync($this->onConnection('sync'));

            return;
        }

        $connection->transaction(function () use ($connection): void {
            $operation = $this->lockedOperation();
            if (ProcessingStatus::fromStored($operation->Status) !== ProcessingStatus::Pending) {
                return;
            }
            Gate::forUser(User::query()->findOrFail($this->actorId))->authorize($this->permission()->value);

            // Publish with the pending row on the same SQL connection. Workers see both at commit.
            $queue = $this->queueName();
            if (! $connection->table('dbo.jobs')->where('queue', $queue)
                ->where('payload->displayName', $this->displayName())->exists()) {
                Queue::connection(self::CONNECTION)->push($this->onConnection(self::CONNECTION), queue: $queue);
            }
        });
    }

    final public function handle(AuditService $audit): void
    {
        try {
            $connection = $this->connectionForOperation();
            $connection->transaction(function () use ($audit): void {
                $operation = $this->lockedOperation();
                if (ProcessingStatus::fromStored($operation->Status) !== ProcessingStatus::Pending) {
                    return;
                }

                $actor = User::query()->lockForUpdate()->findOrFail($this->actorId);
                Gate::forUser($actor)->authorize($this->permission()->value);
                $context = new AuditContext($actor->User);
                $audit->runWithContext($context, function () use ($context, $operation): void {
                    $operation->forceFill([
                        'Status' => 'PROCESSING',
                        'StartedAt' => $operation->StartedAt ?? $context->timestamp,
                    ])->save();
                });
            });
            $connection->transaction(function () use ($audit, $connection): void {
                $this->lockDependencies($connection);
                $operation = $this->lockedOperation();
                if (ProcessingStatus::fromStored($operation->Status) !== ProcessingStatus::Processing) {
                    return;
                }

                $actor = User::query()->lockForUpdate()->findOrFail($this->actorId);
                Gate::forUser($actor)->authorize($this->permission()->value);
                $audit->runWithContext(new AuditContext($actor->User), function () use ($audit, $operation, $actor): void {
                    $summary = $this->process($operation, $actor);
                    $operation->forceFill(['Status' => 'COMPLETED', 'CompletedAt' => now('UTC')])->save();
                    $this->recordOutcome($audit, $actor, ProcessingStatus::Completed, $summary);
                    $this->delete();
                });
            });
        } catch (Throwable) {
            // The native failed provider persists the exception string. Keep business data out of it.
            throw new RuntimeException('Foundation operation could not be processed.');
        }
    }

    final public function failed(?Throwable $exception): void
    {
        $audit = app(AuditService::class);
        $this->connectionForOperation()->transaction(function () use ($audit): void {
            $operation = $this->operationQuery()->lockForUpdate()->find($this->operationId);
            if ($operation === null || ! in_array(ProcessingStatus::fromStored($operation->Status), [ProcessingStatus::Pending, ProcessingStatus::Processing], true)) {
                return;
            }

            $actor = User::query()->lockForUpdate()->findOrFail($this->actorId);
            $audit->runWithContext(new AuditContext($actor->User), function () use ($audit, $operation, $actor): void {
                $operation->forceFill(['Status' => 'FAILED', 'CompletedAt' => now('UTC')])->save();
                $this->recordOutcome($audit, $actor, ProcessingStatus::Failed);
            });
        });
    }

    /** @param array<string, mixed> $summary */
    private function recordOutcome(AuditService $audit, User $actor, ProcessingStatus $status, array $summary = []): void
    {
        $event = $this->outcomeEvent($status);
        if ($event !== null) {
            $audit->record($event, $actor, $this->operationId, after: $summary);
        }
    }

    private function lockedOperation(): Model
    {
        return $this->operationQuery()->lockForUpdate()->findOrFail($this->operationId);
    }

    private function connectionForOperation(): Connection
    {
        $connection = $this->operationQuery()->getModel()->getConnection();
        if (Queue::connection(self::CONNECTION)->getDatabase() !== $connection
            || (new User)->getConnection() !== $connection) {
            throw new LogicException('Queue and business records must share the SQL connection.');
        }

        return $connection;
    }
}
