<?php

namespace App\Support\Exports;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use LogicException;

final class ExportQueue
{
    public const string CONNECTION = 'export';

    public const string QUEUE = 'export';

    public const int TIMEOUT = 300;

    public const int RETRY_AFTER = 420;

    public const int MEMORY = 384;

    public const int TEMPORARY_RETENTION_MINUTES = 60;

    public const int DOWNLOAD_RETENTION_MINUTES = 5;

    public static function command(): array
    {
        return [
            PHP_BINARY,
            '-d',
            'memory_limit='.self::MEMORY.'M',
            '-d',
            'opcache.enable_cli=1',
            '-d',
            'opcache.jit=disable',
            base_path('artisan'),
            'queue:work',
            self::CONNECTION,
            '--queue='.self::QUEUE,
            '--sleep=2',
            '--memory=96',
            '--timeout=0',
            '--tries=3',
            '--max-jobs=1',
            '--json',
            '--no-interaction',
        ];
    }

    public static function push(object $job, int $delay = 0): void
    {
        $queue = Queue::connection(self::CONNECTION);
        if (DB::transactionLevel() < 1 || $queue->getDatabase() !== DB::connection()) {
            throw new LogicException('Export ticket must share the manifest transaction.');
        }
        $id = $delay > 0 ? $queue->later($delay, $job, queue: self::QUEUE) : $queue->push($job, queue: self::QUEUE);
        if (! is_numeric($id) || (int) $id < 1) {
            throw new LogicException('Export queue ticket was not persisted.');
        }
    }

    public static function lock(string $key, string $owner = 'Session'): bool
    {
        $status = DB::connection()->scalar(<<<'SQL'
            SET NOCOUNT ON;
            DECLARE @status int;
            EXEC @status = sys.sp_getapplock @Resource = ?, @LockOwner = ?, @LockMode = 'Exclusive', @LockTimeout = 0;
            SELECT @status;
            SQL, ['NoraPpc.Export.'.$key, $owner], false);

        return is_numeric($status) && (int) $status >= 0;
    }

    public static function unlock(string $key): void
    {
        DB::statement("EXEC sys.sp_releaseapplock @Resource = ?, @LockOwner = 'Session'", ['NoraPpc.Export.'.$key]);
    }
}
