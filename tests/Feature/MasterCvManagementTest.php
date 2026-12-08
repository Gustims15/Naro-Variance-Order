<?php

namespace Tests\Feature;

use App\Enums\CvOperation;
use App\Enums\UserRole;
use App\Models\CvMapping;
use App\Models\CvVersion;
use App\Models\MasterCv;
use App\Models\SnapshotCvBindingChange;
use App\Models\SnapshotVersion;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\Cv\CvChangeSet;
use App\Support\Cv\CvPreviewChanged;
use App\Support\Cv\CvWorkbookReader;
use App\Support\Cv\MasterCvManagement;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CvTestDatabase;
use ZipArchive;

class MasterCvManagementTest extends TestCase
{
    private Connection $connection;

    private bool $transactionStarted = false;

    private MasterCvManagement $service;

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('NORA_BF08_SQL_TEST') !== '1') {
            $this->markTestSkipped('Run explicitly against Nora_ppc_BF08_Test.');
        }

        $this->connection = CvTestDatabase::configure();
        $this->assertSame(22, $this->connection->table('dbo.migrations')->count());
        $this->assertSame(0, CvVersion::query()->count());
        $this->connection->beginTransaction();
        $this->transactionStarted = true;
        $this->service = app(MasterCvManagement::class);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->transactionStarted) {
                $this->connection->rollBack();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_import_is_audited_and_can_reuse_a_file_to_restore_an_earlier_cv(): void
    {
        $admin = $this->actor(UserRole::Admin);
        $staff = $this->actor(UserRole::Staff);
        $first = $this->workbook([
            ['00123', 'Alpha'], ['00123', 'Alpha'], ['00123a', 'Alpha'], ['00123A', 'alpha'],
            ["00\u{00E9}", 'Alpha'], ["00e\u{0301}", 'alpha'], ["00\u{1F600}", "\u{00C9}"],
        ]);
        $preview = $this->service->preview($admin, $first);
        $this->assertSame(0, CvVersion::query()->count());
        $this->assertSame(7, $preview->inputRows);
        $this->assertSame(6, $preview->inputProducts);
        $this->assertSame(1, $preview->duplicates);
        $this->assertSame('duplicate_same_cv', $preview->warnings[0]['code']);
        $this->assertSame(['new' => 6, 'changed' => 0, 'unchanged' => 0, 'deactivated' => 0], $preview->counts);
        $this->assertSame(0, MasterCv::query()->count());
        $this->assertSame(0, CvMapping::query()->count());
        $this->assertSame(0, CvVersion::query()->count());

        $v1 = $this->service->commit($admin, $first, $preview->confirmation);
        $this->assertSame(1, $v1->VersionNumber);
        $this->assertSame('IMPORT', $v1->SourceType);
        $this->assertSame('fixture.xlsx', $v1->OriginalFileName);
        $this->assertSame($first->fileHash, $v1->FileHash);
        $this->assertSame([$admin->User, 6, 6, 6], [$v1->RegisterUser, $v1->TotalInputProducts, $v1->TotalNewMappings, $v1->TotalActiveMappings]);
        $this->assertSame(3, MasterCv::query()->count());

        $next = $this->workbook([['00123', 'alpha'], ['00123a', 'Alpha'], ['new', 'Alpha']]);
        $v2 = $this->publish($admin, $next);
        $this->assertSame([$v1->Id, 2, 1, 1, 1, 7], [$v2->PreviousVersionId, $v2->VersionNumber, $v2->TotalChangedMappings, $v2->TotalUnchangedMappings, $v2->TotalNewMappings, $v2->TotalActiveMappings]);
        $this->assertSame('Alpha', $this->service->mappingAtVersion($staff, '00123', 1)->masterCv->CvCode);
        $this->assertSame('alpha', $this->service->mappingAtVersion($staff, '00123', 2)->masterCv->CvCode);
        $this->assertSame('alpha', $this->service->mappingAtVersion($staff, '00123A', 2)->masterCv->CvCode);
        $this->assertSame("\u{00C9}", $this->service->mappingAtVersion($staff, "00\u{1F600}", 2)->masterCv->CvCode);
        $this->assertNull($this->service->mappingAtVersion($staff, '123', 2));

        $noChange = $this->service->preview($admin, $next);
        $this->assertSame(3, $noChange->counts['unchanged']);
        $this->assertNull($this->service->commit($admin, $next, $noChange->confirmation));
        $this->assertSame(2, CvVersion::query()->count());

        $v3 = $this->publish($admin, $first);
        $this->assertSame(3, $v3->VersionNumber);
        $this->assertSame($v1->FileHash, $v3->FileHash);
        $this->assertSame('Alpha', $this->service->mappingAtVersion($staff, '00123', 3)->masterCv->CvCode);
        $history = $this->service->history($staff, '00123')->all();
        $this->assertSame(['Alpha', 'alpha', 'Alpha'], array_map(fn (CvMapping $m): string => $m->masterCv->CvCode, $history));
        $this->assertSame([$v2->Id, $v3->Id, null], array_map(fn (CvMapping $m): ?int => $m->ToVersionId, $history));
        $this->assertSame($admin->User, $history[0]->RegisterUser);
        $this->assertSame($admin->User, $history[0]->UpdateUser);
        $this->assertSame('UTC', $history[0]->RegisterDate->getTimezone()->getName());
        $this->assertNull($history[2]->UpdateUser);
        $this->assertSame(7, CvMapping::query()->whereNull('ToVersionId')->count());
        $this->assertSame(9, CvMapping::query()->count());
        $this->assertSame(3, MasterCv::query()->count());
    }

    public function test_manual_changes_deactivation_and_reactivation_preserve_the_gap(): void
    {
        $admin = $this->actor(UserRole::Admin);
        $this->publish($admin, CvChangeSet::manual(CvOperation::Create, '0007', 'C-1'));
        $v2 = $this->publish($admin, CvChangeSet::manual(CvOperation::Update, '0007', 'C-2'));
        $this->assertSame('MANUAL', $v2->SourceType);
        $v3 = $this->publish($admin, CvChangeSet::manual(CvOperation::Correction, '0007', 'C-1', 'Audited correction'));
        $this->assertSame('CORRECTION', $v3->SourceType);
        $this->assertSame('Audited correction', $v3->ChangeReason);

        $deactivate = CvChangeSet::manual(CvOperation::Deactivation, '0007', null, 'Source retired');
        $v4 = $this->publish($admin, $deactivate);
        $this->assertSame('DEACTIVATION', $v4->SourceType);
        $this->assertSame([1, 0], [$v4->TotalDeactivatedMappings, $v4->TotalActiveMappings]);
        $this->assertNull($this->service->mappingAtVersion($admin, '0007', 4));
        $this->assertSame('invalid_operation', $this->service->preview($admin, CvChangeSet::manual(CvOperation::Create, '0007', 'C-1'))->errors[0]['code']);

        $v5 = $this->publish($admin, CvChangeSet::manual(CvOperation::Reactivate, '0007', 'C-1'));
        $this->assertSame(1, $v5->TotalNewMappings);
        $this->assertSame('C-1', $this->service->mappingAtVersion($admin, '0007', 5)->masterCv->CvCode);
        $this->assertCount(4, $this->service->history($admin, '0007'));
        $this->assertSame(2, MasterCv::query()->count());

        $this->expectException(InvalidArgumentException::class);
        CvChangeSet::manual(CvOperation::Deactivation, '0007', null, "\u{3000}");
    }

    public function test_invalid_input_and_changed_preview_cannot_be_committed(): void
    {
        $admin = $this->actor(UserRole::Admin);
        $invalid = $this->workbook([['01', 'A'], ['01', 'B'], ['02', 'C']]);
        $preview = $this->service->preview($admin, $invalid);
        $this->assertSame('duplicate_conflict', $preview->errors[0]['code']);
        $this->expectFailure(ValidationException::class, fn () => $this->service->commit($admin, $invalid, $preview->confirmation));
        $this->assertSame(0, CvVersion::query()->count());

        $this->publish($admin, CvChangeSet::manual(CvOperation::Create, '01', 'A'));
        $planned = $this->workbook([['01', 'B']]);
        $preview = $this->service->preview($admin, $planned);
        $this->assertSame([], $preview->changes);
        $this->assertNull($preview->previousCv);
        $this->publish($admin, CvChangeSet::manual(CvOperation::Update, '01', 'C'));
        try {
            $this->service->commit($admin, $planned, $preview->confirmation);
            $this->fail('A stale preview was committed.');
        } catch (CvPreviewChanged $stale) {
            $this->assertNotSame($preview->confirmation, $stale->preview->confirmation);
            $this->assertSame(1, $stale->preview->counts['changed']);
            $this->assertSame('C', $this->service->mappingAtVersion($admin, '01', 2)->masterCv->CvCode);
            $this->assertSame(2, CvVersion::query()->count());
        }
        $this->publish($admin, CvChangeSet::manual(CvOperation::Create, 'unrelated', 'A'));
        $published = $this->service->commit($admin, $planned, $stale->preview->confirmation);
        $this->assertSame(4, $published->VersionNumber);
        $this->assertSame('B', $this->service->mappingAtVersion($admin, '01', 4)->masterCv->CvCode);
    }

    public function test_role_authorization_and_super_admin_rebinding_are_enforced_and_audited(): void
    {
        $admin = $this->actor(UserRole::Admin);
        $staff = $this->actor(UserRole::Staff);
        $super = $this->actor(UserRole::SuperAdmin);
        $change = CvChangeSet::manual(CvOperation::Create, '00', 'CV');
        $preview = $this->service->preview($admin, $change);
        $this->expectFailure(AuthorizationException::class, fn () => $this->service->preview($staff, $change));
        $this->expectFailure(AuthorizationException::class, fn () => $this->service->commit($staff, $change, $preview->confirmation));
        $this->expectFailure(CvPreviewChanged::class, fn () => $this->service->commit($super, $change, $preview->confirmation));
        $version = $this->service->commit($admin, $change, $preview->confirmation);
        $this->assertCount(1, $this->service->history($staff, '00'));

        $snapshot = app(AuditService::class)->runWithContext(new AuditContext($super->User), fn () => SnapshotVersion::factory()->create());
        $this->expectFailure(AuthorizationException::class, fn () => $this->service->rebind($admin, $snapshot->Id, null, 1, 'Correction reason'));
        $this->expectFailure(InvalidArgumentException::class, fn () => $this->service->rebind($super, $snapshot->Id, null, 1, ''));
        $first = $this->service->rebind($super, $snapshot->Id, null, 1, 'Historical correction');
        $this->assertSame([$version->Id, $super->User], [$first->NewCvVersionId, $first->RegisterUser]);
        $this->assertSame($version->Id, $snapshot->fresh()->CvVersionId);
        $this->expectFailure(ValidationException::class, fn () => $this->service->rebind($super, $snapshot->Id, null, 1, 'Stale confirmation'));
        $second = $this->service->rebind($super, $snapshot->Id, $version->Id, null, 'Remove erroneous binding');
        $this->assertSame($version->Id, $second->PreviousCvVersionId);
        $this->assertNull($snapshot->fresh()->CvVersionId);
        $this->assertSame($super->User, $snapshot->fresh()->UpdateUser);
        $this->assertSame(2, SnapshotCvBindingChange::query()->count());

        app(AuditService::class)->runWithContext(new AuditContext($super->User), fn () => $admin->forceFill(['IsActive' => false])->save());
        $this->expectFailure(AuthorizationException::class, fn () => $this->service->preview($admin, $change));
    }

    public function test_failed_publication_rolls_back_the_version_codes_and_mapping_changes(): void
    {
        $admin = $this->actor(UserRole::Admin);
        $this->publish($admin, CvChangeSet::manual(CvOperation::Create, '01', 'A'));
        $change = CvChangeSet::correctProduct(CvMapping::query()->sole()->Id, '01', '02', 'B', 'Perbaiki nomor produk');
        $preview = $this->service->preview($admin, $change);
        $armed = true;
        $this->connection->listen(function (QueryExecuted $event) use (&$armed): void {
            if ($armed && str_starts_with(strtolower($event->sql), 'insert into [dbo].[cvmappings]')) {
                $armed = false;
                throw new RuntimeException('Injected failure after mapping insert.');
            }
        });
        try {
            $this->service->commit($admin, $change, $preview->confirmation);
            $this->fail('Expected injected publication failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected failure after mapping insert.', $exception->getMessage());
        }
        $this->assertSame(1, CvVersion::query()->count());
        $this->assertSame(1, MasterCv::query()->count());
        $this->assertSame(1, CvMapping::query()->count());
        $this->assertSame('A', $this->service->mappingAtVersion($admin, '01', 1)->masterCv->CvCode);
        $this->assertNull(CvMapping::query()->sole()->ToVersionId);
        $this->assertNull(CvMapping::query()->sole()->UpdateUser);
        $this->assertSame(2, $this->service->commit($admin, $change, $preview->confirmation)->VersionNumber);
        $this->assertNull($this->service->mappingAtVersion($admin, '01', 2));
        $this->assertSame('B', $this->service->mappingAtVersion($admin, '02', 2)->masterCv->CvCode);
    }

    #[DataProvider('volumes')]
    public function test_bulk_initial_and_incremental_imports_keep_the_same_active_set(int $size, bool $full): void
    {
        $actor = $this->actor(UserRole::Admin);
        $phase = null;
        $queries = [];
        $maxBindings = 0;
        $this->connection->listen(function (QueryExecuted $event) use (&$phase, &$queries, &$maxBindings): void {
            if ($phase !== null) {
                $queries[$phase] = ($queries[$phase] ?? 0) + 1;
                $maxBindings = max($maxBindings, count($event->bindings));
            }
        });
        $measurements = [];
        $measure = function (string $name, Closure $operation) use (&$phase, &$queries, &$measurements): mixed {
            $phase = $name;
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage(false);
            $start = hrtime(true);
            try {
                return $operation();
            } finally {
                $peak = memory_get_peak_usage(false);
                $measurements[$name] = [
                    'ms' => round((hrtime(true) - $start) / 1_000_000, 2),
                    'peak_mib' => round($peak / 1048576, 2),
                    'extra_peak_mib' => round(($peak - $before) / 1048576, 2),
                    'queries' => $queries[$name] ?? 0,
                ];
                $phase = null;
            }
        };

        $changed = intdiv($size, 10);
        $seed = [];
        $update = [];
        for ($i = 0; $i < $size; $i++) {
            $product = '00P'.$i;
            $seed[] = [$product, 'Code-'.($i % 100)];
            if ($full || $i < $changed) {
                $update[] = [$product, ($i < $changed ? 'code-' : 'Code-').($i % 100)];
            }
        }

        $file = $this->makeBenchmarkWorkbook($seed);
        unset($seed);
        try {
            $initial = $measure('initial_reader', fn () => $this->readWorkbook($file));
            $preview = $measure('initial_preview', fn () => $this->service->preview($actor, $initial));
            $first = $measure('initial_commit', fn () => $this->service->commit($actor, $initial, $preview->confirmation));
        } finally {
            unlink($file);
        }
        $this->assertSame($size, $first->TotalActiveMappings);
        unset($initial, $preview);

        $file = $this->makeBenchmarkWorkbook($update);
        unset($update);
        try {
            $incoming = $measure('update_reader', fn () => $this->readWorkbook($file));
            $preview = $measure('update_preview', fn () => $this->service->preview($actor, $incoming));
            $second = $measure('update_commit', fn () => $this->service->commit($actor, $incoming, $preview->confirmation));
        } finally {
            unlink($file);
        }

        $this->assertSame($changed, $second->TotalChangedMappings);
        $this->assertSame($full ? $size - $changed : 0, $second->TotalUnchangedMappings);
        $this->assertSame($full ? $size : $changed, $second->TotalInputProducts);
        $this->assertSame($size, $second->TotalActiveMappings);
        $this->assertSame($size, CvMapping::query()->whereNull('ToVersionId')->count());
        $this->assertSame($changed, CvMapping::query()->whereNotNull('ToVersionId')->count());
        $this->assertSame($size + $changed, CvMapping::query()->count());
        $this->assertSame(200, MasterCv::query()->count());
        $this->assertLessThanOrEqual(AuditService::MAX_BINDINGS, $maxBindings);
        $this->assertLessThan(160, $queries['initial_commit']);
        $this->assertLessThan(50, $queries['update_commit']);

        if (getenv('NORA_BF08_PERF_REPORT') === '1') {
            fwrite(STDOUT, "\nCV_PERF ".json_encode(['size' => $size, 'mode' => $full ? 'full' : 'partial', 'max_bindings' => $maxBindings, 'phases' => $measurements], JSON_THROW_ON_ERROR)."\n");
        }
    }

    public static function volumes(): iterable
    {
        yield '2k full' => [2000, true];
        yield '2k partial' => [2000, false];
        yield '20k full' => [20000, true];
        yield '20k partial' => [20000, false];
    }

    private function publish(User $actor, CvChangeSet $change): CvVersion
    {
        $preview = $this->service->preview($actor, $change);
        $this->assertSame([], $preview->errors);

        return $this->service->commit($actor, $change, $preview->confirmation);
    }

    private function actor(UserRole $role): User
    {
        return app(AuditService::class)->runWithContext(new AuditContext('bf08-fixture'), fn () => User::factory()->create(['Role' => $role]));
    }

    /** @param list<array{string,string}> $rows */
    private function workbook(array $rows): CvChangeSet
    {
        $file = $this->makeWorkbook($rows);
        try {
            return $this->readWorkbook($file);
        } finally {
            unlink($file);
        }
    }

    private function readWorkbook(string $file): CvChangeSet
    {
        return app(CvWorkbookReader::class)->read($file, 'fixture.xlsx', 'Mapping', 2, 'B', 'E');
    }

    /** @param list<array{string,string}> $rows */
    private function makeWorkbook(array $rows): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Mapping');
        $sheet->setCellValue('B2', 'Product No');
        $sheet->setCellValue('E2', 'CV');
        foreach ($rows as $index => [$product,$cv]) {
            $row = $index + 3;
            $sheet->setCellValueExplicit('B'.$row, $product, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('E'.$row, $cv, DataType::TYPE_STRING);
        }
        $file = tempnam(sys_get_temp_dir(), 'cv-fixture-');
        try {
            (new Xlsx($book))->save($file);
        } finally {
            $book->disconnectWorksheets();
        }

        return $file;
    }

    /** @param list<array{string, string}> $rows */
    private function makeBenchmarkWorkbook(array $rows): string
    {
        $file = tempnam(sys_get_temp_dir(), 'cv-benchmark-');
        $zip = new ZipArchive;
        if ($zip->open($file, ZipArchive::OVERWRITE) !== true) {
            unlink($file);

            throw new RuntimeException('Unable to create the synthetic workbook.');
        }

        // These benchmark codes are ASCII identifiers without XML metacharacters.
        $sheet = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .'<row r="2"><c r="B2" t="inlineStr"><is><t>Product No</t></is></c><c r="E2" t="inlineStr"><is><t>CV</t></is></c></row>';
        foreach ($rows as $index => [$product, $cv]) {
            $row = $index + 3;
            $sheet .= '<row r="'.$row.'"><c r="B'.$row.'" t="inlineStr"><is><t>'.$product.'</t></is></c>'
                .'<c r="E'.$row.'" t="inlineStr"><is><t>'.$cv.'</t></is></c></row>';
        }

        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Mapping" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet.'</sheetData></worksheet>');
        $zip->close();

        return $file;
    }

    /** @param class-string<\Throwable> $expected */
    private function expectFailure(string $expected, Closure $operation): void
    {
        try {
            $operation();
            $this->fail("Expected $expected.");
        } catch (\Throwable $exception) {
            $this->assertInstanceOf($expected, $exception);
        }
    }
}
