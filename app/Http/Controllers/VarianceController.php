<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\Snapshot;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\Variance\VarianceLock;
use App\Support\Variance\VarianceRead;
use App\Support\Variance\VarianceScheduling;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class VarianceController extends Controller
{
    public function aggregate(Request $request, VarianceRead $reader): JsonResponse
    {
        $input = $request->validate(['customer_id' => ['required', 'integer', 'min:1'], 'version_id' => ['required', 'integer', 'min:1']]);

        return response()->json($reader->aggregate($request->user(), (int) $input['customer_id'], (int) $input['version_id']));
    }

    public function recalculate(Request $request, int $snapshot, VarianceScheduling $scheduling, AuditService $audit): JsonResponse
    {
        $actor = $request->user();
        Gate::forUser($actor)->authorize(Permission::ProcessVariance->value);
        DB::transaction(function () use ($actor, $snapshot, $scheduling, $audit): void {
            $record = Snapshot::query()->findOrFail($snapshot);
            VarianceLock::acquire($record->CustomerId);
            $audit->runWithContext(new AuditContext($actor->User), fn () => $scheduling->changed($record->Id, $actor));
        }, 3);

        return response()->json(['message' => 'Variance yang belum tersedia dijadwalkan; hasil yang masih valid dipertahankan.'], 202);
    }
}
