<?php

use App\Support\Exports\ExportDataProvider;
use App\Support\Exports\ExportFilter;
use App\Support\Exports\ExportScope;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExportCvFilterTest extends TestCase
{
    protected function setUp(): void
    {
        Validator::swap(new Factory(new Translator(new ArrayLoader, 'en')));
    }

    protected function tearDown(): void
    {
        Validator::clearResolvedInstances();
    }

    private function input(array $extra = []): array
    {
        return array_replace(['customer_ids' => [], 'model_ids' => [], 'start_date' => '2026-01-01',
            'end_date' => '2026-01-31', 'mode' => 'cv', 'cv_ids' => [9, '2']], $extra);
    }

    public function test_multiple_ids_keep_cv_selection_order(): void
    {
        self::assertSame([9, 2], ExportFilter::fromArray($this->input())->values['cv_ids']);
    }

    public static function invalidSelections(): array
    {
        return [[[]], [[1, '1']], [[0]], [[-1]], [[2147483648]], [['1 OR 1=1']], [[null]], [1], [range(1, 1001)]];
    }

    #[DataProvider('invalidSelections')]
    public function test_invalid_selection_is_rejected(mixed $ids): void
    {
        $this->expectException(ValidationException::class);
        ExportFilter::fromArray($this->input(['cv_ids' => $ids]));
    }

    public function test_cv_selection_is_not_allowed_in_other_modes(): void
    {
        $this->expectException(ValidationException::class);
        ExportFilter::fromArray($this->input(['mode' => 'all']));
    }

    public function test_legacy_pinned_manifest_remains_readable(): void
    {
        $input = $this->input();
        unset($input['cv_ids']);
        $input['cv_id'] = '9';
        self::assertSame([9], ExportFilter::fromArray($input)->values['cv_ids']);
    }

    public function test_scope_uses_membership_and_snapshot_version_interval_without_connecting(): void
    {
        DB::swap(new SqlServerConnection(static fn () => throw new LogicException('Database access forbidden')));
        $sql = ExportScope::identities(ExportFilter::fromArray($this->input())->values)->toSql();
        self::assertStringContainsString('[mapping].[CvId] in (9, 2)', $sql);
        self::assertStringContainsString('[bound].[Id] = [v].[CvVersionId]', $sql);
        self::assertStringContainsString('[opened].[VersionNumber] <= [bound].[VersionNumber]', $sql);
        self::assertStringContainsString('[closed].[VersionNumber] > [bound].[VersionNumber]', $sql);
    }

    public function test_provider_filters_pinned_mapping_using_exists_not_a_multi_cv_join(): void
    {
        $sql = (new ReflectionMethod(ExportDataProvider::class, 'sql'))->invoke(new ExportDataProvider);
        self::assertStringContainsString('bound.Id = i.CvVersionId', $sql);
        self::assertStringContainsString('EXISTS (SELECT 1 FROM #ExportCvs selectedCv', $sql);
        self::assertSame(
                1,
                preg_match_all('/\bJOIN\s+#ExportCvs\b/i', $sql)
            );

            self::assertStringContainsString(
                'LEFT JOIN #ExportCvs selectedCv ON @mode =',
                $sql
            );

            self::assertStringContainsString(
                'CREATE UNIQUE CLUSTERED INDEX IX_ExportCvs ON #ExportCvs(Id)',
                $sql
        );
        self::assertStringContainsString('INTO #ExportActual', $sql);
        self::assertStringNotContainsString('CursorPosition', $sql);
    }
}
