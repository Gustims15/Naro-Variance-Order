<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\CarModel;
use App\Models\CarMaker;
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
            'customer_id.integer' => 'CarMaker tidak valid.',
            'customer_id.min' => 'CarMaker tidak valid.',
            'customer_id.max' => 'CarMaker tidak valid.',
        ]);

        $carmakerId = isset($validated['customer_id'])
            ? (int) $validated['customer_id']
            : null;

        $availableCarMakers = CarMaker::query()->availableForReporting();

        if ($carmakerId !== null) {
            $carmakerExists = (clone $availableCarMakers)
                ->whereKey($carmakerId)
                ->exists();

            if (! $carmakerExists) {
                throw ValidationException::withMessages([
                    'customer_id' => 'CarMaker tidak tersedia.',
                ]);
            }
        }

        $carModels = CarModel::query()
            ->select([
                'Id',
                'CarMakerId',
                'CarModelName',
            ])
            ->whereIn(
                'CarMakerId',
                $availableCarMakers->select('Id')
            )
            ->when(
                $carmakerId !== null,
                fn (Builder $query) => $query
                    ->where('CarMakerId', $carmakerId)
            )
            ->with('carmaker:Id,CarMakerName')
            ->orderBy('CarModelName')
            ->orderBy('CarMakerId')
            ->orderBy('Id')
            ->get();

        return response()->json([
            'data' => $carModels->map(
                static fn (CarModel $carModel): array => [
                    'id' => (int) $carModel->Id,
                    'customer_id' => (int) $carModel->CarMakerId,
                    'customer_name' => $carModel->carmaker->CarMakerName,
                    'name' => $carModel->CarModelName,
                ]
            )->values(),
        ]);
    }
}
