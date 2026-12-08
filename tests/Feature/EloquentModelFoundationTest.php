<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\CarModel;
use App\Models\Customer;
use App\Models\CvMapping;
use App\Models\CvVersion;
use App\Models\ExportRequest;
use App\Models\ImportBatch;
use App\Models\ImportValidation;
use App\Models\MasterCv;
use App\Models\Snapshot;
use App\Models\SnapshotCvBindingChange;
use App\Models\SnapshotOrderDetail;
use App\Models\SnapshotPeriod;
use App\Models\SnapshotProduct;
use App\Models\SnapshotVersion;
use App\Models\SnapshotWorksheet;
use App\Models\User;
use App\Models\VarianceDetail;
use App\Models\VarianceResult;
use App\Models\VarianceRun;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\Cv\CvVersionLock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CvTestDatabase;

class EloquentModelFoundationTest extends TestCase
{
    /** @return iterable<string, array{class-string<Model>, string}> */
    public static function modelMappings(): iterable
    {
        yield 'User' => [User::class, 'dbo.Users'];
        yield 'Customer' => [Customer::class, 'dbo.Customers'];
        yield 'CarModel' => [CarModel::class, 'dbo.CarModels'];
        yield 'MasterCv' => [MasterCv::class, 'dbo.MasterCvs'];
        yield 'CvVersion' => [CvVersion::class, 'dbo.CvVersions'];
        yield 'CvMapping' => [CvMapping::class, 'dbo.CvMappings'];
        yield 'ImportBatch' => [ImportBatch::class, 'dbo.ImportBatches'];
        yield 'ImportValidation' => [ImportValidation::class, 'dbo.ImportValidations'];
        yield 'Snapshot' => [Snapshot::class, 'dbo.Snapshots'];
        yield 'SnapshotVersion' => [SnapshotVersion::class, 'dbo.SnapshotVersions'];
        yield 'SnapshotCvBindingChange' => [SnapshotCvBindingChange::class, 'dbo.SnapshotCvBindingChanges'];
        yield 'SnapshotWorksheet' => [SnapshotWorksheet::class, 'dbo.SnapshotWorksheets'];
        yield 'SnapshotProduct' => [SnapshotProduct::class, 'dbo.SnapshotProducts'];
        yield 'SnapshotPeriod' => [SnapshotPeriod::class, 'dbo.SnapshotPeriods'];
        yield 'SnapshotOrderDetail' => [SnapshotOrderDetail::class, 'dbo.SnapshotOrderDetails'];
        yield 'VarianceRun' => [VarianceRun::class, 'dbo.VarianceRuns'];
        yield 'VarianceResult' => [VarianceResult::class, 'dbo.VarianceResults'];
        yield 'VarianceDetail' => [VarianceDetail::class, 'dbo.VarianceDetails'];
        yield 'ExportRequest' => [ExportRequest::class, 'dbo.ExportRequests'];
        yield 'ActivityLog' => [ActivityLog::class, 'dbo.ActivityLogs'];
    }

    /** @param class-string<Model> $modelClass */
    #[DataProvider('modelMappings')]
    public function test_models_use_the_business_column_conventions(string $modelClass, string $table): void
    {
        $model = new $modelClass;
        $this->assertSame($table, $model->getTable());
        $this->assertSame('Id', $model->getKeyName());
        $this->assertSame('int', $model->getKeyType());
        $this->assertTrue($model->getIncrementing());
        $this->assertFalse($model->usesTimestamps());
        $this->assertSame('immutable_datetime', $model->getCasts()['RegisterDate']);
        $this->assertSame('immutable_datetime', $model->getCasts()['UpdateDate']);

        foreach (['Id', 'User', 'Role', 'Password', 'IsActive', 'Status', 'UserId',
            'RegisterDate', 'RegisterUser', 'RegisterPc', 'UpdateDate', 'UpdateUser', 'UpdatePc'] as $attribute) {
            $this->assertFalse($model->isFillable($attribute), "{$modelClass} exposes {$attribute}");
        }
    }

    /** @return iterable<string, array{class-string<Model>, string, class-string<Model>, string, class-string}> */
    public static function relationships(): iterable
    {
        yield 'User.activityLogs' => [User::class, 'activityLogs', ActivityLog::class, 'UserId', HasMany::class];
        yield 'User.importBatches' => [User::class, 'importBatches', ImportBatch::class, 'UserId', HasMany::class];
        yield 'User.exportRequests' => [User::class, 'exportRequests', ExportRequest::class, 'UserId', HasMany::class];
        yield 'Customer.carModels' => [Customer::class, 'carModels', CarModel::class, 'CustomerId', HasMany::class];
        yield 'Customer.importBatches' => [Customer::class, 'importBatches', ImportBatch::class, 'CustomerId', HasMany::class];
        yield 'Customer.snapshots' => [Customer::class, 'snapshots', Snapshot::class, 'CustomerId', HasMany::class];
        yield 'Customer.exportRequests' => [Customer::class, 'exportRequests', ExportRequest::class, 'CustomerId', HasMany::class];
        yield 'CarModel.customer' => [CarModel::class, 'customer', Customer::class, 'CustomerId', BelongsTo::class];
        yield 'CarModel.snapshotWorksheets' => [CarModel::class, 'snapshotWorksheets', SnapshotWorksheet::class, 'CarModelId', HasMany::class];
        yield 'MasterCv.cvMappings' => [MasterCv::class, 'cvMappings', CvMapping::class, 'CvId', HasMany::class];
        yield 'CvMapping.masterCv' => [CvMapping::class, 'masterCv', MasterCv::class, 'CvId', BelongsTo::class];
        yield 'CvMapping.fromVersion' => [CvMapping::class, 'fromVersion', CvVersion::class, 'FromVersionId', BelongsTo::class];
        yield 'CvMapping.toVersion' => [CvMapping::class, 'toVersion', CvVersion::class, 'ToVersionId', BelongsTo::class];
        yield 'CvVersion.previousVersion' => [CvVersion::class, 'previousVersion', CvVersion::class, 'PreviousVersionId', BelongsTo::class];
        yield 'CvVersion.openedMappings' => [CvVersion::class, 'openedMappings', CvMapping::class, 'FromVersionId', HasMany::class];
        yield 'CvVersion.closedMappings' => [CvVersion::class, 'closedMappings', CvMapping::class, 'ToVersionId', HasMany::class];
        yield 'CvVersion.snapshotVersions' => [CvVersion::class, 'snapshotVersions', SnapshotVersion::class, 'CvVersionId', HasMany::class];
        yield 'SnapshotVersion.cvVersion' => [SnapshotVersion::class, 'cvVersion', CvVersion::class, 'CvVersionId', BelongsTo::class];
        yield 'SnapshotVersion.cvBindingChanges' => [SnapshotVersion::class, 'cvBindingChanges', SnapshotCvBindingChange::class, 'SnapshotVersionId', HasMany::class];
        yield 'SnapshotCvBindingChange.snapshotVersion' => [SnapshotCvBindingChange::class, 'snapshotVersion', SnapshotVersion::class, 'SnapshotVersionId', BelongsTo::class];
        yield 'SnapshotCvBindingChange.previousCvVersion' => [SnapshotCvBindingChange::class, 'previousCvVersion', CvVersion::class, 'PreviousCvVersionId', BelongsTo::class];
        yield 'SnapshotCvBindingChange.newCvVersion' => [SnapshotCvBindingChange::class, 'newCvVersion', CvVersion::class, 'NewCvVersionId', BelongsTo::class];
        yield 'ImportBatch.customer' => [ImportBatch::class, 'customer', Customer::class, 'CustomerId', BelongsTo::class];
        yield 'ImportBatch.user' => [ImportBatch::class, 'user', User::class, 'UserId', BelongsTo::class];
        yield 'ImportBatch.targetSnapshot' => [ImportBatch::class, 'targetSnapshot', Snapshot::class, 'TargetSnapshotId', BelongsTo::class];
        yield 'ImportBatch.validations' => [ImportBatch::class, 'validations', ImportValidation::class, 'ImportBatchId', HasMany::class];
        yield 'ImportBatch.snapshotVersion' => [ImportBatch::class, 'snapshotVersion', SnapshotVersion::class, 'ImportBatchId', HasOne::class];
        yield 'ImportValidation.importBatch' => [ImportValidation::class, 'importBatch', ImportBatch::class, 'ImportBatchId', BelongsTo::class];
        yield 'Snapshot.customer' => [Snapshot::class, 'customer', Customer::class, 'CustomerId', BelongsTo::class];
        yield 'Snapshot.versions' => [Snapshot::class, 'versions', SnapshotVersion::class, 'SnapshotId', HasMany::class];
        yield 'Snapshot.targetedByImportBatches' => [Snapshot::class, 'targetedByImportBatches', ImportBatch::class, 'TargetSnapshotId', HasMany::class];
        yield 'SnapshotVersion.snapshot' => [SnapshotVersion::class, 'snapshot', Snapshot::class, 'SnapshotId', BelongsTo::class];
        yield 'SnapshotVersion.importBatch' => [SnapshotVersion::class, 'importBatch', ImportBatch::class, 'ImportBatchId', BelongsTo::class];
        yield 'SnapshotVersion.worksheets' => [SnapshotVersion::class, 'worksheets', SnapshotWorksheet::class, 'SnapshotVersionId', HasMany::class];
        yield 'SnapshotVersion.previousVarianceRuns' => [SnapshotVersion::class, 'previousVarianceRuns', VarianceRun::class, 'PreviousVersionId', HasMany::class];
        yield 'SnapshotVersion.latestVarianceRuns' => [SnapshotVersion::class, 'latestVarianceRuns', VarianceRun::class, 'LatestVersionId', HasMany::class];
        yield 'SnapshotWorksheet.snapshotVersion' => [SnapshotWorksheet::class, 'snapshotVersion', SnapshotVersion::class, 'SnapshotVersionId', BelongsTo::class];
        yield 'SnapshotWorksheet.carModel' => [SnapshotWorksheet::class, 'carModel', CarModel::class, 'CarModelId', BelongsTo::class];
        yield 'SnapshotWorksheet.products' => [SnapshotWorksheet::class, 'products', SnapshotProduct::class, 'SnapshotWorksheetId', HasMany::class];
        yield 'SnapshotWorksheet.periods' => [SnapshotWorksheet::class, 'periods', SnapshotPeriod::class, 'SnapshotWorksheetId', HasMany::class];
        yield 'SnapshotProduct.snapshotWorksheet' => [SnapshotProduct::class, 'snapshotWorksheet', SnapshotWorksheet::class, 'SnapshotWorksheetId', BelongsTo::class];
        yield 'SnapshotProduct.duplicateOf' => [SnapshotProduct::class, 'duplicateOf', SnapshotProduct::class, 'DuplicateOfProductId', BelongsTo::class];
        yield 'SnapshotProduct.duplicates' => [SnapshotProduct::class, 'duplicates', SnapshotProduct::class, 'DuplicateOfProductId', HasMany::class];
        yield 'SnapshotProduct.orderDetails' => [SnapshotProduct::class, 'orderDetails', SnapshotOrderDetail::class, 'SnapshotProductId', HasMany::class];
        yield 'SnapshotProduct.previousVarianceResults' => [SnapshotProduct::class, 'previousVarianceResults', VarianceResult::class, 'PreviousProductId', HasMany::class];
        yield 'SnapshotProduct.latestVarianceResults' => [SnapshotProduct::class, 'latestVarianceResults', VarianceResult::class, 'LatestProductId', HasMany::class];
        yield 'SnapshotPeriod.snapshotWorksheet' => [SnapshotPeriod::class, 'snapshotWorksheet', SnapshotWorksheet::class, 'SnapshotWorksheetId', BelongsTo::class];
        yield 'SnapshotPeriod.orderDetails' => [SnapshotPeriod::class, 'orderDetails', SnapshotOrderDetail::class, 'SnapshotPeriodId', HasMany::class];
        yield 'SnapshotOrderDetail.snapshotProduct' => [SnapshotOrderDetail::class, 'snapshotProduct', SnapshotProduct::class, 'SnapshotProductId', BelongsTo::class];
        yield 'SnapshotOrderDetail.snapshotPeriod' => [SnapshotOrderDetail::class, 'snapshotPeriod', SnapshotPeriod::class, 'SnapshotPeriodId', BelongsTo::class];
        yield 'SnapshotOrderDetail.previousVarianceDetails' => [SnapshotOrderDetail::class, 'previousVarianceDetails', VarianceDetail::class, 'PreviousOrderDetailId', HasMany::class];
        yield 'SnapshotOrderDetail.latestVarianceDetails' => [SnapshotOrderDetail::class, 'latestVarianceDetails', VarianceDetail::class, 'LatestOrderDetailId', HasMany::class];
        yield 'VarianceRun.previousVersion' => [VarianceRun::class, 'previousVersion', SnapshotVersion::class, 'PreviousVersionId', BelongsTo::class];
        yield 'VarianceRun.latestVersion' => [VarianceRun::class, 'latestVersion', SnapshotVersion::class, 'LatestVersionId', BelongsTo::class];
        yield 'VarianceRun.results' => [VarianceRun::class, 'results', VarianceResult::class, 'VarianceRunId', HasMany::class];
        yield 'VarianceResult.varianceRun' => [VarianceResult::class, 'varianceRun', VarianceRun::class, 'VarianceRunId', BelongsTo::class];
        yield 'VarianceResult.previousProduct' => [VarianceResult::class, 'previousProduct', SnapshotProduct::class, 'PreviousProductId', BelongsTo::class];
        yield 'VarianceResult.latestProduct' => [VarianceResult::class, 'latestProduct', SnapshotProduct::class, 'LatestProductId', BelongsTo::class];
        yield 'VarianceResult.details' => [VarianceResult::class, 'details', VarianceDetail::class, 'VarianceResultId', HasMany::class];
        yield 'VarianceDetail.varianceResult' => [VarianceDetail::class, 'varianceResult', VarianceResult::class, 'VarianceResultId', BelongsTo::class];
        yield 'VarianceDetail.previousOrderDetail' => [VarianceDetail::class, 'previousOrderDetail', SnapshotOrderDetail::class, 'PreviousOrderDetailId', BelongsTo::class];
        yield 'VarianceDetail.latestOrderDetail' => [VarianceDetail::class, 'latestOrderDetail', SnapshotOrderDetail::class, 'LatestOrderDetailId', BelongsTo::class];
        yield 'ExportRequest.user' => [ExportRequest::class, 'user', User::class, 'UserId', BelongsTo::class];
        yield 'ExportRequest.customer' => [ExportRequest::class, 'customer', Customer::class, 'CustomerId', BelongsTo::class];
        yield 'ActivityLog.actor' => [ActivityLog::class, 'actor', User::class, 'UserId', BelongsTo::class];
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  class-string<Model>  $relatedClass
     * @param  class-string  $relationshipType
     */
    #[DataProvider('relationships')]
    public function test_relationships_use_explicit_pascal_case_keys(
        string $modelClass,
        string $method,
        string $relatedClass,
        string $foreignKey,
        string $relationshipType,
    ): void {
        $relationship = (new $modelClass)->{$method}();
        $this->assertInstanceOf($relationshipType, $relationship);
        $this->assertInstanceOf($relatedClass, $relationship->getRelated());
        $this->assertSame($foreignKey, $relationship->getForeignKeyName());
        $this->assertSame('Id', $relationship instanceof BelongsTo ? $relationship->getOwnerKeyName() : $relationship->getLocalKeyName());
    }

    public function test_sensitive_user_fields_require_explicit_assignment_and_password_is_hidden(): void
    {
        $user = new User;
        $user->fill(['FullName' => 'Fixture', 'Nik' => '000101', 'Password' => 'untrusted', 'Role' => 'Admin', 'IsActive' => true]);

        $this->assertSame(['FullName' => 'Fixture', 'Nik' => '000101'], $user->getAttributes());
        $plainText = bin2hex(random_bytes(16));
        $user->Password = $plainText;

        $this->assertSame('Id', $user->getAuthIdentifierName());
        $this->assertSame('Password', $user->getAuthPasswordName());
        $this->assertTrue(Hash::check($plainText, $user->getAuthPassword()));
        $this->assertArrayNotHasKey('Password', $user->toArray());
        $this->assertArrayNotHasKey('Password', json_decode($user->toJson(), true, 512, JSON_THROW_ON_ERROR));
        $user->setRememberToken('unused');
        $this->assertSame('', $user->getRememberTokenName());
        $this->assertNull($user->getRememberToken());
    }

    public function test_decimal_strings_nullable_values_and_audit_dates(): void
    {
        $detail = (new SnapshotOrderDetail)->newFromBuilder([
            'OriginalQty' => '999999999999999.999',
            'OriginalCum' => null,
            'RegisterDate' => '2026-01-02 03:04:05.000',
            'UpdateDate' => null,
            'RegisterPc' => null,
        ]);

        $this->assertSame('999999999999999.999', $detail->OriginalQty);
        $this->assertNull($detail->OriginalCum);
        $this->assertNull($detail->RegisterPc);
        $this->assertNull($detail->UpdateDate);
        $this->assertInstanceOf(CarbonImmutable::class, $detail->RegisterDate);
        $this->assertSame('UTC', $detail->RegisterDate->getTimezone()->getName());
        $this->assertSame('2026-01-02T03:04:05.000000Z', $detail->toArray()['RegisterDate']);
    }

    public function test_sql_server_clean_baseline_and_model_queries(): void
    {
        if (getenv('NORA_BF08_SQL_TEST') !== '1') {
            $this->markTestSkipped('Run explicitly against Nora_ppc_BF08_Test.');
        }

        $connection = CvTestDatabase::configure();
        $this->assertSame(21, DB::table('dbo.migrations')->count());
        $connection->beginTransaction();
        try {
            CvVersionLock::acquire($connection, exclusive: true);
            app(AuditService::class)->runWithContext(new AuditContext('bf-fixture'), function (): void {
                foreach (self::modelMappings() as [$modelClass, $table]) {
                    $model = new $modelClass;
                    $columns = DB::select(<<<'SQL'
                        SELECT name, TYPE_NAME(user_type_id) AS physical_type, scale
                        FROM sys.columns WHERE object_id = OBJECT_ID(?)
                        SQL, [$table]);
                    $names = array_column($columns, 'name');
                    $this->assertContains('Id', $names);
                    foreach (['RegisterDate', 'RegisterUser', 'RegisterPc', 'UpdateDate', 'UpdateUser', 'UpdatePc'] as $auditColumn) {
                        $this->assertContains($auditColumn, $names);
                    }

                    foreach (['User', 'Role'] as $actorColumn) {
                        $this->assertSame(in_array($modelClass, [User::class, ActivityLog::class], true), in_array($actorColumn, $names, true));
                    }

                    foreach ($columns as $column) {
                        $expected = match ($column->physical_type) {
                            'int', 'bigint' => 'integer',
                            'bit' => 'boolean',
                            'date' => 'immutable_date',
                            'datetime' => 'immutable_datetime',
                            'decimal' => 'decimal:'.$column->scale,
                            default => null,
                        };
                        if ($expected !== null) {
                            $this->assertSame($expected === 'integer' && $column->name === 'Id' ? 'int' : $expected, $model->getCasts()[$column->name] ?? null);
                        }
                    }

                    $record = $modelClass::factory()->create();
                    $reloaded = $modelClass::query()->findOrFail($record->Id);
                    $this->assertSame($record->Id, $reloaded->getKey());
                    $this->assertGreaterThan(0, $reloaded->Id);
                    $this->assertInstanceOf(CarbonImmutable::class, $reloaded->RegisterDate);
                    $this->assertSame('UTC', $reloaded->RegisterDate->getTimezone()->getName());
                    $this->assertSame('bf-fixture', $reloaded->RegisterUser);
                    $this->assertNull($reloaded->RegisterPc);
                    $this->assertNull($reloaded->UpdatePc);
                }

                $this->verifySqlServerRelationshipQueries();
            });
        } finally {
            $connection->rollBack();
        }
    }

    private function verifySqlServerRelationshipQueries(): void
    {
        $user = User::factory()->create(['Nik' => '000900001']);
        $customer = Customer::factory()->create();
        $cv = MasterCv::factory()->create(['CvCode' => '0007-A']);
        $historical = CvMapping::factory()->for($cv, 'masterCv')->create(['ProductNo' => '0008-A']);
        $replacementVersion = CvVersion::factory()->create();
        $historical->forceFill(['ToVersionId' => $replacementVersion->Id])->save();
        $active = CvMapping::factory()->for($cv, 'masterCv')->for($replacementVersion, 'fromVersion')
            ->create(['ProductNo' => '0008-A']);
        $cv->load('cvMappings.fromVersion', 'cvMappings.toVersion');
        $this->assertSame('0007-A', $cv->fresh()->CvCode);
        $this->assertSame('000900001', $user->fresh()->Nik);
        $this->assertCount(2, $cv->cvMappings);
        $this->assertNull($cv->cvMappings->find($active->Id)->ToVersionId);
        $this->assertSame($replacementVersion->Id, $cv->cvMappings->find($historical->Id)->toVersion->Id);
        $this->assertSame($replacementVersion->Id, $cv->cvMappings->find($active->Id)->fromVersion->Id);
        $this->assertSame('0008-A', $active->fresh()->ProductNo);

        $log = ActivityLog::factory()->for($user, 'actor')->create(['OldValues' => ['product' => '0008-A']]);
        $export = ExportRequest::factory()->for($user, 'user')->for($customer, 'customer')
            ->create(['FilterParameters' => ['codes' => ['0008-A']], 'SourceReferences' => ['cv' => '0007-A']]);
        $this->assertSame($user->Id, $log->fresh(['actor'])->actor->Id);
        $this->assertSame(['product' => '0008-A'], $log->fresh()->OldValues);
        $this->assertNull($log->fresh()->NewValues);
        $this->assertSame($user->Id, $export->fresh(['user'])->user->Id);
        $this->assertSame(['codes' => ['0008-A']], $export->fresh()->FilterParameters);
        $this->assertSame(['cv' => '0007-A'], $export->fresh()->SourceReferences);

        $snapshot = Snapshot::factory()->for($customer, 'customer')->create();
        $previous = SnapshotVersion::factory()->for($snapshot, 'snapshot')->create();
        $latest = SnapshotVersion::factory()->for($snapshot, 'snapshot')->create(['VersionNumber' => 2]);
        $previousSheet = SnapshotWorksheet::factory()->for($previous, 'snapshotVersion')->create();
        $latestSheet = SnapshotWorksheet::factory()->for($latest, 'snapshotVersion')->create();
        $previousProduct = SnapshotProduct::factory()->for($previousSheet, 'snapshotWorksheet')->create(['ProductNo' => '0008-A']);
        $latestProduct = SnapshotProduct::factory()->for($latestSheet, 'snapshotWorksheet')->create(['ProductNo' => '0008-A']);
        $duplicate = SnapshotProduct::factory()->for($latestSheet, 'snapshotWorksheet')->for($latestProduct, 'duplicateOf')->create();
        $previousOrder = SnapshotOrderDetail::factory()->for($previousProduct, 'snapshotProduct')->create();
        $latestOrder = SnapshotOrderDetail::factory()->for($latestProduct, 'snapshotProduct')
            ->create(['OriginalQty' => '999999999999999.999']);
        $run = VarianceRun::factory()->for($previous, 'previousVersion')->for($latest, 'latestVersion')->create();
        $result = VarianceResult::factory()->for($run, 'varianceRun')->for($previousProduct, 'previousProduct')->for($latestProduct, 'latestProduct')->create();
        $detail = VarianceDetail::factory()->for($result, 'varianceResult')->for($previousOrder, 'previousOrderDetail')->for($latestOrder, 'latestOrderDetail')->create();

        $batch = $latest->fresh(['snapshot', 'importBatch.snapshotVersion'])->importBatch;
        $this->assertSame($latest->Id, $batch->snapshotVersion->Id);
        $this->assertSame($snapshot->Id, $latest->snapshot->Id);
        $this->assertSame($customer->Id, $batch->CustomerId);
        $this->assertSame($latestProduct->Id, $duplicate->fresh(['duplicateOf'])->duplicateOf->Id);
        $this->assertSame($latestSheet->Id, $latestOrder->fresh(['snapshotPeriod'])->snapshotPeriod->SnapshotWorksheetId);
        $this->assertSame('999999999999999.999', $latestOrder->fresh()->OriginalQty);
        $this->assertNull($latestOrder->fresh()->OriginalCum);

        $run->load('previousVersion', 'latestVersion', 'results.previousProduct', 'results.latestProduct', 'results.details.previousOrderDetail', 'results.details.latestOrderDetail');
        $this->assertSame($previous->Id, $run->previousVersion->Id);
        $this->assertSame($latest->Id, $run->latestVersion->Id);
        $this->assertSame($previousProduct->Id, $run->results->sole()->previousProduct->Id);
        $this->assertSame($latestProduct->Id, $run->results->sole()->latestProduct->Id);
        $this->assertSame($previousOrder->Id, $run->results->sole()->details->sole()->previousOrderDetail->Id);
        $this->assertSame($latestOrder->Id, $run->results->sole()->details->sole()->latestOrderDetail->Id);
        $this->assertSame($detail->Id, $run->results->sole()->details->sole()->Id);
        $this->assertNull($detail->fresh()->VarianceQty);
    }
}
