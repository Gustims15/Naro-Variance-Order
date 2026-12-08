<?php

namespace Tests\Feature;

use App\Models\CvMapping;
use App\Models\CvVersion;
use App\Models\MasterCv;
use App\Models\SnapshotCvBindingChange;
use App\Models\SnapshotProduct;
use App\Models\SnapshotVersion;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\Cv\CvIdentifier;
use App\Support\Cv\CvVersionLock;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CvTestDatabase;

class CvVersioningTest extends TestCase
{
    public function test_workbook_identifiers_preserve_original_text(): void
    {
        $workbook = new Spreadsheet;
        $sheet = $workbook->getActiveSheet();
        $sheet->setCellValueExplicit('A1', "\u{3000}00Ab\u{00E9}\u{00A0}", DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('A2', "e\u{0301}", DataType::TYPE_STRING);
        $sheet->setCellValue('A3', '=1+1');
        $sheet->setCellValue('A4', 123);
        $sheet->getStyle('A4')->getNumberFormat()->setFormatCode('00000');

        $file = tempnam(sys_get_temp_dir(), 'bf08-xlsx-');
        try {
            (new Xlsx($workbook))->save($file);
            $loaded = IOFactory::createReader('Xlsx')->load($file);
            $sheet = $loaded->getActiveSheet();

            $this->assertSame("00Ab\u{00E9}", CvIdentifier::productNo(CvIdentifier::excelText($sheet->getCell('A1'))));
            $this->assertSame("e\u{0301}", CvIdentifier::cvCode(CvIdentifier::excelText($sheet->getCell('A2'))));
            foreach (['A3', 'A4'] as $address) {
                try {
                    CvIdentifier::excelText($sheet->getCell($address));
                    $this->fail("Expected Excel cell {$address} to be rejected.");
                } catch (InvalidArgumentException $exception) {
                    $this->assertStringContainsString('plain text', $exception->getMessage());
                }
            }
        } finally {
            unlink($file);
        }
    }

    #[DataProvider('invalidIdentifiers')]
    public function test_identifier_validation(string $invalid): void
    {
        $this->expectException(InvalidArgumentException::class);
        CvIdentifier::cvCode($invalid);
    }

    public static function invalidIdentifiers(): iterable
    {
        yield 'invalid UTF-8' => ["\xff"];
        yield 'C1 control' => ["A\u{0085}B"];
        yield 'NUL' => ["AB\0"];
        yield 'only separators' => [" \u{2007}\u{2028}"];
        yield 'byte overflow' => [str_repeat("\u{00E9}", 26)];
    }

    public function test_live_schema_matches_the_versioning_contract(): void
    {
        $db = $this->database();
        $this->assertSame(23, (int) $db->scalar('SELECT COUNT(*) FROM sys.tables WHERE is_ms_shipped = 0'));
        $columns = $db->select(<<<'SQL'
            SELECT OBJECT_NAME(object_id) AS TableName, COUNT(*) AS ColumnCount
            FROM sys.columns
            WHERE OBJECT_NAME(object_id) IN ('MasterCvs','CvVersions','CvMappings','SnapshotVersions','SnapshotCvBindingChanges')
            GROUP BY object_id
            SQL);
        $this->assertEquals([
            'MasterCvs' => 9, 'CvVersions' => 19, 'CvMappings' => 11,
            'SnapshotVersions' => 17, 'SnapshotCvBindingChanges' => 11,
        ], array_column($columns, 'ColumnCount', 'TableName'));
        $this->assertSame(3, (int) $db->scalar(<<<'SQL'
            SELECT COUNT(*) FROM sys.columns
            WHERE name IN ('CvCode','ProductNo') AND collation_name = 'Latin1_General_100_BIN2_UTF8'
              AND OBJECT_NAME(object_id) IN ('MasterCvs','CvMappings','SnapshotProducts')
            SQL));
        $this->assertSame(0, (int) $db->scalar(<<<'SQL'
            SELECT COUNT(*) FROM sys.foreign_keys
            WHERE delete_referential_action <> 0 OR update_referential_action <> 0 OR is_disabled = 1 OR is_not_trusted = 1
            SQL));
        $this->assertSame(2, (int) $db->scalar(<<<'SQL'
            SELECT COUNT(*) FROM sys.indexes
            WHERE name IN ('UX_CvMappings_ActiveProduct','UX_CvVersions_Previous') AND has_filter = 1 AND is_unique = 1
            SQL));
    }

    public function test_pdo_and_eloquent_preserve_exact_product_identifiers_and_exclusive_ranges(): void
    {
        $this->database();
        $this->withFixtures(function (): void {
            $first = CvVersion::factory()->create();
            $cv = MasterCv::factory()->create(['CvCode' => "\u{00A0}00CV\u{3000}"]);
            $other = MasterCv::factory()->create(['CvCode' => '00cv']);
            $snapshotProduct = SnapshotProduct::factory()->create(['ProductNo' => "\u{00A0}00Ab\u{00E9}\u{3000}"]);
            $this->assertSame("00Ab\u{00E9}", $snapshotProduct->fresh()->ProductNo);
            foreach (["00Ab\u{00E9}", "00ab\u{00E9}", "00Abe\u{0301}", "Ab\u{00E9}", "00\u{1F600}", str_repeat("\u{00E9}", 50)] as $code) {
                CvMapping::factory()->for($first, 'fromVersion')->for($cv, 'masterCv')->create(['ProductNo' => $code]);
                $this->assertSame(1, CvMapping::query()->where('ProductNo', $code)->count());
            }
            $this->assertSame('00CV', $cv->fresh()->CvCode);
            $this->assertSame('00cv', $other->fresh()->CvCode);
            $code = $snapshotProduct->ProductNo;
            $firstMapping = CvMapping::query()->where('ProductNo', $code)->firstOrFail();
            $second = CvVersion::factory()->create();
            $firstMapping->forceFill(['ToVersionId' => $second->Id])->save();
            $replacement = CvMapping::factory()->for($second, 'fromVersion')->for($other, 'masterCv')->create(['ProductNo' => $code]);
            $this->assertSame($first->Id, $second->previousVersion->Id);
            $this->assertSame($firstMapping->Id, CvMapping::query()->atVersion(1)->where('ProductNo', $code)->sole()->Id);
            $this->assertSame($replacement->Id, CvMapping::query()->atVersion(2)->where('ProductNo', $code)->sole()->Id);
            $this->assertSame('verified-bf08', $firstMapping->fresh()->UpdateUser);

            $third = CvVersion::factory()->create(['SourceType' => 'DEACTIVATION', 'ChangeReason' => 'Fixture deactivation']);
            $replacement->forceFill(['ToVersionId' => $third->Id])->save();
            $this->assertFalse(CvMapping::query()->atVersion(3)->where('ProductNo', $code)->exists());
            $fourth = CvVersion::factory()->create();
            $reactivated = CvMapping::factory()->for($fourth, 'fromVersion')->for($cv, 'masterCv')->create(['ProductNo' => $code]);
            $this->assertSame($reactivated->Id, CvMapping::query()->atVersion(4)->where('ProductNo', $code)->sole()->Id);
        });
    }

    public function test_nullable_snapshot_binding_and_audited_correction(): void
    {
        $this->database();
        $this->withFixtures(function (): void {
            $version = CvVersion::factory()->create();
            $snapshot = SnapshotVersion::factory()->create();
            $this->assertNull($snapshot->fresh()->CvVersionId);
            $bound = SnapshotVersion::factory()->for($version, 'cvVersion')->create();
            $this->assertSame($version->Id, $bound->fresh()->cvVersion->Id);
            $first = SnapshotCvBindingChange::factory()->for($snapshot, 'snapshotVersion')->for($version, 'newCvVersion')->create();
            $this->assertNull($first->previousCvVersion);
            $this->assertSame($version->Id, $snapshot->fresh()->cvVersion->Id);
            $second = SnapshotCvBindingChange::factory()->for($snapshot, 'snapshotVersion')->create(['NewCvVersionId' => null]);
            $this->assertSame($version->Id, $second->previousCvVersion->Id);
            $this->assertNull($snapshot->fresh()->CvVersionId);
            $this->assertSame('verified-bf08', $snapshot->fresh()->UpdateUser);
            $this->assertSame(2, $snapshot->cvBindingChanges()->count());
        });
    }

    #[DataProvider('rejectedDatabaseWrites')]
    public function test_sql_guards_rollback_failed_writes(string $scenario, int $sqlError): void
    {
        $db = $this->database();
        $this->assertSame(0, CvVersion::query()->count());
        try {
            $this->withFixtures(function () use ($db, $scenario): void {
                $first = CvVersion::factory()->create();
                $mapping = CvMapping::factory()->for($first, 'fromVersion')->create(['ProductNo' => '00Case']);
                $second = CvVersion::factory()->create();

                match ($scenario) {
                    'predecessor' => CvVersion::factory()->create(['PreviousVersionId' => null]),
                    'sequence' => CvVersion::factory()->create(['VersionNumber' => 4]),
                    'reason' => CvVersion::factory()->create(['SourceType' => 'CORRECTION', 'ChangeReason' => "\u{00A0}"]),
                    'source' => CvVersion::factory()->create(['SourceType' => 'import']),
                    'counters' => CvVersion::factory()->create(['TotalInputProducts' => -1]),
                    'hash' => CvVersion::factory()->create(['FileHash' => 'a']),
                    'overlap' => $this->insertOverlappingRange($mapping, $second),
                    'duplicate' => CvMapping::factory()->for($second, 'fromVersion')->create(['ProductNo' => '00Case']),
                    'range' => $db->table('dbo.CvMappings')->where('Id', $mapping->Id)->update(['ToVersionId' => $first->Id]),
                    'rewrite' => $db->table('dbo.CvMappings')->where('Id', $mapping->Id)->update(['ProductNo' => 'other']),
                    'registration' => $db->table('dbo.CvMappings')->where('Id', $mapping->Id)->update([
                        'ToVersionId' => $second->Id,
                        'RegisterUser' => 'VERIFIED-BF08',
                        'UpdateUser' => 'verified-bf08',
                        'UpdateDate' => '2026-12-08T00:00:00',
                    ]),
                    'delete' => $db->table('dbo.CvMappings')->where('Id', $mapping->Id)->delete(),
                    'code' => $db->table('dbo.MasterCvs')->where('Id', $mapping->CvId)->update(['CvCode' => 'other']),
                    'padding' => $db->table('dbo.MasterCvs')->insert(['CvCode' => "AB\u{3000}", 'RegisterUser' => 'fixture']),
                    'bytes' => $db->table('dbo.MasterCvs')->insert(['CvCode' => str_repeat("\u{00E9}", 26), 'RegisterUser' => 'fixture']),
                    'orphan' => $db->table('dbo.SnapshotVersions')->where('Id', SnapshotVersion::factory()->create()->Id)
                        ->update(['CvVersionId' => 2147483647]),
                    'rebind' => $db->table('dbo.SnapshotVersions')->where('Id', SnapshotVersion::factory()->create()->Id)
                        ->update(['CvVersionId' => $second->Id]),
                    'stale' => SnapshotCvBindingChange::factory()->create(['PreviousCvVersionId' => $second->Id, 'NewCvVersionId' => $first->Id]),
                    'history' => $db->table('dbo.SnapshotCvBindingChanges')
                        ->where('Id', SnapshotCvBindingChange::factory()->create()->Id)
                        ->update(['ChangeReason' => 'rewrite']),
                    'down' => (require database_path('migrations/2026_12_08_054156_add_cv_versioning.php'))->down(),
                };
            });
            $this->fail("Expected SQL to reject {$scenario}.");
        } catch (QueryException $exception) {
            $this->assertSame($sqlError, (int) $exception->errorInfo[1], $exception->getMessage());
        }
        $this->assertSame(0, CvVersion::query()->count());
        $this->assertSame(0, CvMapping::query()->count());
        $this->assertSame(0, SnapshotCvBindingChange::query()->count());
    }

    private function insertOverlappingRange(CvMapping $mapping, CvVersion $overlappingStart): void
    {
        $end = CvVersion::factory()->create();
        $mapping->forceFill(['ToVersionId' => $end->Id])->save();

        CvMapping::factory()->for($overlappingStart, 'fromVersion')->create([
            'ProductNo' => $mapping->ProductNo, 'ToVersionId' => $end->Id,
        ]);
    }

    public static function rejectedDatabaseWrites(): iterable
    {
        foreach ([
            'predecessor' => 51085, 'sequence' => 51085, 'reason' => 547, 'source' => 547, 'counters' => 547, 'hash' => 547,
            'overlap' => 51089, 'duplicate' => 2601, 'range' => 51088, 'rewrite' => 51088, 'registration' => 51088, 'delete' => 51088,
            'code' => 51081, 'padding' => 547, 'bytes' => 2628, 'orphan' => 547, 'rebind' => 51091,
            'stale' => 51095, 'history' => 51092, 'down' => 51096,
        ] as $scenario => $error) {
            yield $scenario => [$scenario, $error];
        }
    }

    public function test_two_sql_server_sessions_contend_on_first_version_updates_and_order_binding(): void
    {
        $writer = $this->database();
        config(['database.connections.bf08_contender' => $writer->getConfig()]);
        $contender = DB::connection('bf08_contender');
        CvTestDatabase::verify($contender);
        $this->assertNotSame((int) $writer->scalar('SELECT @@SPID'), (int) $contender->scalar('SELECT @@SPID'));
        try {
            $this->withFixtures(function () use ($contender): void {
                $first = CvVersion::factory()->create();
                $mapping = CvMapping::factory()->for($first, 'fromVersion')->create();
                $this->assertLockTimesOut($contender, exclusive: true);

                $next = CvVersion::factory()->create();
                $mapping->forceFill(['ToVersionId' => $next->Id])->save();
                $this->assertLockTimesOut($contender, exclusive: true);
                $this->assertLockTimesOut($contender, exclusive: false);
            });
            $contender->beginTransaction();
            try {
                CvVersionLock::acquire($contender, exclusive: true);
                $this->assertSame(0, $contender->table('dbo.CvVersions')->count());
                $this->assertSame(0, $contender->table('dbo.CvMappings')->count());
            } finally {
                $contender->rollBack();
            }
        } finally {
            DB::purge('bf08_contender');
        }
    }

    private function assertLockTimesOut(Connection $connection, bool $exclusive): void
    {
        try {
            $connection->transaction(fn () => CvVersionLock::acquire($connection, $exclusive, 150));
            $this->fail('The concurrent connection unexpectedly acquired the CV lock.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Could not acquire the CV version transaction lock.', $exception->getMessage());
        }
    }

    private function database(): Connection
    {
        if (getenv('NORA_BF08_SQL_TEST') !== '1') {
            $this->markTestSkipped('Run explicitly against Nora_ppc_BF08_Test.');
        }

        return CvTestDatabase::configure();
    }

    private function withFixtures(callable $operation): void
    {
        $connection = DB::connection();
        CvTestDatabase::verify($connection);
        $connection->beginTransaction();
        try {
            CvVersionLock::acquire($connection, exclusive: true);
            app(AuditService::class)->runWithContext(new AuditContext('verified-bf08'), $operation);
        } finally {
            $connection->rollBack();
        }
    }
}
