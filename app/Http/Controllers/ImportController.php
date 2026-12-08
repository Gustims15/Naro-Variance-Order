<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\Customer;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ImportController extends Controller
{
    public function index(): View
    {
        Gate::authorize(Permission::ImportOrders->value);

        $exportCustomers = Customer::query()
            ->select([
                'Id',
                'CustomerName',
                'IsActive',
            ])
            ->availableForReporting()
            ->orderBy('CustomerName')
            ->orderBy('Id')
            ->get();

        return view('imports.index', [
            'customers' => $exportCustomers->where('IsActive', true)->values(),
            'exportCustomers' => $exportCustomers,
        ]);
    }
}
