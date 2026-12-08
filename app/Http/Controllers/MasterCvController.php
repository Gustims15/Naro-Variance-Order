<?php

namespace App\Http\Controllers;

use App\Enums\CvOperation;
use App\Enums\Permission;
use App\Models\CvMapping;
use App\Models\CvVersion;
use App\Models\MasterCv;
use App\Models\User;
use App\Support\Cv\CvChangeSet;
use App\Support\Cv\CvPreview;
use App\Support\Cv\CvPreviewChanged;
use App\Support\Cv\CvWorkbookLayout;
use App\Support\Cv\CvWorkbookReader;
use App\Support\Cv\CvWorkflowStage;
use App\Support\Cv\MasterCvManagement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class MasterCvController extends Controller
{
    public function __construct(
        private readonly MasterCvManagement $management,
        private readonly CvWorkbookReader $reader,
        private readonly CvWorkbookLayout $layout,
        private readonly CvWorkflowStage $staging,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize(Permission::ViewMasterCv->value);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
        ]);
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'active';
        $available = $this->readEnabled();
        $canManage = $this->writesEnabled() && $request->user()->can(Permission::ManageMasterCv->value);
        $canImport = $this->writesEnabled() && $request->user()->can(Permission::ImportCv->value);
        $uploadLimit = min(8 * 1024 * 1024, UploadedFile::getMaxFilesize());

        $mappings = new LengthAwarePaginator([], 0, 15);
        $totals = null;
        if ($available) {
            $query = $this->currentMappings($status);
            if ($search !== '') {
                $pattern = '%'.strtr($search, ['[' => '[[]', '%' => '[%]', '_' => '[_]']).'%';
                $query->where(fn (Builder $match): Builder => $match
                    ->where('dbo.CvMappings.ProductNo', 'like', $pattern)
                    ->orWhereHas('masterCv', fn (Builder $cv): Builder => $cv->where('CvCode', 'like', $pattern)));
            }
            $mappings = $query->orderBy('dbo.CvMappings.ProductNo')->paginate(15)->withQueryString();
            $totals = [
                'active' => CvMapping::query()->whereNull('ToVersionId')->count(),
                'codes' => MasterCv::query()->count(),
            ];
        }

        return view('master-cv.index', compact('mappings', 'totals', 'search', 'status', 'available', 'canManage', 'canImport', 'uploadLimit'));
    }

    public function history(Request $request, string $mapping): View
    {
        Gate::authorize(Permission::ViewMasterCv->value);
        abort_unless($this->readEnabled(), 404);
        $product = CvMapping::query()->findOrFail($mapping)->ProductNo;
        $history = $this->management->historyPage($request->user(), $product);

        return view('master-cv.history', compact('product', 'history'));
    }

    public function versions(): View
    {
        Gate::authorize(Permission::ViewMasterCv->value);
        abort_unless($this->readEnabled(), 404);
        $versions = CvVersion::query()->orderByDesc('VersionNumber')->paginate(15);

        return view('master-cv.versions', compact('versions'));
    }

    public function manual(Request $request): RedirectResponse
    {
        Gate::authorize(Permission::ManageMasterCv->value);
        abort_unless($this->writesEnabled(), 404);
        $input = $request->validateWithBag('manualCv', [
            'operation' => ['required', Rule::in(['create', 'update', 'reactivate', 'CORRECTION', 'DEACTIVATION'])],
            'product_no' => ['required_if:operation,create', 'nullable', 'string', 'max:512'],
            'mapping_id' => ['required_unless:operation,create', 'nullable', 'integer', 'min:1', 'max:2147483647'],
            'cv' => ['required_unless:operation,DEACTIVATION', 'nullable', 'string', 'max:256'],
            'reason' => ['required_if:operation,CORRECTION,DEACTIVATION', 'nullable', 'string', 'max:500'],
        ]);

        $operation = CvOperation::from($input['operation']);
        $product = $operation === CvOperation::Create
            ? $input['product_no']
            : CvMapping::query()->findOrFail($input['mapping_id'])->ProductNo;
        try {
            $changeSet = CvChangeSet::manual(
                $operation,
                $product,
                $operation === CvOperation::Deactivation ? null : $input['cv'],
                $input['reason'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['cv' => $exception->getMessage()])->errorBag('manualCv');
        }

        $actor = $request->user();
        $preview = $this->management->preview($actor, $changeSet);
        $id = $this->staging->create((int) $actor->Id, ['kind' => 'manual'] + $this->prepared($changeSet, $preview));

        return redirect()->route('master-cv.draft', $id);
    }

    public function upload(Request $request): RedirectResponse
    {
        Gate::authorize(Permission::ImportCv->value);
        abort_unless($this->writesEnabled(), 404);
        $input = $request->validateWithBag('importCv', [
            'file' => ['required', File::types(['xlsx', 'xls'])->max(8192), 'extensions:xlsx,xls'],
        ]);
        $file = $input['file'];
        $filename = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        if ($filename === '' || strlen($filename) > 255 || ! mb_check_encoding($filename, 'UTF-8')
            || preg_match('/\p{Cc}/u', $filename) !== 0) {
            throw ValidationException::withMessages(['file' => 'Nama file tidak valid.'])->errorBag('importCv');
        }

        try {
            $layout = $this->layout->identify($file->getPathname());
        } catch (ValidationException $exception) {
            throw $exception->errorBag('importCv');
        }

        $actor = $request->user();
        $this->staging->prune();
        $id = $this->staging->create((int) $actor->Id, [
            'kind' => 'import', 'step' => 'layout', 'filename' => $filename, 'layout' => $layout,
        ], $file);

        if (count($layout['candidates']) === 1) {
            $this->staging->access($id, (int) $actor->Id, function (array &$state) use ($id, $actor, $layout): void {
                $this->prepareWorkbook($state, $id, $actor, $layout['candidates'][0]);
            });
        }

        return redirect()->route('master-cv.draft', $id);
    }

    public function selectLayout(Request $request, string $draft): RedirectResponse
    {
        Gate::authorize(Permission::ImportCv->value);
        abort_unless($this->writesEnabled(), 404);
        $input = $request->validate([
            'worksheet' => ['required', 'string', 'max:31'],
            'header_row' => ['required', 'integer', 'min:1', 'max:1048575'],
            'product_column' => ['required', 'regex:/^[a-z]{1,3}$/i'],
            'cv_column' => ['required', 'regex:/^[a-z]{1,3}$/i'],
        ]);
        $actor = $request->user();
        $this->staging->access($draft, (int) $actor->Id, function (array &$state) use ($actor, $draft, $input): void {
            abort_unless($state['step'] === 'layout' && $state['kind'] === 'import', 409);
            if (! in_array($input['worksheet'], $state['layout']['sheets'], true)) {
                throw ValidationException::withMessages(['worksheet' => 'Worksheet tidak tersedia dalam workbook.']);
            }
            $this->prepareWorkbook($state, $draft, $actor, $input);
        });

        return redirect()->route('master-cv.draft', $draft);
    }

    public function draft(Request $request, string $draft): View
    {
        Gate::authorize(Permission::ViewMasterCv->value);
        abort_unless($this->writesEnabled(), 404);
        $state = $this->staging->access($draft, (int) $request->user()->Id, function (array $state): array {
            $this->authorizeStage($state);
            unset($state['input']);

            return $state;
        });

        return view('master-cv.draft', compact('draft', 'state'));
    }

    public function commit(Request $request, string $draft): RedirectResponse
    {
        Gate::authorize(Permission::ViewMasterCv->value);
        abort_unless($this->writesEnabled(), 404);
        $input = $request->validate([
            'confirmation' => ['required', 'regex:/^[0-9a-f]{64}$/'],
            'acknowledge' => ['sometimes', 'accepted'],
        ]);
        $actor = $request->user();

        return $this->staging->access($draft, (int) $actor->Id, function (array &$state) use ($draft, $actor, $input): RedirectResponse {
            $this->authorizeStage($state);
            if ($state['step'] === 'committed') {
                return redirect()->route('master-cv.draft', $draft);
            }

            abort_unless($state['step'] === 'preview', 409);
            if (! hash_equals($state['preview']['confirmation'], $input['confirmation'])) {
                return redirect()->route('master-cv.draft', $draft)->with('status', 'Preview berubah. Tinjau sebelum mengonfirmasi kembali.');
            }
            if ($state['preview']['error_count'] > 0) {
                throw ValidationException::withMessages(['confirmation' => 'Perbaiki kesalahan sebelum menyimpan.']);
            }
            if ($state['preview']['warning_count'] > 0 && ! isset($input['acknowledge'])) {
                throw ValidationException::withMessages(['acknowledge' => 'Konfirmasi warning diperlukan.']);
            }

            $changeSet = $this->restoreInput($state['input']);
            try {
                $version = $this->management->commit($actor, $changeSet, $input['confirmation']);
            } catch (CvPreviewChanged $stale) {
                $state['preview'] = $this->summarize($stale->preview);

                return redirect()->route('master-cv.draft', $draft)->with('status', 'Mapping berubah sejak preview. Tinjau dan konfirmasi ulang.');
            }

            $state['step'] = 'committed';
            $state['version'] = $version?->VersionNumber;
            unset($state['input']);

            return redirect()->route('master-cv.draft', $draft);
        });
    }

    /** @return Builder<CvMapping> */
    private function currentMappings(string $status): Builder
    {
        $query = CvMapping::query()->with('masterCv');
        if ($status === 'active') {
            return $query->whereNull('ToVersionId');
        }

        $query->select('dbo.CvMappings.*')
            ->join('dbo.CvVersions as from_version', 'from_version.Id', '=', 'dbo.CvMappings.FromVersionId')
            ->whereNotExists(function (QueryBuilder $newer): void {
                $newer->selectRaw('1')
                    ->from('dbo.CvMappings as candidate')
                    ->join('dbo.CvVersions as candidate_version', 'candidate_version.Id', '=', 'candidate.FromVersionId')
                    ->whereColumn('candidate.ProductNo', 'dbo.CvMappings.ProductNo')
                    ->whereColumn('candidate_version.VersionNumber', '>', 'from_version.VersionNumber');
            });

        return $status === 'inactive' ? $query->whereNotNull('dbo.CvMappings.ToVersionId') : $query;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array{worksheet: string, header_row: int|string, product_column: string, cv_column: string}  $layout
     */
    private function prepareWorkbook(array &$state, string $id, User $actor, array $layout): void
    {
        try {
            $input = $this->reader->read(
                $this->staging->workbook($id),
                $state['filename'],
                $layout['worksheet'],
                (int) $layout['header_row'],
                $layout['product_column'],
                $layout['cv_column'],
                maxDataRows: 25000,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['product_column' => $exception->getMessage()]);
        }

        $state = array_replace($state, $this->prepared($input, $this->management->preview($actor, $input)));
    }

    /** @return array<string, mixed> */
    private function prepared(CvChangeSet $input, CvPreview $preview): array
    {
        return [
            'step' => 'preview',
            'input' => ['operation' => $input->operation->value] + get_object_vars($input),
            'preview' => $this->summarize($preview),
        ];
    }

    /** @return array<string, mixed> */
    private function summarize(CvPreview $preview): array
    {
        return [
            'version' => $preview->versionNumber,
            'input_rows' => $preview->inputRows,
            'products' => $preview->inputProducts,
            'duplicates' => $preview->duplicates,
            'counts' => $preview->counts,
            'rows' => array_slice($preview->rows, 0, 50),
            'warnings' => array_slice($preview->warnings, 0, 50),
            'errors' => array_slice($preview->errors, 0, 50),
            'warning_count' => count($preview->warnings),
            'error_count' => count($preview->errors),
            'confirmation' => $preview->confirmation,
        ];
    }

    /** @param array<string, mixed> $input */
    private function restoreInput(array $input): CvChangeSet
    {
        $operation = CvOperation::from($input['operation']);

        return $operation === CvOperation::Import
            ? CvChangeSet::workbook($input['rows'], $input['inputRows'], $input['duplicates'], $input['warnings'], $input['errors'], $input['originalFileName'], $input['fileHash'])
            : CvChangeSet::manual($operation, $input['rows'][0]['productNo'], $input['rows'][0]['cvCode'], $input['reason']);
    }

    /** @param array<string, mixed> $state */
    private function authorizeStage(array $state): void
    {
        Gate::authorize(($state['kind'] === 'import' ? Permission::ImportCv : Permission::ManageMasterCv)->value);
    }

    private function readEnabled(): bool
    {
        return config('master-cv.read_enabled') === true;
    }

    private function writesEnabled(): bool
    {
        return $this->readEnabled() && config('master-cv.write_enabled') === true;
    }
}
