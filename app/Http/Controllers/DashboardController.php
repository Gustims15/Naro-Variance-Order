<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\CarMaker;
use App\Models\CarModel;
use App\Support\Dashboard\DashboardCache;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request, DashboardCache $cache): View|JsonResponse
    {
        $started = hrtime(true);
        Gate::authorize(Permission::ViewDashboard->value);

        if ($request->has('dashboard_data')) {
            $input = $request->validate([
                'dashboard_data' => ['required', 'in:periods,summary'],
                'compact' => ['sometimes', 'boolean'],
                'customer_id' => ['required', 'integer', 'min:1', 'max:2147483647'],
                'model_id' => ['required', 'integer', 'min:1', 'max:2147483647'],
                'mode' => ['required_if:dashboard_data,summary', 'nullable', 'in:weekly,monthly'],
                'start' => ['required_if:mode,weekly', 'nullable', 'date_format:Y-m-d', 'required_with:end'],
                'end' => ['required_if:mode,weekly', 'nullable', 'date_format:Y-m-d', 'required_with:start', 'after_or_equal:start'],
                'month' => ['required_if:mode,monthly', 'nullable', 'date_format:Y-m'],
            ]);

            $carmaker = (int) $input['customer_id'];
            $model = (int) $input['model_id'];

            if (! CarMaker::query()->availableForReporting()->whereKey($carmaker)->exists()) {
                throw ValidationException::withMessages(['customer_id' => 'CarMaker tidak tersedia.']);
            }
            if (! CarModel::query()->whereKey($model)->where('CarMakerId', $carmaker)->exists()) {
                throw ValidationException::withMessages(['model_id' => 'CarLane tidak sesuai dengan CarMaker.']);
            }

            $mode = $input['mode'] ?? null;
            $cacheStatus = 'BYPASS';
            if ($input['dashboard_data'] === 'periods') {
                [$data, $cacheStatus] = $cache->periods($request->user(), $carmaker, $model);
            } elseif ($mode === 'monthly') {
                [$data, $cacheStatus] = $cache->monthly($request->user(), $carmaker, $model, $input['month']);
            } else {
                $start = CarbonImmutable::parse($input['start'])->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
                $end = CarbonImmutable::parse($input['end'])->startOfWeek(CarbonImmutable::MONDAY)->addDays(6)->toDateString();
                if (CarbonImmutable::parse($start)->addWeeks(12)->toDateString() <= $end) {
                    throw ValidationException::withMessages(['end' => 'Maksimal 12 minggu dalam satu tampilan.']);
                }
                [$data, $cacheStatus] = $cache->weekly($request->user(), $carmaker, $model, $start, $end, (bool) ($input['compact'] ?? false));
            }

            return response()->json($data)
                ->header('Cache-Control', 'no-store')
                ->header('X-NORA-Dashboard-Cache', $cacheStatus)
                ->header('Server-Timing', 'dashboard;dur='.number_format((hrtime(true) - $started) / 1_000_000, 2, '.', ''));
        }

        $carmakers = CarMaker::query()
            ->select(['Id', 'CarMakerName', 'IsActive'])
            ->availableForReporting()->orderBy('CarMakerName')->orderBy('Id')->get();

        return view('dashboard.index', ['carmakers' => $carmakers]);
    }
}
