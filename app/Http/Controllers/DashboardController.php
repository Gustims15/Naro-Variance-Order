<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\Customer;
use App\Support\Dashboard\DashboardRead;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request, DashboardRead $reader): View|JsonResponse
    {
        Gate::authorize(Permission::ViewDashboard->value);

        if ($request->has('dashboard_data')) {
            $input = $request->validate([
                'dashboard_data' => ['required', 'in:periods,summary'],
                'customer_id' => ['nullable', 'integer', 'min:1'],
                'model_id' => ['nullable', 'integer', 'min:1'],
                'week' => ['nullable', 'date_format:Y-m-d'],
            ]);

            $customer = isset($input['customer_id']) ? (int) $input['customer_id'] : null;
            $model = isset($input['model_id']) ? (int) $input['model_id'] : null;
            $week = $input['week'] ?? null;

            if ($week !== null && CarbonImmutable::parse($week)->dayOfWeek !== CarbonImmutable::MONDAY) {
                throw ValidationException::withMessages(['week' => 'Periode harus dimulai pada hari Senin.']);
            }

            $data = $input['dashboard_data'] === 'periods'
                ? ['periods' => $reader->periods($customer, $model)]
                : $reader->summary($customer, $model, $week);

            return response()->json($data)->header('Cache-Control', 'no-store');
        }

        $customers = Customer::query()
            ->select(['Id', 'CustomerName', 'IsActive'])
            ->availableForReporting()->orderBy('CustomerName')->orderBy('Id')->get();

        return view('dashboard.index', ['customers' => $customers]);
    }
}
