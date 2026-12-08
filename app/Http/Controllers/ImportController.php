<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ImportController extends Controller
{
    public function index(): View
    {
        Gate::authorize(Permission::ImportOrders->value);

        $customers = Customer::query()
            ->select([
                'Id',
                'CustomerName',
            ])
            ->where('IsActive', true)
            ->orderBy('CustomerName')
            ->orderBy('Id')
            ->get();

        $exportCustomers = Customer::query()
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

        return view('imports.index', [
            'customers' => $customers,
            'exportCustomers' => $exportCustomers,
        ]);
    }
}
