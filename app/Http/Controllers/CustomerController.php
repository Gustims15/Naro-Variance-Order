<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\Customer;
use App\Support\Customers\CustomerManagement;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CustomerController extends Controller
{
    public function __construct(
        private readonly CustomerManagement $management,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize(Permission::ManageCustomers->value);

        $filters = $request->validate([
            'search' => [
                'nullable',
                'string',
                'max:150',
            ],
            'status' => [
                'nullable',
                'string',
                Rule::in(['active', 'inactive']),
            ],
        ]);

        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? '';

        $query = Customer::query()
            ->notDeleted()
            ->select([
                'Id',
                'CustomerName',
                'IsActive',
            ]);

        if ($search !== '') {
            $escapedSearch = str_replace(
                ['[', '%', '_'],
                ['[[]', '[%]', '[_]'],
                $search
            );

            $query->where(
                'CustomerName',
                'like',
                '%'.$escapedSearch.'%'
            );
        }

        if ($status !== '') {
            $query->where(
                'IsActive',
                $status === 'active'
            );
        }

        $customers = $query
            ->orderBy('CustomerName')
            ->orderBy('Id')
            ->paginate(15)
            ->withQueryString();

        return view('customers.index', [
            'customers' => $customers,
            'search' => $search,
            'status' => $status,
            'listQuery' => array_filter(['search' => $search, 'status' => $status])
                + ($customers->currentPage() > 1 ? ['page' => $customers->currentPage()] : []),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(Permission::ManageCustomers->value);

        $validated = $this->validateCustomer(
            $request,
            'createCustomer'
        );

        try {
            $this->management->create(
                $request->user(),
                $validated['name'],
                $validated['status'] === 'active',
            );
        } catch (ValidationException $exception) {
            throw $exception->errorBag('createCustomer');
        }

        return redirect()
            ->route('customers.index')
            ->with('status', 'Customer berhasil ditambahkan.');
    }

    public function update(
        Request $request,
        Customer $customer,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCustomers->value);

        $request->merge([
            '_customer_id' => $customer->getKey(),
        ]);

        $validated = $this->validateCustomer(
            $request,
            'editCustomer',
            $customer,
        );

        try {
            $this->management->update(
                $request->user(),
                $customer,
                $validated['name'],
                $validated['status'] === 'active',
            );
        } catch (ValidationException $exception) {
            throw $exception->errorBag('editCustomer');
        }

        return $this->returnToList($request)
            ->with('status', 'Customer berhasil diperbarui.');
    }

    public function setStatus(
        Request $request,
        Customer $customer,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCustomers->value);

        $validated = $request->validateWithBag(
            'customerStatus',
            [
                'status' => [
                    'required',
                    'string',
                    Rule::in(['active', 'inactive']),
                ],
            ],
            [
                'status.required' => 'Status Customer wajib dipilih.',
                'status.string' => 'Status Customer tidak valid.',
                'status.in' => 'Status Customer tidak valid.',
            ]
        );

        try {
            $this->management->setStatus(
                $request->user(),
                $customer,
                $validated['status'] === 'active',
            );
        } catch (ValidationException $exception) {
            throw $exception->errorBag('customerStatus');
        }

        return $this->returnToList($request)
            ->with('status', 'Status Customer berhasil diperbarui.');
    }

    public function destroy(Request $request, Customer $customer): RedirectResponse
    {
        Gate::authorize(Permission::DeleteCustomers->value);

        $this->management->delete($request->user(), $customer);

        return $this->returnToList($request)->with('status', 'Customer berhasil dihapus.');
    }

    private function returnToList(Request $request): RedirectResponse
    {
        $query = array_intersect_key($request->query(), array_flip(['search', 'status', 'page']));

        return redirect()->route('customers.index', array_filter($query, is_string(...)));
    }

    private function validateCustomer(
        Request $request,
        string $errorBag,
        ?Customer $customer = null,
    ): array {
        if (is_string($request->input('name'))) {
            $request->merge([
                'name' => trim($request->input('name')),
            ]);
        }

        $uniqueName = Rule::unique(
            Customer::class,
            'CustomerName'
        );

        if ($customer !== null) {
            $uniqueName->ignore(
                $customer->getKey(),
                'Id'
            );
        }

        return $request->validateWithBag(
            $errorBag,
            [
                'name' => [
                    'bail',
                    'required',
                    'string',
                    function (
                        string $attribute,
                        mixed $value,
                        Closure $fail,
                    ): void {
                        if (
                            strlen($value) > 150
                            || str_contains($value, "\0")
                            || preg_match('//u', $value) !== 1
                        ) {
                            $fail(
                                'Nama Customer harus berupa teks UTF-8 yang valid dan maksimal 150 byte.'
                            );
                        }
                    },
                    $uniqueName,
                ],
                'status' => [
                    'required',
                    'string',
                    Rule::in(['active', 'inactive']),
                ],
            ],
            [
                'name.required' => 'Nama Customer wajib diisi.',
                'name.string' => 'Nama Customer harus berupa teks.',
                'name.unique' => 'Nama Customer sudah terdaftar.',
                'status.required' => 'Status Customer wajib dipilih.',
                'status.string' => 'Status Customer tidak valid.',
                'status.in' => 'Status Customer tidak valid.',
            ]
        );
    }
}
