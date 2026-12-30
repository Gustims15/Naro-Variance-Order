<?php

namespace App\Support\Variance;

use App\Enums\ActivityEvent;
use App\Models\User;
use App\Models\VarianceRun;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\Queue\QueuedOperation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class CalculateVariance implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = QueuedOperation::TIMEOUT;

    /** @var list<int> */
    public array $backoff = [10, 30];

    public function __construct(public readonly int $runId, public readonly int $customerId, public readonly int $actorId) {}

    public function handle(AuditService $audit, VarianceScheduling $scheduling, VarianceCalculation $engine): void
    {
        try {
            DB::transaction(function () use ($audit, $scheduling, $engine): void {
                VarianceLock::acquire($this->customerId);
                $run = VarianceRun::query()->lockForUpdate()->findOrFail($this->runId);
                if (! $run->IsCurrent || ! in_array($run->Status, ['PENDING', 'PROCESSING'], true)) {
                    return;
                }

                $actor = User::query()->findOrFail($this->actorId);
                $audit->runWithContext(new AuditContext($run->RegisterUser), function () use ($audit, $scheduling, $engine, $run, $actor): void {
                    if (! $scheduling->isApplicable($run, $this->customerId)) {
                        $run->forceFill(['Status' => 'STALE', 'IsCurrent' => false])->save();

                        return;
                    }
                    $start = hrtime(true);
                    $run->forceFill(['Status' => 'PROCESSING', 'StartedAt' => now('Asia/Jakarta')])->save();
                    $engine->calculate($run);
                    $run->forceFill([
                        'Status' => 'COMPLETED', 'CompletedAt' => now('Asia/Jakarta'),
                        'ProcessingTimeMs' => (int) ((hrtime(true) - $start) / 1_000_000), 'ErrorMessage' => null,
                    ])->save();
                    $audit->record(ActivityEvent::VarianceCalculated, $actor, $run->Id);
                });
                $this->delete();
            }, 3);
        } catch (Throwable) {
            throw new RuntimeException('Variance calculation failed; retry or inspect the run status.');
        }
    }

    public function failed(?Throwable $exception): void
    {
        DB::transaction(function (): void {
            VarianceLock::acquire($this->customerId);
            $run = VarianceRun::query()->lockForUpdate()->find($this->runId);
            if ($run === null || ! $run->IsCurrent || ! in_array($run->Status, ['PENDING', 'PROCESSING'], true)) {
                return;
            }
            $audit = app(AuditService::class);
            $audit->runWithContext(new AuditContext($run->RegisterUser), function () use ($run, $audit): void {
                $run->forceFill(['Status' => 'FAILED', 'IsCurrent' => false, 'CompletedAt' => now('Asia/Jakarta'),
                    'ErrorMessage' => 'Calculation failed after queue retries.'])->save();
                $audit->record(ActivityEvent::VarianceFailed, User::query()->find($this->actorId), $run->Id);
            });
        }, 3);
    }
}
