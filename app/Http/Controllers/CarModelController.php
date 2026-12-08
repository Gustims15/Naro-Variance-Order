<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\CarModel;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CarModelController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize(Permission::ViewDashboard->value);

        $validated = $request->validate([
            'customer_id' => [
                'nullable',
                'integer',
                'min:1',
                'max:2147483647',
            ],
        ], [
            'customer_id.integer' => 'Customer tidak valid.',
            'customer_id.min' => 'Customer tidak valid.',
            'customer_id.max' => 'Customer tidak valid.',
        ]);

        $customerId = isset($validated['customer_id'])
            ? (int) $validated['customer_id']
            : null;

        $availableCustomers = Customer::query()
            ->where(function (Builder $query): void {
                $query->where('IsActive', true)
                    ->orWhereHas('snapshots.versions');
            });

        if ($customerId !== null) {
            $customerExists = (clone $availableCustomers)
                ->whereKey($customerId)
                ->exists();

            if (! $customerExists) {
                throw ValidationException::withMessages([
                    'customer_id' => 'Customer tidak tersedia.',
                ]);
            }
        }

        $carModels = CarModel::query()
            ->select([
                'Id',
                'CustomerId',
                'CarModelName',
            ])
            ->whereIn(
                'CustomerId',
                $availableCustomers->select('Id')
            )
            ->when(
                $customerId !== null,
                fn (Builder $query) => $query
                    ->where('CustomerId', $customerId)
            )
            ->with('customer:Id,CustomerName')
            ->orderBy('CarModelName')
            ->orderBy('CustomerId')
            ->orderBy('Id')
            ->get();

        return response()->json([
            'data' => $carModels->map(
                static fn (CarModel $carModel): array => [
                    'id' => (int) $carModel->Id,
                    'customer_id' => (int) $carModel->CustomerId,
                    'customer_name' => $carModel->customer->CustomerName,
                    'name' => $carModel->CarModelName,
                ]
            )->values(),
        ]);
    }
}
