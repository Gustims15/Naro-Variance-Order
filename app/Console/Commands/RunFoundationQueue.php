<?php

namespace App\Console\Commands;

use App\Support\Imports\CommitOrderImport;
use App\Support\Queue\QueuedOperation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

#[Signature('nora:queue-worker {token}')]
#[Description('Supervise the foundation database queue with a Windows-compatible execution limit')]
final class RunFoundationQueue extends Command
{
    public function handle(): int
    {
        $token = (string) $this->argument('token');
        if (preg_match('/\A[0-9a-f]{32}\z/', $token) !== 1) {
            $this->error('Invalid worker token.');

            return self::FAILURE;
        }

        $connection = Queue::connection(QueuedOperation::CONNECTION)->getDatabase();
        if ($connection->getDriverName() !== 'sqlsrv'
            || config('queue.failed.driver') !== 'database-uuids'
            || app('db')->connection(config('queue.failed.database')) !== $connection) {
            $this->error('The queue and failed-job provider must use the same SQL Server connection.');

            return self::FAILURE;
        }

        $state = storage_path('framework/foundation-'.$token);
        $lock = fopen(storage_path('framework/foundation-worker.lock'), 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->error('Another foundation worker owns the runtime lock.');

            return self::FAILURE;
        }

        try {
            $ready = false;
            while (! is_file($state.'.stop')) {
                $process = new Process([
                    PHP_BINARY, '-d', 'memory_limit=128M', base_path('artisan'), 'queue:work',
                    QueuedOperation::CONNECTION, '--queue='.QueuedOperation::QUEUE.','.CommitOrderImport::QUEUE_NAME, '--once', '--sleep=0',
                    '--memory=128', '--timeout=0', '--tries=3', '--no-interaction',
                ], timeout: QueuedOperation::TIMEOUT);
                try {
                    if ($process->run() !== 0) {
                        $this->error('Foundation queue child exited unsuccessfully.');
                        sleep(5);

                        continue;
                    }
                } catch (ProcessTimedOutException) {
                    $this->warn('Foundation queue child exceeded its time limit. Expired work will be reserved again.');

                    continue;
                }

                if (! $ready) {
                    if (file_put_contents($state.'.ready', (string) getmypid()) === false) {
                        return self::FAILURE;
                    }
                    $ready = true;
                }
                if ($process->getOutput() === '') {
                    usleep(2_000_000);
                }
                clearstatcache(true, $state.'.stop');
            }

            return self::SUCCESS;
        } finally {
            if (is_file($state.'.ready')) {
                unlink($state.'.ready');
            }
            fclose($lock);
        }
    }
}
