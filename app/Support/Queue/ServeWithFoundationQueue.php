<?php

namespace App\Support\Queue;

use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Support\Carbon;

final class ServeWithFoundationQueue extends ServeCommand
{
    private FoundationQueueSupervisor $exportSupervisor;

    public function __construct(private FoundationQueueSupervisor $supervisor)
    {
        parent::__construct();
        $this->exportSupervisor = new FoundationQueueSupervisor(export: true);
    }

    public function handle(): int
    {
        $this->supervisor->tick();
        if (
            ! app()->environment('local')
            || getenv('NORA_MANUAL_EXPORT_WORKER') !== '1'
        ) {
            $this->exportSupervisor->tick();
        }
        register_shutdown_function([$this->supervisor, 'stop']);
        register_shutdown_function([$this->exportSupervisor, 'stop']);

        try {
            return $this->serveWithFoundationQueue();
        } finally {
            $this->supervisor->stop();
            $this->exportSupervisor->stop();
        }
    }

    private function serveWithFoundationQueue(): int
    {
        $environmentFile = $this->option('env')
            ? base_path('.env').'.'.$this->option('env')
            : base_path('.env');
        $hasEnvironment = file_exists($environmentFile);
        $environmentLastModified = $hasEnvironment
            ? filemtime($environmentFile)
            : Carbon::now()->addDays(30)->getTimestamp();

        $process = $this->startProcess($hasEnvironment);

        while ($process->isRunning()) {
            $this->supervisor->tick();
            if (
                ! app()->environment('local')
                || getenv('NORA_MANUAL_EXPORT_WORKER') !== '1'
            ) {
                $this->exportSupervisor->tick();
            }

            if ($hasEnvironment) {
                clearstatcache(false, $environmentFile);
            }

            if (! $this->option('no-reload')
                && $hasEnvironment
                && filemtime($environmentFile) > $environmentLastModified) {
                $environmentLastModified = filemtime($environmentFile);

                $this->newLine();
                $this->components->info('Environment modified. Restarting server...');
                $process->stop(5);
                $this->serverRunningHasBeenDisplayed = false;
                $process = $this->startProcess($hasEnvironment);
            }

            usleep(500_000);
        }

        $status = $process->getExitCode() ?? self::SUCCESS;
        if ($status && $this->canTryAnotherPort()) {
            $this->portOffset += 1;

            return $this->serveWithFoundationQueue();
        }

        return $status;
    }
}
