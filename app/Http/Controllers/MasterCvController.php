<?php

namespace App\Http\Controllers;

use App\Enums\ActivityEvent;
use App\Enums\CvOperation;
use App\Enums\Permission;
use App\Models\CvMapping;
use App\Models\User;
use App\Support\Audit\AuditService;
use App\Support\Cv\CvChangeSet;
use App\Support\Cv\CvPreview;
use App\Support\Cv\CvPreviewChanged;
use App\Support\Cv\CvWorkbookLayout;
use App\Support\Cv\CvWorkbookReader;
use App\Support\Cv\CvWorkflowStage;
use App\Support\Cv\MasterCvManagement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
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
    private const int MAPPINGS_PER_PAGE = 10;

    public function __construct(
        private readonly MasterCvManagement $management,
        private readonly CvWorkbookReader $reader,
        private readonly CvWorkbookLayout $layout,
        private readonly CvWorkflowStage $staging,
        private readonly AuditService $audit,
    ) {}

    public function index(Request $request): View|JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::ViewMasterCv->value);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
        ], [
            'search.string' => 'Masukkan kata pencarian dalam bentuk teks.',
            'search.max' => 'Batasi kata pencarian hingga 100 karakter.',
            'status.in' => 'Pilih status Aktif, Nonaktif, atau Semua.',
        ]);
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'active';
        $available = $this->readEnabled();
        $canManage = $this->writesEnabled() && $request->user()->can(Permission::ManageMasterCv->value);
        $canImport = $this->writesEnabled() && $request->user()->can(Permission::ImportCv->value);
        $uploadLimit = min(8 * 1024 * 1024, UploadedFile::getMaxFilesize());

        $mappings = null;
        $pageUrl = null;
        if ($available) {
            $query = $this->currentMappings($status);
            if ($search !== '') {
                $pattern = '%'.strtr($search, ['[' => '[[]', '%' => '[%]', '_' => '[_]']).'%';
                $query->where(fn (Builder $match): Builder => $match
                    ->where('dbo.CvMappings.ProductNo', 'like', $pattern)
                    ->orWhereHas('masterCv', fn (Builder $cv): Builder => $cv->where('CvCode', 'like', $pattern)));
            }
            $total = $query->toBase()->getCountForPagination();
            $requestedPage = LengthAwarePaginator::resolveCurrentPage();
            $lastPage = max(1, (int) ceil($total / self::MAPPINGS_PER_PAGE));
            $page = min($requestedPage, $lastPage);
            $mappings = $query->orderBy('dbo.CvMappings.ProductNo')
                ->paginate(self::MAPPINGS_PER_PAGE, page: $page, total: $total)
                ->appends($request->only(['search', 'status']));
            if ($page !== $requestedPage) {
                $pageUrl = $mappings->url($page);
            }
        }

        $data = compact('mappings', 'search', 'status', 'available', 'canManage', 'canImport', 'uploadLimit');
        if ($request->expectsJson()) {
            return response()->json([
                'html' => view('master-cv.listing', $data)->render(),
                'page_url' => $pageUrl,
            ])->header('Cache-Control', 'no-store');
        }
        if ($pageUrl !== null) {
            return redirect()->to($pageUrl);
        }

        return view('master-cv.index', $data);
    }

    public function manual(Request $request): JsonResponse
    {
        Gate::authorize(Permission::ManageMasterCv->value);
        abort_unless($this->writesEnabled(), 404);
        $input = $request->validate([
            'operation' => ['required', Rule::in(['create', 'update', 'reactivate', 'DEACTIVATION', 'delete'])],
            'product_no' => ['required_if:operation,create,update', 'nullable', 'string', 'max:512'],
            'mapping_id' => ['required_unless:operation,create', 'nullable', 'integer', 'min:1', 'max:2147483647'],
            'cv' => ['required_if:operation,create,update,reactivate', 'nullable', 'string', 'max:256'],
        ], [
            'operation.required' => 'Pilih tindakan untuk mapping CV.',
            'operation.in' => 'Pilih tindakan yang tersedia untuk mapping CV.',
            'product_no.required_if' => 'Isi Product No.',
            'product_no.string' => 'Masukkan Product No dalam bentuk teks.',
            'product_no.max' => 'Perpendek Product No hingga 512 karakter sebelum validasi identifier.',
            'mapping_id.required_unless' => 'Pilih mapping CV yang ingin diubah.',
            'mapping_id.integer' => 'Pilih ulang mapping CV dari daftar.',
            'mapping_id.min' => 'Pilih ulang mapping CV dari daftar.',
            'mapping_id.max' => 'Pilih ulang mapping CV dari daftar.',
            'cv.required_if' => 'Isi kode CV untuk tindakan ini.',
            'cv.string' => 'Masukkan kode CV dalam bentuk teks.',
            'cv.max' => 'Perpendek kode CV hingga 256 karakter sebelum validasi identifier.',
        ]);

        $operation = CvOperation::from($input['operation']);
        $product = $operation === CvOperation::Create
            ? $input['product_no']
            : CvMapping::query()->findOrFail($input['mapping_id'])->ProductNo;
        try {
            $changeSet = match ($operation) {
                CvOperation::Update => CvChangeSet::edit((int) $input['mapping_id'], $product, $input['product_no'], $input['cv']),
                CvOperation::Deactivation => CvChangeSet::manual(
                    $operation,
                    $product,
                    null,
                    reason: 'Penonaktifan mapping melalui Master CV.',
                    expectedMappingId: (int) $input['mapping_id'],
                ),
                CvOperation::Delete => CvChangeSet::manual($operation, $product, null, expectedMappingId: (int) $input['mapping_id']),
                CvOperation::Reactivate => CvChangeSet::manual($operation, $product, $input['cv'], expectedMappingId: (int) $input['mapping_id']),
                default => CvChangeSet::manual($operation, $product, $input['cv']),
            };
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['cv' => $exception->getMessage()]);
        }

        $actor = $request->user();
        $preview = $this->management->preview($actor, $changeSet);
        $state = ['kind' => 'manual'] + $this->prepared($changeSet, $preview);
        $id = $this->staging->create((int) $actor->Id, $state);

        return $this->reviewResponse($id, $state);
    }

    public function upload(Request $request): JsonResponse
    {
        Gate::authorize(Permission::ImportCv->value);
        abort_unless($this->writesEnabled(), 404);
        try {
            return $this->stageUpload($request);
        } catch (ValidationException|QueryException $exception) {
            $this->audit->record(ActivityEvent::CvImportFailed, $request->user());

            throw $exception;
        }
    }

    private function stageUpload(Request $request): JsonResponse
    {
        $input = $request->validate([
            'file' => ['required', File::types(['xlsx', 'xls'])->max(8192), 'extensions:xlsx,xls'],
        ], [
            'file.required' => 'Pilih file Excel yang akan diimpor.',
            'file.file' => 'Pilih file Excel yang dapat dibuka, lalu unggah ulang.',
            'file.uploaded' => 'File gagal diunggah. Periksa batas ukuran unggahan lalu coba lagi.',
            'file.mimes' => 'Simpan file dalam format XLSX atau XLS lalu unggah ulang.',
            'file.extensions' => 'Pilih file dengan ekstensi .xlsx atau .xls.',
            'file.max' => 'Pilih file Excel dengan ukuran paling besar 8 MiB.',
        ]);
        $file = $input['file'];
        $filename = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        if ($filename === '' || strlen($filename) > 255 || ! mb_check_encoding($filename, 'UTF-8')
            || preg_match('/\p{Cc}/u', $filename) !== 0) {
            throw ValidationException::withMessages(['file' => 'Nama file tidak valid. Gunakan nama yang lebih pendek tanpa karakter kontrol lalu unggah ulang.']);
        }

        $layout = $this->layout->identify($file->getPathname());

        $actor = $request->user();
        $this->staging->prune();
        $state = [
            'kind' => 'import', 'step' => 'layout', 'filename' => $filename, 'layout' => $layout,
        ];
        $id = $this->staging->create((int) $actor->Id, $state, $file);

        if (count($layout['candidates']) === 1) {
            $state = $this->staging->access($id, (int) $actor->Id, function (array &$state) use ($id, $actor, $layout): array {
                $this->prepareWorkbook($state, $id, $actor, $layout['candidates'][0]);

                return $state;
            });
        }

        return $this->reviewResponse($id, $state);
    }

    public function selectLayout(Request $request, string $draft): JsonResponse
    {
        Gate::authorize(Permission::ImportCv->value);
        abort_unless($this->writesEnabled(), 404);
        $input = $request->validate([
            'worksheet' => ['required', 'string', 'max:31'],
            'header_row' => ['required', 'integer', 'min:1', 'max:1048575'],
            'product_column' => ['required', 'regex:/^[a-z]{1,3}$/i'],
            'cv_column' => ['required', 'regex:/^[a-z]{1,3}$/i'],
        ], [
            'worksheet.required' => 'Pilih worksheet yang berisi data mapping CV.',
            'worksheet.string' => 'Pilih worksheet dari daftar yang tersedia.',
            'worksheet.max' => 'Pilih worksheet dari daftar yang tersedia.',
            'header_row.required' => 'Isi nomor baris judul kolom.',
            'header_row.integer' => 'Isi nomor baris judul dengan angka bulat.',
            'header_row.min' => 'Isi nomor baris judul antara 1 dan 1048575.',
            'header_row.max' => 'Isi nomor baris judul antara 1 dan 1048575.',
            'product_column.required' => 'Isi huruf kolom Product No.',
            'product_column.regex' => 'Isi kolom Product No dengan huruf Excel seperti A atau AB.',
            'cv_column.required' => 'Isi huruf kolom CV.',
            'cv_column.regex' => 'Isi kolom CV dengan huruf Excel seperti B atau AC.',
        ]);
        $actor = $request->user();
        $state = $this->staging->access($draft, (int) $actor->Id, function (array &$state) use ($actor, $draft, $input): array {
            abort_unless($state['kind'] === 'import', 409);
            if ($state['step'] !== 'layout') {
                return $state;
            }
            if (! in_array($input['worksheet'], $state['layout']['sheets'], true)) {
                throw ValidationException::withMessages(['worksheet' => 'Worksheet tidak ditemukan. Pilih worksheet yang tersedia di file Excel.']);
            }
            try {
                $this->prepareWorkbook($state, $draft, $actor, $input);
            } catch (ValidationException|QueryException $exception) {
                $this->audit->record(ActivityEvent::CvImportFailed, $actor);

                throw $exception;
            }

            return $state;
        });

        return $this->reviewResponse($draft, $state);
    }

    public function draft(Request $request, string $draft): JsonResponse
    {
        Gate::authorize(Permission::ViewMasterCv->value);
        abort_unless($this->writesEnabled(), 404);
        $state = $this->staging->access($draft, (int) $request->user()->Id, function (array $state): array {
            $this->authorizeStage($state);

            return $state;
        });

        return $this->reviewResponse($draft, $state);
    }

    public function commit(Request $request, string $draft): JsonResponse
    {
        Gate::authorize(Permission::ViewMasterCv->value);
        abort_unless($this->writesEnabled(), 404);
        $input = $request->validate([
            'confirmation' => ['required', 'regex:/^[0-9a-f]{64}$/'],
            'acknowledge' => ['sometimes', 'accepted'],
        ], [
            'confirmation.required' => 'Buka kembali pratinjau lalu konfirmasi perubahan.',
            'confirmation.regex' => 'Konfirmasi tidak valid. Buka kembali pratinjau lalu konfirmasi perubahan.',
            'acknowledge.accepted' => 'Centang kotak setelah meninjau peringatan untuk melanjutkan.',
        ]);
        $actor = $request->user();

        return $this->staging->access($draft, (int) $actor->Id, function (array &$state) use ($draft, $actor, $input): JsonResponse {
            $this->authorizeStage($state);
            if ($state['step'] === 'committed') {
                return $this->reviewResponse($draft, $state);
            }

            abort_unless($state['step'] === 'preview', 409);
            if (! hash_equals($state['preview']['confirmation'], $input['confirmation'])) {
                return $this->reviewResponse($draft, $state, 'Pratinjau berubah. Tinjau data dan konfirmasi kembali.');
            }
            if ($state['preview']['error_count'] > 0) {
                throw ValidationException::withMessages(['confirmation' => 'Perbaiki semua kesalahan pada pratinjau sebelum menyimpan perubahan.']);
            }
            if ($state['preview']['warning_count'] > 0 && ! isset($input['acknowledge'])) {
                throw ValidationException::withMessages(['acknowledge' => 'Tinjau peringatan lalu centang kotak konfirmasi untuk melanjutkan.']);
            }

            $changeSet = $this->restoreInput($state['input']);
            try {
                $version = $this->management->commit($actor, $changeSet, $input['confirmation'], importDraft: $state['kind'] === 'import' ? $draft : null);
            } catch (CvPreviewChanged $stale) {
                $state['preview'] = $this->summarize($stale->preview);

                if ($state['kind'] === 'import' && $stale->preview->errors !== []) {
                    $this->audit->record(ActivityEvent::CvImportFailed, $actor);
                }

                return $this->reviewResponse($draft, $state, 'Mapping berubah sejak ditinjau. Periksa hasil terbaru dan konfirmasi kembali.');
            } catch (ValidationException|QueryException $exception) {
                if ($state['kind'] === 'import') {
                    $this->audit->record(ActivityEvent::CvImportFailed, $actor);
                }

                throw $exception;
            }

            $state['step'] = 'committed';
            $state['version'] = $version?->VersionNumber;
            unset($state['input']);

            return $this->reviewResponse($draft, $state);
        });
    }

    /** @param array<string, mixed> $state */
    private function reviewResponse(string $draft, array $state, ?string $notice = null): JsonResponse
    {
        $body = ['draft' => $draft, 'step' => $state['step'], 'kind' => $state['kind']];
        if ($state['step'] === 'committed') {
            $body['message'] = $state['version'] === null ? 'Mapping sudah sesuai.' : 'Data Master CV berhasil disimpan.';
        } else {
            $view = $state['kind'] === 'import' ? 'master-cv.import-review' : 'master-cv.manual-review';
            $body['html'] = view($view, compact('draft', 'state', 'notice'))->render();
        }

        return response()->json($body, $notice === null ? 200 : 409)->header('Cache-Control', 'no-store');
    }

    /** @return Builder<CvMapping> */
    private function currentMappings(string $status): Builder
    {
        $query = CvMapping::query()->with('masterCv');
        if ($status === 'active') {
            return $query->whereNull('ToVersionId');
        }

        return $status === 'inactive'
            ? $query->explicitlyInactive()
            : $query->where(fn (Builder $visible): Builder => $visible->whereNull('ToVersionId')
                ->orWhere(fn (Builder $inactive): Builder => $inactive->explicitlyInactive()));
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

        $preview = $this->management->preview($actor, $input);
        if ($preview->errors !== []) {
            $this->audit->record(ActivityEvent::CvImportFailed, $actor);
        }

        $state = array_replace($state, $this->prepared($input, $preview));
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
            'input_rows' => $preview->inputRows,
            'products' => $preview->inputProducts,
            'duplicates' => $preview->duplicates,
            'counts' => $preview->counts,
            ...($preview->previousCv === null ? [] : ['previous_cv' => $preview->previousCv]),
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
        if ($operation === CvOperation::ProductCorrection) {
            return CvChangeSet::correctProduct($input['expectedMappingId'], $input['rows'][0]['productNo'], $input['rows'][1]['productNo'], $input['rows'][1]['cvCode'], $input['reason']);
        }

        return $operation === CvOperation::Import
            ? CvChangeSet::workbook($input['rows'], $input['inputRows'], $input['duplicates'], $input['warnings'], $input['errors'], $input['originalFileName'], $input['fileHash'])
            : CvChangeSet::manual($operation, $input['rows'][0]['productNo'], $input['rows'][0]['cvCode'], $input['reason'], $input['expectedMappingId'] ?? null);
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
