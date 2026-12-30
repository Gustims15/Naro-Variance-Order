<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\CarMaker;
use App\Models\CarModel;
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
                'required',
                'integer',
                'min:1',
                'max:2147483647',
            ],
        ], [
            'customer_id.required' => 'Pilih CarMaker terlebih dahulu.',
            'customer_id.integer' => 'CarMaker tidak valid.',
            'customer_id.min' => 'CarMaker tidak valid.',
            'customer_id.max' => 'CarMaker tidak valid.',
        ]);

        $carmakerId = (int) $validated['customer_id'];

        if (! CarMaker::query()->availableForReporting()->whereKey($carmakerId)->exists()) {
            throw ValidationException::withMessages([
                'customer_id' => 'CarMaker tidak tersedia.',
            ]);
        }

        $carModels = CarModel::query()
            ->select(['Id', 'CarMakerId', 'CarModelName'])
            ->where('CarMakerId', $carmakerId)
            ->orderBy('CarModelName')
            ->orderBy('Id')
            ->get();

        return response()->json([
            'data' => $carModels->map(
                static fn (CarModel $carModel): array => [
                    'id' => (int) $carModel->Id,
                    'customer_id' => (int) $carModel->CarMakerId,
                    'name' => $carModel->CarModelName,
                ]
            )->values(),
        ]);
    }
}
