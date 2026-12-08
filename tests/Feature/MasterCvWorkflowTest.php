<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\CvMapping;
use App\Models\CvVersion;
use App\Models\MasterCv;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\Cv\CvWorkflowStage;
use Closure;
use Illuminate\Database\Connection;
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
            $this->assertSame(21, $this->database->table('dbo.migrations')->count());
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
        $this->get(route('master-cv.index'))->assertOk()->assertSee('Belum ada mapping CV aktif.')->assertDontSee('Import CV');
        $this->get(route('master-cv.versions'))->assertOk();
        $this->post(route('master-cv.upload'))->assertForbidden();
        $this->post(route('master-cv.manual'))->assertForbidden();

        $this->signIn($this->actor(UserRole::Admin));
        $this->get(route('master-cv.index'))->assertOk()->assertSee('Import CV')->assertSee('manualCvModal', false);
        config(['master-cv.write_enabled' => false]);
        $this->get(route('master-cv.index'))->assertOk()->assertDontSee('Import CV');
        $this->post(route('master-cv.upload'))->assertNotFound();
        $this->post(route('master-cv.manual'))->assertNotFound();
        config(['master-cv.read_enabled' => false]);
        $this->get(route('master-cv.index'))->assertOk()->assertSee('belum diaktifkan');
        $this->get(route('master-cv.versions'))->assertNotFound();
        $this->assertSame(0, CvVersion::query()->count());
    }

    public function test_manual_preview_commit_idempotency_and_history(): void
    {
        $admin = $this->actor(UserRole::Admin);
        $this->signIn($admin);
        $draft = $this->manual('create', ['product_no' => '00012', 'cv' => 'ABC']);
        $this->get(route('master-cv.draft', $draft))->assertOk()->assertSee('Konfirmasi Perubahan');
        $this->assertSame(0, CvMapping::query()->count());
        $receipt = $this->receipt($draft);
        $this->commit($draft, $receipt)->assertRedirect(route('master-cv.draft', $draft));
        $this->commit($draft, $receipt)->assertRedirect(route('master-cv.draft', $draft));
        $this->get(route('master-cv.draft', $draft))->assertSee('tersimpan pada versi 1');
        $original = CvMapping::query()->sole();
        $this->assertSame($admin->User, $original->RegisterUser);
        $this->assertSame($admin->User, CvVersion::query()->sole()->RegisterUser);

        $this->post(route('master-cv.manual'), ['operation' => 'DEACTIVATION', 'mapping_id' => $original->Id])->assertSessionHasErrorsIn('manualCv', ['reason']);
        $this->post(route('master-cv.manual'), ['operation' => 'CORRECTION', 'mapping_id' => $original->Id, 'cv' => 'abc'])->assertSessionHasErrorsIn('manualCv', ['reason']);
        $this->confirm($this->manual('update', ['mapping_id' => $original->Id, 'cv' => 'abc']));
        $active = CvMapping::query()->whereNull('ToVersionId')->sole();
        $this->confirm($this->manual('DEACTIVATION', ['mapping_id' => $active->Id, 'reason' => 'End of season']));
        $this->assertSame(0, CvMapping::query()->whereNull('ToVersionId')->count());
        $this->get(route('master-cv.index', ['status' => 'inactive']))->assertOk()->assertSee('Aktifkan kembali');
        $this->confirm($this->manual('reactivate', ['mapping_id' => $active->Id, 'cv' => 'ABC']));

        $this->signIn($this->actor(UserRole::Staff));
        $this->get(route('master-cv.history', $original->Id))->assertOk()->assertSee('ABC')->assertSee('abc')->assertSee('End of season');
        $this->get(route('master-cv.versions'))->assertOk()->assertSee('DEACTIVATION');
        $this->assertSame(4, CvVersion::query()->count());
        $this->assertSame($admin->User, $original->fresh()->UpdateUser);
    }

    public function test_full_and_partial_uploads_reuse_parsed_input_and_require_warning_confirmation(): void
    {
        $this->signIn($this->actor(UserRole::SuperAdmin));
        $first = $this->upload([['001', 'A'], ['002', 'A'], ['003', 'B'], ['003', 'B']]);
        $this->get(route('master-cv.draft', $first))->assertOk()->assertSee('fixture.xlsx')->assertSee('Mapping!B6')->assertSee('Warning');
        $this->assertFileDoesNotExist(app(CvWorkflowStage::class)->workbook($first));
        $this->assertSame(0, MasterCv::query()->count());
        $receipt = $this->receipt($first);
        $this->commit($first, $receipt)->assertSessionHasErrors('acknowledge');
        $this->assertSame(0, CvVersion::query()->count());
        $this->commit($first, $receipt, true)->assertRedirect(route('master-cv.draft', $first));
        $this->assertSame(3, CvMapping::query()->whereNull('ToVersionId')->count());

        $full = $this->upload([['001', 'X'], ['002', 'A'], ['003', 'B']]);
        $this->confirm($full);
        $partial = $this->upload([['001', 'A']]);
        $this->confirm($partial);
        $this->assertSame(3, CvMapping::query()->whereNull('ToVersionId')->count());
        $this->assertSame(2, CvMapping::query()->whereNotNull('ToVersionId')->count());
        $this->assertSame([3, 3, 1], CvVersion::query()->orderBy('VersionNumber')->pluck('TotalInputProducts')->map(fn ($n): int => (int) $n)->all());

        $conflict = $this->upload([['001', 'C'], ['001', 'D']]);
        $this->get(route('master-cv.draft', $conflict))->assertSee('Perubahan belum dapat disimpan')->assertDontSee('Konfirmasi Perubahan');
        $this->commit($conflict, $this->stage($conflict)['preview']['confirmation'], true)->assertSessionHasErrors('confirmation');
        $this->assertSame(3, CvVersion::query()->count());
        $this->post(route('master-cv.upload'), ['file' => UploadedFile::fake()->create('not-excel.txt')])->assertSessionHasErrorsIn('importCv', ['file']);
    }

    public function test_ambiguous_layout_requires_selection_and_drafts_are_owned_and_expire(): void
    {
        $first = $this->actor(UserRole::Admin);
        $second = $this->actor(UserRole::Admin);
        $this->signIn($first);
        $id = $this->draftId($this->post(route('master-cv.upload'), [
            'file' => $this->makeUpload([['012', 'FIRST']], [['012', 'SECOND']], 'xls'),
        ]));
        $this->get(route('master-cv.draft', $id))->assertSee('Struktur Workbook')->assertSee('Other');
        $this->assertFileExists(app(CvWorkflowStage::class)->workbook($id));
        $this->assertSame(0, CvVersion::query()->count());

        $this->signIn($second);
        $this->get(route('master-cv.draft', $id))->assertNotFound();
        $this->commit($id, str_repeat('0', 64))->assertNotFound();

        $this->signIn($first);
        $choice = ['worksheet' => 'Other', 'header_row' => 2, 'product_column' => 'B', 'cv_column' => 'E'];
        $this->post(route('master-cv.layout', $id), $choice)->assertRedirect(route('master-cv.draft', $id));
        $this->get(route('master-cv.draft', $id))->assertSee('SECOND')->assertDontSee('FIRST');
        $this->assertFileDoesNotExist(app(CvWorkflowStage::class)->workbook($id));
        $receipt = $this->receipt($id);
        $this->travel(31)->minutes();
        $this->get(route('master-cv.draft', $id))->assertGone();
        $this->commit($id, $receipt)->assertGone();
        $this->assertSame(0, CvVersion::query()->count());
        app(CvWorkflowStage::class)->prune();
        $this->assertFileDoesNotExist($this->storage.'/app/private/cv-staging/'.$id.'.json');
    }

    public function test_stale_preview_requires_a_new_confirmation_and_search_paginates(): void
    {
        $this->signIn($this->actor(UserRole::Admin));
        $rows = array_map(fn (int $n): array => [sprintf('P%02d', $n), 'ALPHA'], range(1, 16));
        $rows[] = ['P%17', 'alpha'];
        $this->confirm($this->upload($rows));
        $this->get(route('master-cv.index'))->assertOk()->assertSee('Berikutnya')->assertDontSee('P16');
        $this->get(route('master-cv.index', ['page' => 2]))->assertSee('P16');
        $this->get(route('master-cv.index', ['search' => 'alpha']))->assertSee('P%17')->assertDontSee('P01');
        $this->get(route('master-cv.index', ['search' => '%']))->assertSee('P%17')->assertDontSee('P01');

        $draft = $this->upload([['P01', 'B']]);
        $oldReceipt = $this->receipt($draft);
        $mapping = CvMapping::query()->where('ProductNo', 'P01')->sole();
        $this->confirm($this->manual('update', ['mapping_id' => $mapping->Id, 'cv' => 'C']));
        $this->commit($draft, $oldReceipt)->assertSessionHas('status');
        $this->assertSame(2, CvVersion::query()->count());
        $freshReceipt = $this->receipt($draft);
        $this->assertNotSame($oldReceipt, $freshReceipt);
        $this->commit($draft, $oldReceipt)->assertSessionHas('status');
        $this->assertSame(2, CvVersion::query()->count());
        $this->commit($draft, $freshReceipt)->assertRedirect(route('master-cv.draft', $draft));
        $this->assertSame(3, CvVersion::query()->count());
    }

    public function test_large_http_preview_caps_rendering_and_reports_memory(): void
    {
        $this->signIn($this->actor(UserRole::Admin));
        $rows = array_map(fn (int $n): array => [sprintf('PERF-%05d', $n), 'CV-A'], range(1, 2000));
        $file = $this->makeUpload($rows);
        unset($rows);
        $metrics = [];
        $draft = $this->measure('upload-and-preview', fn () => $this->draftId($this->post(
            route('master-cv.upload'), ['file' => $file],
        )), $metrics);
        $page = $this->measure('render-preview', fn () => $this->get(route('master-cv.draft', $draft)), $metrics);
        $page->assertOk()->assertSee('Menampilkan 50 Product No.')->assertDontSee('PERF-02000');
        $receipt = $this->receipt($draft);
        $this->measure('commit', fn () => $this->commit($draft, $receipt), $metrics)->assertRedirect(route('master-cv.draft', $draft));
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
        return $this->draftId($this->post(route('master-cv.manual'), ['operation' => $operation] + $input));
    }

    private function upload(array $rows, array $other = []): string
    {
        return $this->draftId($this->post(route('master-cv.upload'), ['file' => $this->makeUpload($rows, $other)]));
    }

    private function draftId(TestResponse $response): string
    {
        $response->assertRedirect();
        $id = basename(parse_url($response->headers->get('Location'), PHP_URL_PATH));
        $this->assertTrue(Str::isUuid($id), 'Expected redirect to a CV draft.');

        return $id;
    }

    private function receipt(string $id): string
    {
        $page = $this->get(route('master-cv.draft', $id))->assertOk();
        $this->assertSame(1, preg_match('/name="confirmation" value="([a-f0-9]{64})"/', $page->getContent(), $matches));

        return $matches[1];
    }

    private function stage(string $id): array
    {
        return json_decode(File::get($this->storage.'/app/private/cv-staging/'.$id.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function commit(string $id, string $receipt, bool $ack = false): TestResponse
    {
        return $this->post(route('master-cv.commit', $id), ['confirmation' => $receipt] + ($ack ? ['acknowledge' => '1'] : []));
    }

    private function confirm(string $id): void
    {
        $this->commit($id, $this->receipt($id))->assertRedirect(route('master-cv.draft', $id));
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
                $sheet->setCellValueExplicit('B'.$row, $product, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('E'.$row, $code, DataType::TYPE_STRING);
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
