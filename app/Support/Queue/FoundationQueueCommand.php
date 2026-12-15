<?php

namespace App\Support\Queue;

use App\Support\Imports\CommitOrderImport;

final class FoundationQueueCommand
{
    /** @return list<string> */
    public static function persistent(): array
    {
        return [
            PHP_BINARY, '-d', 'memory_limit=128M', base_path('artisan'), 'queue:work',
            QueuedOperation::CONNECTION, '--queue='.QueuedOperation::QUEUE.','.CommitOrderImport::QUEUE_NAME,
            '--sleep=1', '--memory=128', '--timeout=0', '--tries=3', '--json', '--no-interaction',
        ];
    }
}
