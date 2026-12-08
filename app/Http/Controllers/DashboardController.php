<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(): View
    {
        Gate::authorize(Permission::ViewDashboard->value);

        $customers = Customer::query()
            ->select([
                'Id',
                'CustomerName',
                'IsActive',
            ])
            ->where(function (Builder $query): void {
                $query->where('IsActive', true)
                    ->orWhereHas('snapshots.versions');
            })
            ->orderBy('CustomerName')
            ->orderBy('Id')
            ->get();

        return view('dashboard.index', [
            'customers' => $customers,
        ]);
    }
}
