<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\CarMaker;
use App\Support\CarMakers\CarMakerManagement;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CarMakerController extends Controller
{
    public function __construct(
        private readonly CarMakerManagement $management,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize(Permission::ManageCarMakers->value);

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

        $query = CarMaker::query()
            ->notDeleted()
            ->select([
                'Id',
                'CarMakerName',
                'IsActive',
            ]);

        if ($search !== '') {
            $escapedSearch = str_replace(
                ['[', '%', '_'],
                ['[[]', '[%]', '[_]'],
                $search
            );

            $query->where(
                'CarMakerName',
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

        $carmakers = $query
            ->orderBy('CarMakerName')
            ->orderBy('Id')
            ->paginate(15)
            ->withQueryString();

        return view('carmakers.index', [
            'carmakers' => $carmakers,
            'search' => $search,
            'status' => $status,
            'listQuery' => array_filter(['search' => $search, 'status' => $status])
                + ($carmakers->currentPage() > 1 ? ['page' => $carmakers->currentPage()] : []),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(Permission::ManageCarMakers->value);

        $validated = $this->validateCarMaker(
            $request,
            'createCarMaker'
        );

        try {
            $this->management->create(
                $request->user(),
                $validated['name'],
                $validated['status'] === 'active',
            );
        } catch (ValidationException $exception) {
            throw $exception->errorBag('createCarMaker');
        }

        return redirect()
            ->route('carmakers.index')
            ->with('status', 'CarMaker berhasil ditambahkan.');
    }

    public function update(
        Request $request,
        CarMaker $carmaker,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCarMakers->value);

        $request->merge([
            '_customer_id' => $carmaker->getKey(),
        ]);

        $validated = $this->validateCarMaker(
            $request,
            'editCarMaker',
            $carmaker,
        );

        try {
            $this->management->update(
                $request->user(),
                $carmaker,
                $validated['name'],
                $validated['status'] === 'active',
            );
        } catch (ValidationException $exception) {
            throw $exception->errorBag('editCarMaker');
        }

        return $this->returnToList($request)
            ->with('status', 'CarMaker berhasil diperbarui.');
    }

    public function setStatus(
        Request $request,
        CarMaker $carmaker,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageCarMakers->value);

        $validated = $request->validateWithBag(
            'carmakerStatus',
            [
                'status' => [
                    'required',
                    'string',
                    Rule::in(['active', 'inactive']),
                ],
            ],
            [
                'status.required' => 'Status CarMaker wajib dipilih.',
                'status.string' => 'Status CarMaker tidak valid.',
                'status.in' => 'Status CarMaker tidak valid.',
            ]
        );

        try {
            $this->management->setStatus(
                $request->user(),
                $carmaker,
                $validated['status'] === 'active',
            );
        } catch (ValidationException $exception) {
            throw $exception->errorBag('carmakerStatus');
        }

        return $this->returnToList($request)
            ->with('status', 'Status CarMaker berhasil diperbarui.');
    }

    public function destroy(Request $request, CarMaker $carmaker): RedirectResponse
    {
        Gate::authorize(Permission::DeleteCarMakers->value);

        $this->management->delete($request->user(), $carmaker);

        return $this->returnToList($request)->with('status', 'CarMaker berhasil dihapus.');
    }

    private function returnToList(Request $request): RedirectResponse
    {
        $query = array_intersect_key($request->query(), array_flip(['search', 'status', 'page']));

        return redirect()->route('carmakers.index', array_filter($query, is_string(...)));
    }

    private function validateCarMaker(
        Request $request,
        string $errorBag,
        ?CarMaker $carmaker = null,
    ): array {
        if (is_string($request->input('name'))) {
            $request->merge([
                'name' => trim($request->input('name')),
            ]);
        }

        $uniqueName = Rule::unique(
            CarMaker::class,
            'CarMakerName'
        );

        if ($carmaker !== null) {
            $uniqueName->ignore(
                $carmaker->getKey(),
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
                                'Nama CarMaker harus berupa teks UTF-8 yang valid dan maksimal 150 byte.'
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
                'name.required' => 'Nama CarMaker wajib diisi.',
                'name.string' => 'Nama CarMaker harus berupa teks.',
                'name.unique' => 'Nama CarMaker sudah terdaftar.',
                'status.required' => 'Status CarMaker wajib dipilih.',
                'status.string' => 'Status CarMaker tidak valid.',
                'status.in' => 'Status CarMaker tidak valid.',
            ]
        );
    }
}
