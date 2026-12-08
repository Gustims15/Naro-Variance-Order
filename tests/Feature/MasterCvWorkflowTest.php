<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\CvMapping;
use App\Models\CvVersion;
use App\Models\MasterCv;
use App\Models\SnapshotProduct;
use App\Models\SnapshotVersion;
use App\Models\SnapshotWorksheet;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\Cv\CvWorkflowStage;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Tests\Support\CvTestDatabase;

class MasterCvWorkflowTest extends TestCase
{
    private ?Connection $database = null;

    private ?string $storage = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('NORA_BF08_SQL_TEST') !== '1') {
            $this->markTestSkipped('Use the verified BF-08 isolated SQL Server database.');
        }

        $restricted = getenv('NORA_BF08_WORKFLOW_RUNTIME') === '1';
        $this->database = $restricted ? $this->runtimeDatabase() : CvTestDatabase::configure();
        if ($restricted) {
            $this->assertSame(0, (int) $this->database->scalar("SELECT COALESCE(HAS_PERMS_BY_NAME('dbo.migrations','OBJECT','SELECT'), 0)"));
        } else {
            $this->assertSame(22, $this->database->table('dbo.migrations')->count());
        }
        $this->assertSame(0, CvVersion::query()->count());
        $this->database->beginTransaction();
        $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nora-cv-workflow-'.Str::uuid();
        $this->app->useStoragePath($this->storage);
        config(['master-cv.read_enabled' => true, 'master-cv.write_enabled' => true]);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->database?->transactionLevel() > 0) {
                $this->database->rollBack(0);
            }
            if ($this->storage !== null && is_dir($this->storage)) {
                File::deleteDirectory($this->storage);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_routes_are_read_only_for_staff_and_disabled_until_activation(): void
    {
        $this->get(route('master-cv.index'))->assertRedirect(route('login'));
        $this->signIn($this->actor(UserRole::Staff));
        $this->get(route('master-cv.index'))->assertOk()->assertSee('Belum ada mapping CV aktif.')->assertDontSee('Import Excel');
        $this->get('/master-cv/versions')->assertNotFound();
        $this->get('/master-cv/versions/1')->assertNotFound();
        $this->get('/master-cv/history/1')->assertNotFound();
        $this->post(route('master-cv.upload'))->assertForbidden();
        $this->post(route('master-cv.manual'))->assertForbidden();

        $this->signIn($this->actor(UserRole::Admin));
        $this->get(route('master-cv.index'))->assertOk()->assertSee('Import Excel')->assertSee('manualCvModal', false)
            ->assertDontSee('Monitoring CV')->assertDontSee('Produk Aktif')->assertDontSee('Kode CV Terdaftar')
            ->assertDontSee('Versi Terbaru')->assertDontSee('Riwayat Versi')->assertDontSee('name="reason"', false);
        config(['master-cv.write_enabled' => false]);
        $this->get(route('master-cv.index'))->assertOk()->assertDontSee('Import Excel');
        $this->post(route('master-cv.upload'))->assertNotFound();
        $this->post(route('master-cv.manual'))->assertNotFound();
        config(['master-cv.read_enabled' => false]);
        $this->get(route('master-cv.index'))->assertOk()->assertSee('belum diaktifkan');
        $this->assertSame(0, CvVersion::query()->count());
    }

    public function test_manual_preview_commit_idempotency_and_history(): void
    {
        $admin = $this->actor(UserRole::Admin);
        $this->signIn($admin);
        $draft = $this->manual('create', ['product_no' => '00012', 'cv' => 'ABC']);
        $this->getJson(route('master-cv.draft', $draft))->assertOk()->assertSee('Simpan Data')->assertJsonPath('kind', 'manual');
        $this->assertSame(0, CvMapping::query()->count());
        $receipt = $this->receipt($draft);
        $this->commit($draft, $receipt)->assertOk()->assertJsonPath('step', 'committed');
        $this->commit($draft, $receipt)->assertOk()->assertJsonPath('step', 'committed');
        $this->getJson(route('master-cv.draft', $draft))->assertJsonPath('message', 'Data Master CV berhasil disimpan.');
        $original = CvMapping::query()->sole();
        $this->assertSame($admin->User, $original->RegisterUser);
        $this->assertSame($admin->User, CvVersion::query()->sole()->RegisterUser);

        $this->get(route('master-cv.index'))->assertSee('Edit Data')->assertSee('Nonaktifkan')->assertDontSee('Edit CV')->assertDontSee('Lihat Riwayat')->assertDontSee('Aktifkan Kembali');
        $this->postJson(route('master-cv.manual'), ['operation' => 'CORRECTION', 'mapping_id' => $original->Id, 'cv' => 'abc'])->assertJsonValidationErrors(['operation']);
        $this->confirm($this->manual('update', ['mapping_id' => $original->Id, 'product_no' => '00012', 'cv' => 'abc']));
        $active = CvMapping::query()->whereNull('ToVersionId')->sole();
        $stale = $this->manual('update', ['mapping_id' => $original->Id, 'product_no' => '00012', 'cv' => 'STALE']);
        $this->getJson(route('master-cv.draft', $stale))->assertSee('Mapping sudah berubah')->assertDontSee('Simpan Data');
        $this->confirm($this->manual('DEACTIVATION', ['mapping_id' => $active->Id, 'reason' => 'Input tidak boleh dipakai']));
        $this->assertSame(0, CvMapping::query()->whereNull('ToVersionId')->count());
        $this->get(route('master-cv.index', ['status' => 'inactive']))->assertOk()->assertSee('Aktifkan Kembali')->assertDontSee('Edit Data')->assertDontSee('Nonaktifkan');
        $this->confirm($this->manual('reactivate', ['mapping_id' => $active->Id, 'cv' => 'ABC']));

        $this->signIn($this->actor(UserRole::Staff));
        $this->get(route('master-cv.index'))->assertOk()->assertDontSee('popovertarget', false);
        $this->assertSame('Penonaktifan mapping melalui Master CV.', CvVersion::query()->where('VersionNumber', 3)->sole()->ChangeReason);
        $this->assertSame('ABC', $original->fresh()->masterCv->CvCode);
        $this->assertSame('abc', $active->fresh()->masterCv->CvCode);
        $this->assertSame(4, CvVersion::query()->count());
        $this->assertSame($admin->User, $original->fresh()->UpdateUser);
    }

    public function test_product_correction_rejects_conflicts_and_preserves_snapshot_and_version_history(): void
    {
        $admin = $this->actor(UserRole::Admin);
        $this->signIn($admin);
        $this->confirm($this->manual('create', ['product_no' => '00012', 'cv' => 'OLD']));
        $original = CvMapping::query()->sole();
        $initialVersionId = $original->FromVersionId;
        [$snapshot, $snapshotProduct] = app(AuditService::class)->runWithContext(new AuditContext($admin->User), function () use ($initialVersionId): array {
            $snapshot = SnapshotVersion::factory()->create(['CvVersionId' => $initialVersionId]);
            $worksheet = SnapshotWorksheet::factory()->create(['SnapshotVersionId' => $snapshot->Id]);

            return [$snapshot, SnapshotProduct::factory()->create(['SnapshotWorksheetId' => $worksheet->Id, 'ProductNo' => '00012'])];
        });

        $input = ['mapping_id' => $original->Id, 'product_no' => '00021', 'cv' => 'NEW'];
        $this->postJson(route('master-cv.manual'), ['operation' => 'update', 'product_no' => ''] + $input)->assertJsonValidationErrors(['product_no']);
        $draft = $this->manual('update', $input);
        $this->getJson(route('master-cv.draft', $draft))->assertOk()->assertSeeInOrder(['Sebelum', 'Sesudah', '00012', '00021', 'OLD', 'NEW'])->assertDontSee('Alasan');
        $receipt = $this->receipt($draft);

        $this->confirm($this->manual('create', ['product_no' => '00021', 'cv' => 'CONFLICT']));
        $this->commit($draft, $receipt)->assertConflict()->assertSee('sudah memiliki mapping aktif')->assertDontSee('Simpan Data');
        $this->commit($draft, $this->stage($draft)['preview']['confirmation'])->assertJsonValidationErrors('confirmation');
        $this->assertNull($original->fresh()->ToVersionId);
        $this->assertSame(2, CvVersion::query()->count());

        $valid = $this->manual('update', ['product_no' => '00031'] + $input);
        $this->confirm($valid);
        $version = CvVersion::query()->where('VersionNumber', 3)->sole();
        $replacement = CvMapping::query()->where('ProductNo', '00031')->sole();
        $this->assertSame([$version->Id, $version->Id, null], [$original->fresh()->ToVersionId, $replacement->FromVersionId, $replacement->ToVersionId]);
        $this->assertSame(['CORRECTION', 1, 1, 2, $admin->User], [$version->SourceType, $version->TotalNewMappings, $version->TotalDeactivatedMappings, $version->TotalActiveMappings, $version->RegisterUser]);
        $this->assertSame([$initialVersionId, '00012', 'OLD'], [$snapshot->fresh()->CvVersionId, $snapshotProduct->fresh()->ProductNo, $original->fresh()->masterCv->CvCode]);
        $this->assertSame('Koreksi Product No melalui Edit Data Master CV.', $version->ChangeReason);
        $this->assertSame('NEW', $replacement->masterCv->CvCode);
        foreach (['active', 'inactive', 'all'] as $status) {
            $this->get(route('master-cv.index', ['status' => $status]))->assertOk()->assertDontSee('>00012</td>', false);
        }
        $this->confirm($this->upload([['00012', 'REINTRODUCED']]));
        $this->assertSame('REINTRODUCED', CvMapping::query()->where('ProductNo', '00012')->whereNull('ToVersionId')->sole()->masterCv->CvCode);
        $this->assertSame($version->Id, $original->fresh()->ToVersionId);
        $this->signIn($this->actor(UserRole::Staff));
        $this->get(route('master-cv.index'))->assertDontSee('Lihat Riwayat')->assertDontSee('Edit Data');
        $this->post(route('master-cv.manual'), ['operation' => 'update'] + $input)->assertForbidden();
    }

    public function test_deletion_of_active_and_inactive_mappings_is_audited_and_import_can_reintroduce_identifiers(): void
    {
        $admin = $this->actor(UserRole::Admin);
        $this->signIn($admin);
        $initial = $this->upload([['DELETE-ACTIVE', 'CV-A'], ['DELETE-INACTIVE', 'CV-I']]);
        $this->confirm($initial);
        $active = CvMapping::query()->where('ProductNo', 'DELETE-ACTIVE')->sole();
        $inactive = CvMapping::query()->where('ProductNo', 'DELETE-INACTIVE')->sole();
        $deleteBeforeDeactivation = $this->manual('delete', ['mapping_id' => $inactive->Id]);
        $oldReceipt = $this->receipt($deleteBeforeDeactivation);
        $this->confirm($this->manual('DEACTIVATION', ['mapping_id' => $inactive->Id]));
        $this->commit($deleteBeforeDeactivation, $oldReceipt)->assertConflict()->assertSee('konfirmasi kembali');
        $inactiveClosedAt = $inactive->fresh()->ToVersionId;
        $this->get(route('master-cv.index', ['status' => 'inactive']))->assertSee('DELETE-INACTIVE')->assertSee('Hapus Data');

        $draft = $this->manual('delete', ['mapping_id' => $active->Id]);
        $this->getJson(route('master-cv.draft', $draft))->assertSee('DELETE-ACTIVE')->assertSee('Riwayat mapping tetap tersimpan');
        $receipt = $this->receipt($draft);
        $this->assertNull($active->fresh()->ToVersionId);
        $this->assertSame(0, DB::table('dbo.CvMappingDeletions')->count());

        $armed = true;
        $this->database->listen(function (QueryExecuted $event) use (&$armed): void {
            if ($armed && str_starts_with(strtolower($event->sql), 'insert into [dbo].[cvmappingdeletions]')) {
                $armed = false;
                throw new RuntimeException('Injected deletion failure.');
            }
        });
        $this->commit($draft, $receipt)->assertServerError();
        $this->assertSame(2, CvVersion::query()->count());
        $this->assertNull($active->fresh()->ToVersionId);
        $this->assertSame(0, DB::table('dbo.CvMappingDeletions')->count());

        $this->commit($draft, $receipt)->assertOk()->assertJsonPath('step', 'committed');
        $this->commit($draft, $receipt)->assertOk()->assertJsonPath('step', 'committed');
        $this->confirm($deleteBeforeDeactivation);

        $this->assertSame(2, CvMapping::query()->count());
        $this->assertSame($inactiveClosedAt, $inactive->fresh()->ToVersionId);
        $this->assertSame(0, CvMapping::query()->whereNull('ToVersionId')->count());
        $this->assertSame(4, CvVersion::query()->count());
        $this->assertSame([$admin->User, $admin->User], DB::table('dbo.CvMappingDeletions')->orderBy('VersionId')->pluck('RegisterUser')->all());
        $this->assertSame(2, CvMapping::query()->atVersion(1)->count());
        foreach (['active', 'inactive', 'all'] as $status) {
            $this->get(route('master-cv.index', ['status' => $status]))->assertDontSee('DELETE-ACTIVE')->assertDontSee('DELETE-INACTIVE');
        }
        $reactivate = $this->manual('reactivate', ['mapping_id' => $inactive->Id, 'cv' => 'CV-I']);
        $review = $this->getJson(route('master-cv.draft', $reactivate))->assertSee('Pilih mapping yang terakhir dinonaktifkan');
        $this->assertStringNotContainsString('name="confirmation"', $review->json('html'));
        $this->signIn($this->actor(UserRole::Staff));
        $this->postJson(route('master-cv.manual'), ['operation' => 'delete', 'mapping_id' => $active->Id])->assertForbidden();
        $this->signIn($admin);
        $this->confirm($this->upload([['DELETE-ACTIVE', 'REIMPORTED-A'], ['DELETE-INACTIVE', 'REIMPORTED-I']]));
        $this->assertSame(2, CvMapping::query()->whereNull('ToVersionId')->count());
        $this->assertSame(2, DB::table('dbo.CvMappingDeletions')->count());
        $this->get(route('master-cv.index', ['status' => 'all']))->assertSee('REIMPORTED-A')->assertSee('REIMPORTED-I');
    }

    public function test_full_and_partial_uploads_reuse_parsed_input_and_require_warning_confirmation(): void
    {
        $this->signIn($this->actor(UserRole::SuperAdmin));
        $first = $this->upload([['001', 'A'], ['002', 'A'], ['003', '="B"'], ['003', 'B']]);
        $this->get(route('master-cv.index'))->assertSee('cvReviewModal');
        $review = $this->importReview($first)->assertJsonMissingPath('version');
        $review->assertSee('fixture.xlsx')->assertSee('Mapping!B6')->assertSee('Peringatan')->assertSee('Product No dan CV ini sudah muncul di baris lain.')->assertSee('Identifier dari rumus memakai hasil terakhir yang tersimpan di Excel')
            ->assertDontSee('Versi saat ditinjau');
        $this->assertFileDoesNotExist(app(CvWorkflowStage::class)->workbook($first));
        $this->assertSame(0, MasterCv::query()->count());
        $receipt = $this->importReceipt($first);
        $this->commitImport($first, $receipt)->assertUnprocessable()->assertJsonValidationErrors('acknowledge');
        $this->assertSame(0, CvVersion::query()->count());
        $published = ['step' => 'committed', 'message' => 'Data Master CV berhasil disimpan.'];
        $this->commitImport($first, $receipt, true)->assertOk()->assertJson($published)->assertJsonMissingPath('version');
        $this->commitImport($first, $receipt, true)->assertOk()->assertJson($published);
        $this->assertSame(1, CvVersion::query()->count());
        $listing = $this->getJson(route('master-cv.index', ['search' => '003']))->assertOk()->json('html');
        $this->assertStringContainsString('>003</td>', $listing);
        $this->assertStringNotContainsString('>001</td>', $listing);
        $this->assertSame(3, CvMapping::query()->whereNull('ToVersionId')->count());
        $this->assertSame(['A', 'B'], MasterCv::query()->orderBy('CvCode')->pluck('CvCode')->all());

        $full = $this->upload([['001', 'X'], ['002', 'A'], ['003', 'B']]);
        $this->importReview($full)->assertSee('CV Berubah')->assertSee('Seluruh data valid.')->assertSee('Simpan Data (1)')->assertDontSee('CV Lama');
        $this->assertSame(1, $this->stage($full)['preview']['counts']['changed']);
        $this->commitImport($full, $this->importReceipt($full))->assertOk()->assertJsonPath('step', 'committed');
        $partial = $this->upload([['001', 'A']]);
        $this->commitImport($partial, $this->importReceipt($partial))->assertOk()->assertJsonPath('step', 'committed');
        $this->assertSame(3, CvMapping::query()->whereNull('ToVersionId')->count());
        $this->assertSame(2, CvMapping::query()->whereNotNull('ToVersionId')->count());
        $this->assertSame([3, 3, 1], CvVersion::query()->orderBy('VersionNumber')->pluck('TotalInputProducts')->map(fn ($n): int => (int) $n)->all());

        $unchanged = $this->upload([['001', 'A']]);
        $this->importReview($unchanged)->assertSee('Tidak ada perubahan mapping')->assertSee('Tutup')->assertDontSee('Simpan Data')->assertDontSee('Batal');
        $this->assertSame(3, CvVersion::query()->count());

        $conflict = $this->upload([[1, 'C'], ['1', 'D']]);
        $this->importReview($conflict)->assertSee('Kesalahan')->assertSee('Mapping!E4')->assertSee('Product No ini memiliki CV berbeda di baris lain.')->assertSee('Ganti File')->assertDontSee('Simpan Data');
        $this->commitImport($conflict, $this->stage($conflict)['preview']['confirmation'], true)->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->assertSame(3, CvVersion::query()->count());
        $this->postJson(route('master-cv.upload'), ['file' => UploadedFile::fake()->create('not-excel.txt')])->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_ambiguous_layout_requires_selection_and_drafts_are_owned_and_expire(): void
    {
        $first = $this->actor(UserRole::Admin);
        $second = $this->actor(UserRole::Admin);
        $this->signIn($first);
        $response = $this->postJson(route('master-cv.upload'), [
            'file' => $this->makeUpload([['012', 'FIRST']], [['012', 'SECOND']], 'xls'),
        ])->assertOk()->assertJsonPath('step', 'layout')->assertSee('Baris Judul')->assertSee('Other');
        $id = $response->json('draft');
        $this->assertTrue(Str::isUuid($id));
        $this->assertFileExists(app(CvWorkflowStage::class)->workbook($id));
        $this->assertSame(0, CvVersion::query()->count());

        $this->signIn($second);
        $this->getJson(route('master-cv.draft', $id))->assertNotFound();
        $this->postJson(route('master-cv.layout', $id), ['worksheet' => 'Other', 'header_row' => 2, 'product_column' => 'B', 'cv_column' => 'E'])->assertNotFound();
        $this->commitImport($id, str_repeat('0', 64))->assertNotFound();

        $this->signIn($first);
        $choice = ['worksheet' => 'Other', 'header_row' => 2, 'product_column' => 'B', 'cv_column' => 'E'];
        $this->postJson(route('master-cv.layout', $id), ['worksheet' => 'Unknown'] + $choice)->assertUnprocessable()->assertJsonValidationErrors('worksheet');
        $this->postJson(route('master-cv.layout', $id), $choice)->assertOk()->assertJsonPath('step', 'preview')->assertSee('Simpan Data (1)');
        $this->assertSame([['productNo' => '012', 'cvCode' => 'SECOND']], $this->stage($id)['input']['rows']);
        $this->assertFileDoesNotExist(app(CvWorkflowStage::class)->workbook($id));
        $receipt = $this->importReceipt($id);
        $this->travel(31)->minutes();
        $this->getJson(route('master-cv.draft', $id))->assertGone();
        $this->commitImport($id, $receipt)->assertGone();
        $this->assertSame(0, CvVersion::query()->count());
        app(CvWorkflowStage::class)->prune();
        $this->assertFileDoesNotExist($this->storage.'/app/private/cv-staging/'.$id.'.json');
    }

    public function test_stale_preview_requires_a_new_confirmation_and_search_paginates(): void
    {
        $this->signIn($this->actor(UserRole::Admin));
        $rows = array_map(fn (int $n): array => [sprintf('P%02d', $n), 'ALPHA'], range(1, 16));
        $rows[] = ['P%17', 'alpha'];
        $initial = $this->upload($rows);
        $this->commitImport($initial, $this->importReceipt($initial))->assertOk()->assertJsonPath('step', 'committed');
        $this->get(route('master-cv.index'))->assertOk()->assertSee('Berikutnya')->assertDontSee('P16');
        $this->get(route('master-cv.index', ['page' => 2]))->assertSee('P16');
        $this->get(route('master-cv.index', ['search' => 'alpha']))->assertSee('P%17')->assertDontSee('P01');
        $this->get(route('master-cv.index', ['search' => '%']))->assertSee('P%17')->assertDontSee('P01');

        $draft = $this->upload([['P01', 'B']]);
        $oldReceipt = $this->importReceipt($draft);
        $mapping = CvMapping::query()->where('ProductNo', 'P01')->sole();
        $this->confirm($this->manual('update', ['mapping_id' => $mapping->Id, 'product_no' => 'P01', 'cv' => 'C']));
        $this->commitImport($draft, $oldReceipt)->assertConflict()->assertJsonPath('step', 'preview')->assertSee('konfirmasi kembali')->assertSee('Simpan Data');
        $this->assertSame(2, CvVersion::query()->count());
        $freshReceipt = $this->importReceipt($draft);
        $this->assertNotSame($oldReceipt, $freshReceipt);
        $this->commitImport($draft, $oldReceipt)->assertConflict()->assertJsonPath('step', 'preview');
        $this->assertSame(2, CvVersion::query()->count());
        $this->commitImport($draft, $freshReceipt)->assertOk()->assertJsonPath('step', 'committed');
        $this->assertSame(3, CvVersion::query()->count());
    }

    public function test_pagination_limits_results_preserves_filters_and_returns_to_the_last_page_after_deletion(): void
    {
        $this->signIn($this->actor(UserRole::Admin));
        $rows = array_map(fn (int $i): array => [sprintf('PAGE-%02d', $i), 'CV'], range(1, 11));
        $this->confirm($this->upload([...$rows, ['EXCLUDED', 'CV']]));
        $filters = ['search' => 'PAGE-', 'status' => 'all'];
        $firstUrl = route('master-cv.index', $filters + ['page' => 1]);
        $secondUrl = route('master-cv.index', $filters + ['page' => 2]);

        $first = $this->get(route('master-cv.index', $filters))->assertOk()->assertSee('Menampilkan 1–10 dari 11 data');
        $first->assertSee($secondUrl)->assertDontSee('PAGE-11')->assertDontSee('EXCLUDED');
        $this->assertSame(10, substr_count($first->getContent(), 'data-cv-mapping='));
        $second = $this->get($secondUrl)->assertOk()->assertSee('Menampilkan 11–11 dari 11 data');
        $second->assertSee($firstUrl)->assertSee('PAGE-11')->assertDontSee('PAGE-10');
        $this->assertSame(1, substr_count($second->getContent(), 'data-cv-mapping='));

        $last = CvMapping::query()->where('ProductNo', 'PAGE-11')->sole();
        $this->confirm($this->manual('delete', ['mapping_id' => $last->Id]));
        $refreshed = $this->getJson($secondUrl)->assertOk()->assertJsonPath('page_url', $firstUrl);
        $this->assertStringContainsString('Menampilkan 1–10 dari 10 data', $refreshed->json('html'));
        $this->get($secondUrl)->assertRedirect($firstUrl);
        $this->getJson($firstUrl)->assertOk()->assertJsonPath('page_url', null)->assertDontSee('PAGE-11');
        $this->get(route('master-cv.index', ['search' => 'MISSING', 'status' => 'inactive']))
            ->assertOk()->assertSee('Menampilkan 0 dari 0 data');
    }

    public function test_large_http_preview_renders_only_summary_and_preserves_all_staged_rows(): void
    {
        $this->signIn($this->actor(UserRole::Admin));
        $rows = array_map(fn (int $n): array => [sprintf('PERF-%05d', $n), 'CV-A'], range(1, 2000));
        $file = $this->makeUpload($rows);
        unset($rows);
        $metrics = [];
        $draft = $this->measure('upload-and-preview', fn () => $this->postJson(
            route('master-cv.upload'), ['file' => $file],
        )->assertOk()->assertJsonPath('step', 'preview')->json('draft'), $metrics);
        $page = $this->measure('render-preview', fn () => $this->importReview($draft), $metrics);
        $page->assertOk()->assertSee('2.000 baris input')->assertSee('Simpan Data (2.000)');
        $this->assertStringNotContainsString('<table', $page->json('html'));
        $this->assertStringNotContainsString('PERF-00001', $page->json('html'));
        $stage = $this->stage($draft);
        $this->assertArrayNotHasKey('rows', $stage['preview']);
        $this->assertArrayNotHasKey('previous_cv', $stage['preview']);
        $this->assertCount(2000, $stage['input']['rows']);
        $receipt = $this->importReceipt($draft);
        $this->measure('commit', fn () => $this->commitImport($draft, $receipt), $metrics)->assertOk()->assertJsonPath('step', 'committed');
        $this->assertSame(2000, CvVersion::query()->sole()->TotalActiveMappings);
        if (getenv('NORA_BF08_PERF_REPORT') === '1') {
            fwrite(STDOUT, "\nCV_HTTP_PERF ".json_encode($metrics, JSON_THROW_ON_ERROR)."\n");
        }
    }

    private function runtimeDatabase(): Connection
    {
        $target = 'Nora_ppc_BF08_Rehearsal_18933de21f2721d3';
        config(['database.default' => 'sqlsrv', 'database.connections.sqlsrv.database' => $target, 'database.connections.sqlsrv.url' => null]);
        DB::purge('sqlsrv');
        Schema::clearResolvedInstance('db.schema');
        $db = DB::connection();
        foreach ([$db, Schema::getConnection(), DB::table('dbo.migrations')->getConnection(), (new User)->getConnection(), (new CvMapping)->getConnection(), (new CvVersion)->getConnection()] as $connection) {
            $c = $connection->getConfig();
            if ($c['host'] !== 'tcp:[::1]' || (int) $c['port'] !== 14333 || $c['database'] !== $target
                || $c['encrypt'] !== 'yes' || $c['trust_server_certificate'] !== 'no'
                || ! empty($c['username']) || ! empty($c['password']) || ! empty($c['read']) || ! empty($c['write'])) {
                throw new RuntimeException('Unsafe runtime test configuration.');
            }
            $identity = $connection->selectOne(<<<'SQL'
                SELECT DB_NAME() db, ORIGINAL_LOGIN() runtime_login, CONVERT(varchar(30), SERVERPROPERTY('InstanceName')) instance,
                    CONVERT(int, SERVERPROPERTY('ProductMajorVersion')) major, CONVERT(int, CONNECTIONPROPERTY('local_tcp_port')) port,
                    IS_SRVROLEMEMBER('sysadmin') sysadmin, IS_MEMBER('db_owner') db_owner, IS_MEMBER('db_ddladmin') ddladmin,
                    HAS_PERMS_BY_NAME(DB_NAME(),'DATABASE','CREATE TABLE') create_table,
                    HAS_PERMS_BY_NAME('dbo','SCHEMA','ALTER') alter_dbo,
                    HAS_PERMS_BY_NAME('dbo.CvMappings','OBJECT','ALTER') alter_mapping,
                    HAS_PERMS_BY_NAME('dbo.CvMappings','OBJECT','DELETE') delete_mapping
                SQL, [], false);
            $this->assertSame($target, $identity->db);
            $this->assertSame('LAPTOP-OFNANSTD\\NoraPpcRuntime', $identity->runtime_login);
            $this->assertSame('SQL2022', $identity->instance);
            $this->assertSame(16, (int) $identity->major);
            $this->assertSame(14333, (int) $identity->port);
            foreach (['sysadmin', 'db_owner', 'ddladmin', 'create_table', 'alter_dbo', 'alter_mapping', 'delete_mapping'] as $flag) {
                $this->assertNotNull($identity->{$flag});
                $this->assertSame(0, (int) $identity->{$flag});
            }
        }

        return $db;
    }

    private function actor(UserRole $role): User
    {
        return app(AuditService::class)->runWithContext(new AuditContext('bf08-workflow-fixture'), fn () => User::factory()->create(['Role' => $role]));
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user, 'web');
        $this->withSession(['password_hash_web' => Auth::guard('web')->hashPasswordForCookie($user->getAuthPassword())]);
    }

    private function manual(string $operation, array $input): string
    {
        $id = $this->postJson(route('master-cv.manual'), ['operation' => $operation] + $input)
            ->assertOk()->assertJsonPath('kind', 'manual')->assertJsonPath('step', 'preview')->json('draft');
        $this->assertTrue(Str::isUuid($id));

        return $id;
    }

    private function upload(array $rows, array $other = []): string
    {
        $id = $this->postJson(route('master-cv.upload'), ['file' => $this->makeUpload($rows, $other)])
            ->assertOk()->assertJsonPath('step', 'preview')->json('draft');
        $this->assertTrue(Str::isUuid($id));

        return $id;
    }

    private function importReview(string $id): TestResponse
    {
        return $this->getJson(route('master-cv.draft', $id))->assertOk()->assertJsonPath('step', 'preview');
    }

    private function importReceipt(string $id): string
    {
        $html = $this->importReview($id)->json('html');
        $this->assertSame(1, preg_match('/name="confirmation" value="([a-f0-9]{64})"/', $html, $matches));

        return $matches[1];
    }

    private function commitImport(string $id, string $receipt, bool $ack = false): TestResponse
    {
        return $this->postJson(route('master-cv.commit', $id), ['confirmation' => $receipt] + ($ack ? ['acknowledge' => '1'] : []));
    }

    private function receipt(string $id): string
    {
        $page = $this->getJson(route('master-cv.draft', $id))->assertOk();
        $this->assertSame(1, preg_match('/name="confirmation" value="([a-f0-9]{64})"/', $page->json('html'), $matches));

        return $matches[1];
    }

    private function stage(string $id): array
    {
        return json_decode(File::get($this->storage.'/app/private/cv-staging/'.$id.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function commit(string $id, string $receipt, bool $ack = false): TestResponse
    {
        return $this->postJson(route('master-cv.commit', $id), ['confirmation' => $receipt] + ($ack ? ['acknowledge' => '1'] : []));
    }

    private function confirm(string $id): void
    {
        $this->commit($id, $this->receipt($id))->assertOk()->assertJsonPath('step', 'committed');
    }

    private function makeUpload(array $rows, array $other = [], string $format = 'xlsx'): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Mapping');
        if ($other !== []) {
            $book->createSheet()->setTitle('Other');
        }
        foreach ($book->getWorksheetIterator() as $sheet) {
            $sheet->setCellValue('B2', 'Product No');
            $sheet->setCellValue('E2', 'CV');
            foreach ($sheet->getTitle() === 'Other' ? $other : $rows as $index => [$product, $code]) {
                $row = $index + 3;
                $sheet->setCellValueExplicit('B'.$row, $product, is_int($product) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('E'.$row, $code, str_starts_with($code, '=') ? DataType::TYPE_FORMULA : DataType::TYPE_STRING);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'cv-http-');
        try {
            ($format === 'xls' ? new Xls($book) : new Xlsx($book))->save($path);
        } finally {
            $book->disconnectWorksheets();
        }

        return new UploadedFile($path, 'fixture.'.$format, null, null, true);
    }

    private function measure(string $stage, Closure $operation, array &$metrics): mixed
    {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $start = hrtime(true);
        $initial = memory_get_usage(false);
        try {
            return $operation();
        } finally {
            $peak = memory_get_peak_usage(false);
            $metrics[$stage] = ['ms' => round((hrtime(true) - $start) / 1e6, 2), 'peak_mib' => round($peak / 1048576, 2), 'extra_peak_mib' => round(($peak - $initial) / 1048576, 2)];
        }
    }
}
