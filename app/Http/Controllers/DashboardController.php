<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\CarMaker;
use App\Models\CarModel;
use App\Support\Dashboard\DashboardCache;
use App\Support\Dashboard\DashboardRead;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request, DashboardRead $reader, DashboardCache $cache): View|JsonResponse
    {
        Gate::authorize(Permission::ViewDashboard->value);

        if ($request->has('dashboard_data')) {
            $input = $request->validate([
                'dashboard_data' => ['required', 'in:periods,summary'],
                'customer_id' => ['nullable', 'integer', 'min:1'],
                'model_id' => ['nullable', 'integer', 'min:1'],
                'week' => ['nullable', 'date_format:Y-m-d'],
                'mode' => ['nullable', 'in:weekly,monthly'],
                'start' => ['nullable', 'date_format:Y-m-d', 'required_with:end'],
                'end' => ['nullable', 'date_format:Y-m-d', 'required_with:start', 'after_or_equal:start'],
                'month' => ['nullable', 'date_format:Y-m'],
            ]);

            $carmaker = isset($input['customer_id']) ? (int) $input['customer_id'] : null;
            $model = isset($input['model_id']) ? (int) $input['model_id'] : null;
            $week = $input['week'] ?? null;

            if ($week !== null && CarbonImmutable::parse($week)->dayOfWeek !== CarbonImmutable::MONDAY) {
                throw ValidationException::withMessages(['week' => 'Periode harus dimulai pada hari Senin.']);
            }

            $mode = $input['mode'] ?? null;
            $cacheStatus = 'BYPASS';
            if ($input['dashboard_data'] === 'periods') {
                $data = ['periods' => $reader->periods($carmaker, $model),
                    'months' => $reader->months($carmaker, $model)];
            } elseif ($mode === 'monthly') {
                if (empty($input['month'])) {
                    throw ValidationException::withMessages(['month' => 'Pilih bulan laporan.']);
                }
                [$data, $cacheStatus] = $cache->monthly($request->user(), $carmaker, $model, $input['month']);
            } elseif ($mode === 'weekly') {
                $start = $input['start'] ?? null;
                $end = $input['end'] ?? null;
                if ($start !== null) {
                    $start = CarbonImmutable::parse($start)->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
                    $end = CarbonImmutable::parse($end)->startOfWeek(CarbonImmutable::MONDAY)->addDays(6)->toDateString();
                    if (CarbonImmutable::parse($start)->addWeeks(12)->toDateString() <= $end) {
                        throw ValidationException::withMessages(['end' => 'Maksimal 12 minggu dalam satu tampilan.']);
                    }
                }
                [$data, $cacheStatus] = $cache->weekly($request->user(), $carmaker, $model, $start, $end);
            } else {
                // Existing read-only audit contract.
                $data = $reader->summary($carmaker, $model, $week);
            }

            return response()->json($data)
                ->header('Cache-Control', 'no-store')
                ->header('X-NORA-Dashboard-Cache', $cacheStatus);
        }

        $carmakers = CarMaker::query()
            ->select(['Id', 'CarMakerName', 'IsActive'])
            ->availableForReporting()->orderBy('CarMakerName')->orderBy('Id')->get();

        // Initial navbar names use the same reportable master scope as the
        // existing CarLane selector. No extra browser request on first paint.
        $dashboardCarLaneNames = CarModel::query()
            ->whereIntegerInRaw('CarMakerId', $carmakers->modelKeys())
            ->orderBy('CarModelName')->pluck('CarModelName')->unique()->values();

        return view('dashboard.index', [
            'carmakers' => $carmakers,
            'dashboardCarLaneNames' => $dashboardCarLaneNames,
        ]);
    }
}
