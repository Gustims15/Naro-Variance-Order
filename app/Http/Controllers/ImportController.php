<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\CarMaker;
use App\Models\ImportBatch;
use App\Models\SnapshotPeriod;
use App\Models\SnapshotWorksheet;
use App\Support\Imports\OrderImport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\File\UploadedFile as SymfonyUploadedFile;

class ImportController extends Controller
{
    public function index(Request $request, OrderImport $imports): View
    {
        Gate::authorize(Permission::ImportOrders->value);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'customer_id' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'status' => ['nullable', Rule::in(array_keys(ImportBatch::statusFilterOptions()))],
            'date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1753-01-02', 'before:9999-12-31'],
            'batch' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'validation' => ['nullable', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:2147483647'],
        ]);

        $filterParams = collect($filters)
            ->only(['search', 'customer_id', 'status', 'date'])
            ->map(static fn (mixed $value): mixed => is_string($value) ? trim($value) : $value)
            ->filter(static fn (mixed $value): bool => $value !== null && $value !== '')
            ->all();
        $historyQueryParams = $filterParams + (isset($filters['page']) ? ['page' => (int) $filters['page']] : []);

        $exportCarMakers = CarMaker::query()->select(['Id', 'CarMakerName', 'IsActive'])->availableForReporting()
            ->orderBy('CarMakerName')->orderBy('Id')->get();
        $carmakers = $exportCarMakers->where('IsActive', true)->values();
        $historyCarMakers = collect();
        $history = null;
        if (Gate::allows(Permission::ViewImportHistory->value)) {
            $historyQuery = ImportBatch::query()
                ->visibleInHistory()
                ->where('UserId', $request->user()->Id);
            $historyCarMakers = CarMaker::query()
                ->select(['Id', 'CarMakerName', 'IsActive'])
                ->where(fn (Builder $query): Builder => $query
                    ->where('IsActive', true)
                    ->orWhereIn('Id', (clone $historyQuery)->whereNotNull('CarMakerId')->select('CarMakerId')))
                ->orderBy('CarMakerName')->orderBy('Id')->get();

            if (isset($filterParams['search'])) {
                $pattern = '%'.strtr($filterParams['search'], ['!' => '!!', '%' => '!%', '_' => '!_', '[' => '![']).'%';
                $historyQuery->whereRaw("[OriginalFileName] LIKE ? ESCAPE '!'", [$pattern]);
            }
            if (isset($filterParams['customer_id'])) {
                $historyQuery->where('CarMakerId', (int) $filterParams['customer_id']);
            }
            if (isset($filterParams['date'])) {
                $historyQuery->where('SnapshotDate', $filterParams['date']);
            }
            if (isset($filterParams['status'])) {
                match ($filterParams['status']) {
                    'PROCESSING' => $historyQuery->whereIn('Status', ['QUEUED', 'PENDING', 'PROCESSING', 'COMMITTING']),
                    'READY' => $historyQuery->where('Status', 'READY')->where('TotalErrors', 0),
                    default => $historyQuery->where('Status', $filterParams['status']),
                };
            }

            $history = $historyQuery->with('carmaker:Id,CarMakerName')->orderByDesc('Id')->paginate(10)->appends($filterParams);
        }

        $batch = isset($filters['batch'])
            ? $this->owned($request, (int) $filters['batch'])
            : null;
        $validations = $batch?->validations()->orderData();
        $groups = $validations === null ? collect() : (clone $validations)
            ->select('Severity', 'ValidationCode')->selectRaw('COUNT(*) AS issue_count')
            ->groupBy('Severity', 'ValidationCode')->orderBy('Severity')->orderBy('ValidationCode')->get();
        $totals = $groups->groupBy('Severity')->map(fn ($group): int => (int) $group->sum('issue_count'));
        $issues = $request->boolean('validation') && $groups->isNotEmpty()
            ? $validations->orderBy('Severity')->orderBy('ValidationCode')->orderBy('Id')
                ->paginate(10, ['*'], 'issues')->appends($historyQueryParams + ['batch' => $batch->Id, 'validation' => 1])
            : null;
        $preview = $batch !== null && ($batch->Status === 'READY' || $batch->TotalErrors > 0)
            && $batch->ExpiredAt !== null && ! $batch->ExpiredAt->isPast()
            ? $imports->findStaged($batch)
            : null;
        $periodCount = $preview['counts']['Periods'] ?? null;
        if ($periodCount === null && $batch !== null) {
            $versionId = $batch->snapshotVersion()->value('Id');
            if ($versionId !== null) {
                $periodCount = SnapshotPeriod::query()
                    ->whereIn('SnapshotWorksheetId', SnapshotWorksheet::query()->where('SnapshotVersionId', $versionId)->select('Id'))
                    ->distinct()
                    ->count('SrIssueDate');
            }
        }

        $reviewOpen = $batch !== null && ((int) session('import_confirmed_batch') !== $batch->Id || $request->session()->has('errors'));
        $uploadLimit = min(8 * 1024 * 1024, SymfonyUploadedFile::getMaxFilesize());
        $statusOptions = ImportBatch::statusFilterOptions();

        return view('imports.index', compact(
            'carmakers',
            'exportCarMakers',
            'historyCarMakers',
            'history',
            'batch',
            'preview',
            'periodCount',
            'issues',
            'groups',
            'totals',
            'reviewOpen',
            'uploadLimit',
            'statusOptions',
            'filterParams',
            'historyQueryParams',
        ));
    }

    public function store(Request $request, OrderImport $imports): RedirectResponse
    {
        Gate::authorize(Permission::ImportOrders->value);
        $input = $request->validate([
            'customer_id' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'snapshot_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:'.now('Asia/Jakarta')->toDateString()],
            'file' => ['required', File::types(['xlsx', 'xls', 'xlsm'])->max(8192), 'extensions:xlsx,xls,xlsm'],
        ], [
            'customer_id.required' => 'Pilih CarMaker terlebih dahulu.',
            'snapshot_date.required' => 'Isi Tanggal Data Input terlebih dahulu.',
            'snapshot_date.before_or_equal' => 'Tanggal Data Input tidak boleh melebihi hari ini.',
            'file.required' => 'Pilih file Excel terlebih dahulu.',
            'file.mimes' => 'Format file tidak didukung. Gunakan file .xlsx, .xls, atau .xlsm.',
            'file.extensions' => 'Ekstensi file harus .xlsx, .xls, atau .xlsm.',
            'file.max' => 'Ukuran file melebihi batas maksimal 8 MiB.',
        ]);
        $batch = $imports->stage(
            $request->user(),
            (int) $input['customer_id'],
            $input['snapshot_date'],
            $input['file'],
        );

        return redirect()->route('imports.index', ['batch' => $batch->Id]);
    }

    public function confirm(Request $request, int $batch, OrderImport $imports): RedirectResponse
    {
        Gate::authorize(Permission::ImportOrders->value);
        $input = $request->validate([
            'actual_date' => ['required', 'date_format:Y-m-d'],
            'acknowledge' => ['sometimes', 'accepted'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $this->owned($request, $batch);
        $operation = $imports->confirm($request->user(), $batch, $input['actual_date'], isset($input['acknowledge']), $input['reason'] ?? null);

        $message = $operation->Status === 'COMPLETED'
            ? 'Data order berhasil disimpan.'
            : 'Impor data order masuk ke antrean pemrosesan.';

        return redirect()->route('imports.index', ['batch' => $operation->Id])
            ->with('status', $message)
            ->with('import_confirmed_batch', $operation->Id);
    }

    public function destroy(Request $request, int $batch, OrderImport $imports): RedirectResponse
    {
        Gate::authorize(Permission::ImportOrders->value);
        $this->validateBatchId($batch);
        $deleted = $imports->delete($request->user(), $batch);

        $message = $deleted->Status === 'CANCELLED'
            ? 'Draft impor berhasil dihapus.'
            : 'Data impor berhasil dihapus.';

        return redirect()->route('imports.index', $this->preservedHistoryQuery($request))
            ->with('status', $message);
    }

    public function status(Request $request, int $batch): JsonResponse
    {
        Gate::authorize(Permission::ImportOrders->value);
        $this->validateBatchId($batch);
        $operation = ImportBatch::query()
            ->select(['Id', 'UserId', 'Status', 'IsDeleted', 'ExpiredAt'])
            ->where('UserId', $request->user()->Id)
            ->findOrFail($batch);

        return response()->json([
            'status' => $operation->IsDeleted ? 'deleted' : $operation->statusKey(),
            'label' => $operation->IsDeleted ? 'Dihapus' : $operation->statusLabel(),
        ])->header('Cache-Control', 'no-store');
    }

    private function owned(Request $request, int $batch): ImportBatch
    {
        $this->validateBatchId($batch);

        return ImportBatch::query()->where('UserId', $request->user()->Id)->findOrFail($batch);
    }

    private function validateBatchId(int $batch): void
    {
        abort_unless($batch > 0 && $batch <= 2147483647, 404);
    }

    /** @return array<string, mixed> */
    private function preservedHistoryQuery(Request $request): array
    {
        $query = [];
        $search = $request->input('search');
        if (is_string($search) && trim($search) !== '' && strlen($search) <= 255) {
            $query['search'] = trim($search);
        }
        $carmakerId = $request->input('customer_id');
        if (is_scalar($carmakerId) && ctype_digit((string) $carmakerId) && (int) $carmakerId >= 1) {
            $query['customer_id'] = (int) $carmakerId;
        }
        $status = $request->input('status');
        if (is_string($status) && array_key_exists($status, ImportBatch::statusFilterOptions())) {
            $query['status'] = $status;
        }
        $date = $request->input('date');
        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1) {
            $query['date'] = $date;
        }
        $page = $request->input('page');
        if (is_scalar($page) && ctype_digit((string) $page) && (int) $page > 1) {
            $query['page'] = (int) $page;
        }

        return $query;
    }
}
