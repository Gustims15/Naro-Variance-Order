<?php

namespace App\Support\Queue;

use App\Support\Exports\CleanupExports;
use App\Support\Exports\ExportQueue;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

final class FoundationQueueSupervisor
{
    private const int IDLE_DELAY_NANOSECONDS = 2_000_000_000;

    private const int RETRY_DELAY_NANOSECONDS = 5_000_000_000;

    /** @var resource|null */
    private $lock = null;

    private ?Process $worker = null;

    private int $nextRunAt = 0;

    private ?int $jobDeadlineAt = null;

    private string $outputBuffer = '';

    private bool $lockConflictLogged = false;

    private bool $configurationChecked = false;

    private bool $configurationIsValid = false;

    private int $nextCleanupAt = 0;

    public function __construct(private readonly bool $export = false) {}

    public function tick(): void
    {
        if (! $this->configurationChecked) {
            $this->configurationChecked = true;
            $this->configurationIsValid = $this->validateQueueConfiguration();
        }

        if (! $this->configurationIsValid) {
            return;
        }

        if (! $this->ownsLock() && ! $this->acquireLock()) {
            return;
        }

        if ($this->export && hrtime(true) >= $this->nextCleanupAt) {
            $this->nextCleanupAt = hrtime(true) + 300_000_000_000;
            try {
                CleanupExports::schedule();
            } catch (Throwable $exception) {
                Log::error('Could not schedule export cleanup.', ['type' => $exception::class]);
            }
        }

        if ($this->worker !== null) {
            try {
                if ($this->worker->isRunning()) {
                    if ($this->jobDeadlineAt !== null && hrtime(true) >= $this->jobDeadlineAt) {
                        $this->worker->stop(0);
                        $this->resetWorker();
                        $this->nextRunAt = hrtime(true) + self::RETRY_DELAY_NANOSECONDS;
                        Log::warning($this->label().' job exceeded its process timeout.');
                    }

                    return;
                }

                $exitCode = $this->worker->getExitCode();
            } catch (ProcessTimedOutException) {
                $this->resetWorker();
                $this->nextRunAt = hrtime(true) + self::RETRY_DELAY_NANOSECONDS;
                Log::warning($this->label().' worker exceeded its process timeout.');

                return;
            }

            $this->resetWorker();
            $memoryRecycle = $this->export && $exitCode === Worker::EXIT_MEMORY_LIMIT;
            $normalStop = $exitCode === 0 || $memoryRecycle;
            $this->nextRunAt = hrtime(true) + ($normalStop ? self::IDLE_DELAY_NANOSECONDS : self::RETRY_DELAY_NANOSECONDS);

            if ($memoryRecycle) {
                Log::info($this->label().' worker reached its memory recycle threshold; it will be restarted.', ['exit_code' => $exitCode]);
            } elseif ($exitCode !== 0) {
                Log::error($this->label().' worker exited unsuccessfully.', ['exit_code' => $exitCode]);
            } else {
                Log::info($this->label().' worker stopped; it will be restarted.');
            }
        }

        if (hrtime(true) < $this->nextRunAt) {
            return;
        }

        try {
            $this->worker = new Process(
                $this->export ? ExportQueue::command() : FoundationQueueCommand::persistent(),
                base_path(),
                timeout: null,
            );
            $this->worker->disableOutput();
            $this->worker->start(function (string $type, string $output): void {
                $this->captureWorkerOutput($type, $output);
            });
        } catch (Throwable $exception) {
            $this->resetWorker();
            $this->nextRunAt = hrtime(true) + self::RETRY_DELAY_NANOSECONDS;
            Log::error($this->label().' worker could not be started.', [
                'exception_type' => $exception::class,
                'exception_code' => $exception->getCode(),
            ]);
        }
    }

    public function stop(): void
    {
        try {
            if ($this->worker !== null && $this->worker->isRunning()) {
                $this->worker->stop(5);
            }
        } catch (Throwable $exception) {
            Log::error($this->label().' worker could not be stopped cleanly.', [
                'exception_type' => $exception::class,
                'exception_code' => $exception->getCode(),
            ]);
        } finally {
            $this->resetWorker();

            if (is_resource($this->lock)) {
                flock($this->lock, LOCK_UN);
                fclose($this->lock);
            }

            $this->lock = null;
        }
    }

    private function ownsLock(): bool
    {
        return is_resource($this->lock);
    }

    private function label(): string
    {
        return $this->export ? 'Export queue' : 'Foundation queue';
    }

    private function captureWorkerOutput(string $type, string $output): void
    {
        if ($type !== Process::OUT) {
            return;
        }

        $this->outputBuffer .= $output;
        while (($newline = strpos($this->outputBuffer, "\n")) !== false) {
            $line = substr($this->outputBuffer, 0, $newline);
            $this->outputBuffer = substr($this->outputBuffer, $newline + 1);
            $event = json_decode($line, true);

            if (! is_array($event) || ! isset($event['status'])) {
                continue;
            }

            $this->jobDeadlineAt = $event['status'] === 'starting'
                ? hrtime(true) + ($this->export ? ExportQueue::TIMEOUT : QueuedOperation::TIMEOUT) * 1_000_000_000
                : null;
        }

        if (strlen($this->outputBuffer) > 8192) {
            $this->outputBuffer = substr($this->outputBuffer, -8192);
        }
    }

    private function resetWorker(): void
    {
        $this->worker = null;
        $this->jobDeadlineAt = null;
        $this->outputBuffer = '';
    }

    private function validateQueueConfiguration(): bool
    {
        try {
            $connection = Queue::connection($this->export ? ExportQueue::CONNECTION : QueuedOperation::CONNECTION)->getDatabase();
            if ($connection->getDriverName() === 'sqlsrv'
                && config('queue.failed.driver') === 'database-uuids'
                && app('db')->connection(config('queue.failed.database')) === $connection) {
                return true;
            }
        } catch (Throwable $exception) {
            Log::error($this->label().' configuration could not be validated.', [
                'exception_type' => $exception::class,
                'exception_code' => $exception->getCode(),
            ]);

            return false;
        }

        Log::error($this->label().' and failed-job storage must share the same SQL Server connection.');

        return false;
    }

    private function acquireLock(): bool
    {
        if (hrtime(true) < $this->nextRunAt) {
            return false;
        }

        $lock = @fopen(storage_path('framework/'.($this->export ? 'export' : 'foundation').'-worker.lock'), 'c');
        if ($lock === false) {
            $this->nextRunAt = hrtime(true) + self::RETRY_DELAY_NANOSECONDS;
            Log::error($this->label().' worker lock could not be opened.');

            return false;
        }

        if (! @flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $this->nextRunAt = hrtime(true) + self::RETRY_DELAY_NANOSECONDS;
            if (! $this->lockConflictLogged) {
                Log::notice('Another server process already owns the '.$this->label().' worker lock.');
                $this->lockConflictLogged = true;
            }

            return false;
        }

        $this->lock = $lock;
        $this->lockConflictLogged = false;

        return true;
    }
}
