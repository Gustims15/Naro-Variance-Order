<?php

namespace App\Support\Imports;

use App\Enums\ActivityEvent;
use App\Enums\Permission;
use App\Enums\ProcessingStatus;
use App\Models\ImportBatch;
use App\Models\User;
use App\Support\Cv\CvVersionLock;
use App\Support\Queue\QueuedOperation;
use App\Support\Variance\VarianceLock;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class CommitOrderImport extends QueuedOperation
{
    public const string QUEUE_NAME = 'order-import';

    protected function queueName(): string
    {
        return self::QUEUE_NAME;
    }

    protected function operationQuery(): Builder
    {
        return ImportBatch::query()->where('UserId', $this->actorId);
    }

    protected function permission(): Permission
    {
        return Permission::ImportOrders;
    }

    protected function lockDependencies(Connection $connection): void
    {
        CvVersionLock::acquire($connection, exclusive: false);
        $carmakerId = ImportBatch::query()->where('UserId', $this->actorId)->whereKey($this->operationId)->value('CarMakerId');
        if ($carmakerId !== null) {
            VarianceLock::acquire((int) $carmakerId);
        }
    }

    protected function process(Model $operation, User $actor): array
    {
        return app(OrderImport::class)->publish($operation, $actor);
    }

    protected function outcomeEvent(ProcessingStatus $status): ActivityEvent
    {
        return $status === ProcessingStatus::Completed ? ActivityEvent::OrderImported : ActivityEvent::OrderImportFailed;
    }
}
