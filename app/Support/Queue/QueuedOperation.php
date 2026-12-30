<?php

namespace App\Support\Queue;

use App\Enums\ActivityEvent;
use App\Enums\Permission;
use App\Enums\ProcessingStatus;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use LogicException;
use PDOException;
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

    final public function submit(): void
    {
        $connection = $this->connectionForOperation();
        $connection->transaction(function () use ($connection): void {
            $operation = $this->lockedOperation();
            if (ProcessingStatus::fromStored($operation->Status) !== ProcessingStatus::Pending) {
                return;
            }
            Gate::forUser(User::query()->findOrFail($this->actorId))->authorize($this->permission()->value);

            $queue = $this->queueName();
            $queueId = $connection->table('dbo.jobs')->where('queue', $queue)
                ->where('payload->displayName', $this->displayName())->value('id');
            if ($queueId === null) {
                $queueId = Queue::connection(self::CONNECTION)->push($this->onConnection(self::CONNECTION), queue: $queue);
            }
            if (! is_numeric($queueId) || (int) $queueId < 1) {
                throw new RuntimeException('Foundation queue ticket could not be persisted.');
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
                    $operation->forceFill(['Status' => 'COMPLETED', 'CompletedAt' => now('Asia/Jakarta')])->save();
                    $this->recordOutcome($audit, $actor, ProcessingStatus::Completed, $summary);
                    $this->delete();
                });
            });
        } catch (Throwable $exception) {
            $reason = match (true) {
                $exception instanceof OperationConflict => $exception->reason,
                $exception instanceof AuthorizationException => 'authorization_denied',
                $exception instanceof ValidationException => 'validation_rejected',
                default => 'processing_error',
            };
            $this->logFailure($exception, $reason);

            $failure = new RuntimeException('Foundation operation could not be processed ['.$reason.'].');
            if ($reason === 'processing_error') {
                throw $failure;
            }

            try {
                if ($this->job !== null) {
                    $this->fail($failure);
                } else {
                    $this->failed($failure);
                }
            } catch (Throwable $failureException) {
                $this->logFailure($failureException, 'failure_recording_error');
                throw new RuntimeException('Foundation failure could not be recorded.');
            }
        }
    }

    private function logFailure(Throwable $exception, string $reason): void
    {
        $root = $exception;
        for ($depth = 0; $depth < 16 && $root->getPrevious() !== null; $depth++) {
            $root = $root->getPrevious();
        }
        $context = [
            'operation' => static::class,
            'operation_id' => $this->operationId,
            'actor_id' => $this->actorId,
            'queue' => $this->queueName(),
            'reason' => $reason,
            'exception_type' => $exception::class,
            'root_type' => $root::class,
            'root_file' => basename($root->getFile()),
            'root_line' => $root->getLine(),
        ];
        if ($root instanceof PDOException) {
            $sqlState = $root->errorInfo[0] ?? null;
            $nativeCode = $root->errorInfo[1] ?? null;
            if (is_string($sqlState) && preg_match('/^[A-Z0-9]{5}$/D', $sqlState) === 1) {
                $context['sql_state'] = $sqlState;
            }
            if (is_int($nativeCode) || (is_string($nativeCode) && preg_match('/^-?[0-9]{1,10}$/D', $nativeCode) === 1)) {
                $context['database_code'] = (int) $nativeCode;
            }
        }
        Log::warning('Foundation operation failure.', $context);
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
                $operation->forceFill(['Status' => 'FAILED', 'CompletedAt' => now('Asia/Jakarta')])->save();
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
