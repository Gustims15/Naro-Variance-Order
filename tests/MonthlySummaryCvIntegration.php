<?php

// Focused integration checks only. Never connects to the application's active database.
// Run: php -d memory_limit=512M tests/MonthlySummaryCvIntegration.php
// Resume only the independent concurrency check with --locks-only.
// Render only the export modal and its permissions with --view-only.
use App\Enums\Permission;
use App\Http\Controllers\ExportController;
use App\Models\{CarMaker, CarModel, CvVersion, ImportBatch, MasterCv, Snapshot, SnapshotVersion, SnapshotWorksheet, User};
use App\Support\Audit\{AuditContext, AuditService};
use App\Support\Cv\CvVersionLock;
use App\Support\Exports\{ExportFiles, ExportRejected, ExportWorkflow, GenerateExportBatch};
use App\Support\Monthly\{MonthlyReportFilter, MonthlySummaryCv, MonthlySummaryDataProvider, MonthlySummaryExcelReportGenerator};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Gate, Storage};
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
restore_exception_handler();

const SUMMARY_TEST_DATABASE = 'Nora_ppc_perf_20261228';
$root = base_path('storage/performance/monthly-summary-cv');
foreach (['app/private', 'logs', 'framework/views', 'results'] as $directory) {
    if (! is_dir($root.'/'.$directory)) mkdir($root.'/'.$directory, 0700, true);
}
$connection = config('database.connections.sqlsrv');
$connection['database'] = SUMMARY_TEST_DATABASE;
$connection['url'] = null;
config([
    'database.default' => 'sqlsrv', 'database.connections' => ['sqlsrv' => $connection],
    'filesystems.disks.local.root' => $root.'/app/private',
    'cache.default' => 'array', 'session.driver' => 'array',
    'logging.default' => 'single', 'logging.channels.single.path' => $root.'/logs/laravel.log',
    'view.compiled' => $root.'/framework/views',
]);
$app->useStoragePath($root);
DB::purge('sqlsrv');
Storage::forgetDisk('local');
if (DB::scalar('SELECT DB_NAME()') !== SUMMARY_TEST_DATABASE) throw new RuntimeException('Isolation failed');
DB::listen(function ($event): void {
    if ($event->connection->getDatabaseName() !== SUMMARY_TEST_DATABASE) throw new RuntimeException('Unexpected database connection');
});

function check(bool $condition, string $message): void
{
    if (! $condition) throw new RuntimeException($message);
}
function rejects(callable $call, string $class): void
{
    try { $call(); } catch (Throwable $e) {
        check($e instanceof $class, 'Unexpected exception: '.$e::class.' '.$e->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection: '.$class);
}
function parts(string $path): array
{
    $zip = new ZipArchive;
    check($zip->open($path) === true, 'Workbook unreadable');
    $parts = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (! str_starts_with($name, 'docProps/')) $parts[$name] = hash('sha256', $zip->getFromIndex($i));
    }
    $zip->close(); ksort($parts);
    return $parts;
}
function options(User $actor, array $input): array
{
    $request = Request::create('/exports/options', 'GET', $input);
    $request->setUserResolver(fn () => $actor);
    return app(ExportController::class)->options($request)->getData(true)['data'];
}
function pinned($request): array
{
    return array_replace($request->FilterParameters, [
        'snapshot_version_ids' => array_column($request->SourceReferences['Snapshots'], 'SnapshotVersionId'),
        'snapshot_cv_bindings' => MonthlySummaryCv::bindings($request->SourceReferences['Snapshots']),
    ]);
}
function finishBatch(User $actor, string $batch): string
{
    $workflow = app(ExportWorkflow::class);
    for ($step = 0; $step < 6; $step++) {
        $first = $workflow->authorizedBatch($actor, $batch)->first();
        if (isset($first->SourceReferences['BatchArtifact'])) return ExportFiles::path($first->SourceReferences['BatchArtifact']['FilePath']);
        $ticket = DB::table('dbo.jobs')->where('queue', 'export')->where('payload', 'like', '%'.$batch.'%')->orderByDesc('id')->first();
        check($ticket !== null, 'Missing job');
        $payload = json_decode($ticket->payload, true, flags: JSON_THROW_ON_ERROR);
        $job = unserialize($payload['data']['command'], ['allowed_classes' => [GenerateExportBatch::class]]);
        check($job instanceof GenerateExportBatch && $job->batchId === $batch, 'Wrong job');
        app()->call([$job, 'handle']);
        DB::table('dbo.jobs')->where('id', $ticket->id)->delete();
    }
    throw new RuntimeException('Export did not finish');
}

$results = [];
$case = function (string $name, callable $check) use (&$results): void {
    $started = hrtime(true);
    $check();
    $results[] = ['case' => $name, 'status' => 'PASS', 'ms' => round((hrtime(true) - $started) / 1e6, 2)];
    echo 'PASS ', $name, PHP_EOL;
};
$actor = User::query()->where('Role', 'SuperAdmin')->where('IsActive', true)->firstOrFail();
Auth::setUser($actor);
$audit = app(AuditService::class);
$tag = 'summary-cv-'.bin2hex(random_bytes(5));
$tables = ['CarMakers', 'CarModels', 'Snapshots', 'SnapshotVersions', 'SnapshotWorksheets', 'SnapshotProducts',
    'SnapshotPeriods', 'SnapshotOrderDetails', 'CvVersions', 'CvMappings', 'ExportRequests', 'jobs'];
$inventory = fn () => array_map(fn ($table) => (int) DB::table('dbo.'.$table)->count(), $tables);
$before = $inventory();
$failed = null;
if (! in_array('--locks-only', $argv, true) && ! in_array('--view-only', $argv, true)) {
DB::beginTransaction();
try {
    $fixture = $audit->runWithContext(new AuditContext($actor->User, 'monthly-summary-cv-test'), function () use ($actor, $tag, $audit): array {
        CvVersionLock::acquire(DB::connection(), exclusive: true);
        $context = $audit->requireContext();
        $insert = fn (string $table, array $row) => DB::table('dbo.'.$table)->insertGetId($audit->insertAttributes($context, $row), 'Id');
        $maker = CarMaker::factory()->create(['CarMakerName' => $tag, 'IsActive' => true]);
        $lane = CarModel::factory()->create(['CarMakerId' => $maker->Id, 'CarModelName' => 'Lane CV']);
        $cvA = MasterCv::factory()->create(['CvCode' => $tag.'-A']);
        $cvB = MasterCv::factory()->create(['CvCode' => $tag.'-B']);
        $v1 = CvVersion::factory()->create();
        $mappingIds = [];
        foreach (['123-123', '123123', 'ZERO', 'MISSING', 'CHANGE', 'AMB', 'GONE'] as $product) {
            $mappingIds[$product] = $insert('CvMappings', ['ProductNo' => $tag.'-'.$product, 'CvId' => $product === '123123' ? $cvB->Id : $cvA->Id, 'FromVersionId' => $v1->Id]);
        }
        $v2 = CvVersion::factory()->create();
        DB::table('dbo.CvMappings')->where('Id', $mappingIds['CHANGE'])->update($audit->updateAttributes($context, ['ToVersionId' => $v2->Id]));
        $insert('CvMappings', ['ProductNo' => $tag.'-CHANGE', 'CvId' => $cvB->Id, 'FromVersionId' => $v2->Id]);
        $v3 = CvVersion::factory()->create();
        DB::table('dbo.CvMappings')->where('Id', $mappingIds['AMB'])->update($audit->updateAttributes($context, ['ToVersionId' => $v3->Id]));

        // Inject one overlapping CLOSED historical mapping in the isolated transaction only.
        // Production constraints stay intact; re-enable immediately and roll back the whole fixture.
        DB::statement('DISABLE TRIGGER dbo.TR_CvMappings_Ranges ON dbo.CvMappings');
        try {
            $insert('CvMappings', ['ProductNo' => $tag.'-AMB', 'CvId' => $cvB->Id, 'FromVersionId' => $v2->Id, 'ToVersionId' => $v3->Id]);
        } finally {
            DB::statement('ENABLE TRIGGER dbo.TR_CvMappings_Ranges ON dbo.CvMappings');
        }

        $versions = [];
        foreach (['2026-01-05', '2026-01-12', '2026-02-02'] as $i => $date) {
            $snapshot = Snapshot::factory()->create(['CarMakerId' => $maker->Id, 'SnapshotDate' => $date]);
            $batch = ImportBatch::factory()->create(['CarMakerId' => $maker->Id, 'UserId' => $actor->Id, 'Status' => 'COMPLETED']);
            $version = SnapshotVersion::factory()->create(['SnapshotId' => $snapshot->Id, 'CarMakerId' => $maker->Id,
                'ImportBatchId' => $batch->Id, 'CvVersionId' => $i === 0 ? $v1->Id : $v2->Id, 'IsActive' => true,
                'ReceivedDate' => $date, 'ActualUntilDate' => $date]);
            $versions[] = $version->Id;
            $sheet = SnapshotWorksheet::factory()->create(['SnapshotVersionId' => $version->Id, 'CarModelId' => $lane->Id]);
            $periods = [];
            foreach ([$i < 2 ? 1 : 2, $i < 2 ? 2 : 3] as $j => $month) {
                $periods[] = $insert('SnapshotPeriods', ['SnapshotWorksheetId' => $sheet->Id,
                    'SrIssueDate' => $j === 0 ? $date : '2026-'.sprintf('%02d', $month).'-20',
                    'TimeChartYear' => 2026, 'TimeChartMonth' => $month, 'TimeChartWeek' => $i === 1 ? 2 : 1,
                    'SourceColumnNumber' => $j + 1, 'PeriodOrder' => $j + 1]);
            }
            $rows = [['123-123',10,'BODY'],['123-123',2,'BODY'],['123123',20,'BODY'],['ZERO',0,'BODY'],
                ['MISSING',null,'BODY'],['CHANGE',7,'BODY'],['UNMAPPED',3,'BODY'],['AMB',5,'BODY'],['123123',1,'ENGINE']];
            if ($i < 2) $rows[] = ['GONE',4,'BODY'];
            foreach ($rows as $r => [$product,$qty,$family]) {
                $id = $insert('SnapshotProducts', ['SnapshotWorksheetId' => $sheet->Id, 'ProductNo' => $tag.'-'.$product,
                    'Family' => $family, 'SourceRowNumber' => $r + 1]);
                foreach ($periods as $period) {
                    if ($product === 'MISSING') continue;
                    $insert('SnapshotOrderDetails', ['SnapshotProductId' => $id, 'SnapshotWorksheetId' => $sheet->Id,
                        'SnapshotPeriodId' => $period, 'OriginalQty' => $qty * ($i + 1), 'CumValidationStatus' => 'TEST']);
                }
            }
        }
        // A second CarMaker with a NULL snapshot binding exercises unassigned CV and multi-sheet export.
        $other = CarMaker::factory()->create(['CarMakerName' => $tag.'-null', 'IsActive' => true]);
        $otherLane = CarModel::factory()->create(['CarMakerId' => $other->Id]);
        $snapshot = Snapshot::factory()->create(['CarMakerId' => $other->Id, 'SnapshotDate' => '2026-01-05']);
        $batch = ImportBatch::factory()->create(['CarMakerId' => $other->Id, 'UserId' => $actor->Id, 'Status' => 'COMPLETED']);
        $version = SnapshotVersion::factory()->create(['SnapshotId' => $snapshot->Id, 'CarMakerId' => $other->Id,
            'ImportBatchId' => $batch->Id, 'CvVersionId' => null, 'IsActive' => true]);
        $sheet = SnapshotWorksheet::factory()->create(['SnapshotVersionId' => $version->Id, 'CarModelId' => $otherLane->Id]);
        $period = $insert('SnapshotPeriods', ['SnapshotWorksheetId' => $sheet->Id, 'SrIssueDate' => '2026-01-05',
            'TimeChartYear' => 2026, 'TimeChartMonth' => 1, 'TimeChartWeek' => 1, 'SourceColumnNumber' => 1, 'PeriodOrder' => 1]);
        $product = $insert('SnapshotProducts', ['SnapshotWorksheetId' => $sheet->Id, 'ProductNo' => $tag.'-123-123', 'Family' => 'BODY', 'SourceRowNumber' => 1]);
        $insert('SnapshotOrderDetails', ['SnapshotProductId' => $product, 'SnapshotPeriodId' => $period,
            'SnapshotWorksheetId' => $sheet->Id, 'OriginalQty' => 11, 'CumValidationStatus' => 'TEST']);
        return compact('maker', 'lane', 'cvA', 'cvB', 'v1', 'v2', 'v3', 'versions', 'other');
    });
    extract($fixture);
    $base = ['report_type' => 'MONTHLY_SUMMARY', 'report_period' => 'monthly', 'customer_ids' => [$maker->Id],
        'model_ids' => [], 'families' => [], 'start_period' => '2026-01', 'end_period' => '2026-03', 'snapshot_version_ids' => $versions];
    $cvInput = $base + ['summary_grouping' => 'family_cv', 'cv_ids' => [],
        'snapshot_cv_bindings' => [$versions[0] => $v1->Id, $versions[1] => $v2->Id, $versions[2] => $v2->Id]];
    $provider = app(MonthlySummaryDataProvider::class);
    $generator = app(MonthlySummaryExcelReportGenerator::class);
    $familyData = $provider->aggregate($actor, $base);
    $cvData = $provider->aggregate($actor, $cvInput);

    $case('Family default and explicit Family remain identical', function () use ($provider,$generator,$actor,$base,$familyData,$root): void {
        check($familyData === $provider->aggregate($actor, $base + ['summary_grouping' => 'family']), 'Default grouping changed');
        check(array_column($familyData['groups'][0]['rows'], 'qty') === [
            ['2026-01'=>'51.000','2026-02'=>'51.000'], ['2026-01'=>'102.000','2026-02'=>'102.000'],
            ['2026-02'=>'141.000','2026-03'=>'141.000'],
        ], 'Family totals changed');
        check($familyData['groups'][0]['diff']['2026-01'] === ['51.000','1'], 'Latest eligible January pair changed');
        $reference = $root.'/reference';
        if (is_file($reference.'/MonthlySummaryDataProvider.php')) {
            foreach (['MonthlySummaryRows','MonthlySummaryDataProvider','MonthlySummaryExcelReportGenerator'] as $class) {
                $source = file_get_contents($reference.'/'.$class.'.php');
                $source = str_replace(['MonthlySummaryRows','MonthlySummaryDataProvider','MonthlySummaryExcelReportGenerator'],
                    ['FamilyReferenceRows','FamilyReferenceDataProvider','FamilyReferenceExcelReportGenerator'], $source);
                eval(substr($source, 5));
            }
            $old = new App\Support\Monthly\FamilyReferenceDataProvider;
            check($old->aggregate($actor,$base) === $familyData, 'Pre-change Family JSON differs');
            $oldGenerator = new App\Support\Monthly\FamilyReferenceExcelReportGenerator($old);
            $a = $oldGenerator->generate($actor,$base); $b = $generator->generate($actor,$base);
            check(parts(ExportFiles::path($a['FilePath'])) === parts(ExportFiles::path($b['FilePath'])), 'Pre-change Family XLSX parts differ');
            echo "  Pre-change Family JSON and XLSX comparison: PASS\n";
        }
    });
    $case('CV grouping preserves Qty and coverage, including duplicates, zero, missing and ambiguous CV', function () use ($familyData,$cvData): void {
        check($cvData['with_cv'] === true, 'Missing CV mode');
        foreach ($familyData['groups'] as $family) {
            foreach ($family['rows'] as $i => $row) foreach ($row['qty'] as $month => $qty) {
                $sum = 0; $known = 0; $total = 0;
                foreach ($cvData['groups'] as $group) if ($group['family'] === $family['family']) {
                    $sum += (float)($group['rows'][$i]['qty'][$month] ?? 0);
                    $known += $group['rows'][$i]['coverage'][$month]['known'] ?? 0;
                    $total += $group['rows'][$i]['coverage'][$month]['total'] ?? 0;
                }
                check($sum === (float)$qty, 'Qty duplicated or lost');
                check(['known'=>$known,'total'=>$total] === $row['coverage'][$month], 'Coverage changed');
            }
        }
        $amb = array_values(array_filter($cvData['groups'],fn($g)=>$g['cv_state']===2))[0];
        check($amb['rows'][1]['qty']['2026-01']==='10.000' && $amb['rows'][2]['qty']['2026-02']==='15.000', 'Ambiguous CV duplicated Qty');
        check($amb['diff']['2026-01']===[null,null], 'Missing previous group was treated as zero');
        check(in_array(0,array_column($cvData['groups'],'cv_state'),true), 'Missing unmapped group');
    });
    $case('Optional CV selection follows each snapshot binding and excludes ambiguous/unmapped products', function () use ($provider,$actor,$cvInput,$cvA,$cvB): void {
        $a = $provider->aggregate($actor,array_replace($cvInput,['cv_ids'=>[$cvA->Id]]));
        check(count($a['groups'])===1 && $a['groups'][0]['cv']===$cvA->CvCode, 'Incorrect selected CV');
        check($a['groups'][0]['rows'][0]['qty']['2026-01']==='28.000', 'Old binding not used');
        check($a['groups'][0]['rows'][1]['qty']['2026-01']==='32.000', 'New binding or ambiguity incorrect');
        $b = $provider->aggregate($actor,array_replace($cvInput,['cv_ids'=>[$cvB->Id]]));
        check(count($b['groups'])===2 && $b['groups'][0]['rows'][1]['qty']['2026-01']==='54.000', 'Selected B quantity incorrect');
    });
    $case('Summary CV lookup obeys mode, Family and range; Family rejects CV', function () use ($actor,$base,$cvA,$cvB): void {
        $scope = array_replace($base,['report_period'=>'monthly_summary','summary_grouping'=>'family_cv','kind'=>'cvs','families'=>['ENGINE']]);
        $choices = options($actor,$scope);
        check(array_map('intval',array_column($choices,'id'))===[$cvB->Id], 'CV lookup ignores Family');
        check(options($actor,array_replace($scope,['start_period'=>'2027-01','end_period'=>'2027-02']))===[], 'Lookup ignores range');
        rejects(fn()=>options($actor,array_replace($scope,['summary_grouping'=>'family'])),Illuminate\Validation\ValidationException::class);
        rejects(fn()=>MonthlyReportFilter::fromArray($base+['cv_ids'=>[$cvA->Id]]),Illuminate\Validation\ValidationException::class);
    });
    $case('Maximum Family selection does not exceed SQL Server parameter capacity', function () use ($actor,$provider,$cvInput): void {
        $families=array_merge(['BODY'],array_map(fn($n)=>'absent-'.$n,range(1,999)));
        $data=$provider->aggregate($actor,array_replace($cvInput,['families'=>$families]));
        check(array_unique(array_column($data['groups'],'family'))===['BODY'],'Large Family filter changed scope');
    });
    $case('ExportByCv is required even with no selected CV and rechecked for stored requests', function () use ($actor,$base,$cvInput): void {
        Gate::define(Permission::ExportByCv->value, fn()=>false);
        try {
            MonthlyReportFilter::fromArray($base)->authorize($actor);
            rejects(fn()=>MonthlyReportFilter::fromArray($cvInput)->authorize($actor),Illuminate\Auth\Access\AuthorizationException::class);
            rejects(fn()=>options($actor,array_replace($cvInput,['report_period'=>'monthly_summary','kind'=>'cvs'])),Illuminate\Auth\Access\AuthorizationException::class);
        } finally { Gate::define(Permission::ExportByCv->value, fn(User $u)=>Permission::ExportByCv->allows($u->Role)); }
    });
    $case('CV Excel columns and capacity guards', function () use ($generator,$actor,$cvInput,$cvData): void {
        $artifact = $generator->generate($actor,$cvInput);
        $book = IOFactory::load(ExportFiles::path($artifact['FilePath']));
        try {
            $sheet = $book->getActiveSheet();
            check($sheet->getCell('C1')->getValue()==='CV' && $sheet->getCell('D1')->getValue()==='SR ISSUE DATE'
                && $sheet->getCell('E1')->getValue()==='CUST' && $sheet->getCell('F1')->getValue()===1, 'CV layout wrong');
            $values = array_merge(...$sheet->toArray());
            check(in_array('N/A (CV ganda)',$values,true) && in_array('N/A (tanpa CV)',$values,true), 'CV labels missing');
        } finally { $book->disconnectWorksheets(); }
        $huge = $cvData;
        $huge['groups'] = array_fill(0,10000,$cvData['groups'][0]);
        $book = new PhpOffice\PhpSpreadsheet\Spreadsheet;
        try { rejects(fn()=>$generator->writeWorkbook($book,$huge),ExportRejected::class); }
        finally { $book->disconnectWorksheets(); }
        rejects(fn()=>MonthlyReportFilter::fromArray(array_replace($cvInput,['start_period'=>'0001-01','end_period'=>'1365-11'])),Illuminate\Validation\ValidationException::class);
    });
    $workflow = app(ExportWorkflow::class);
    $case('Controller, pinned manifest, queued generator and multi-CarMaker XLSX', function () use ($actor,$base,$maker,$other,$workflow,$provider): void {
        $input = array_replace($base,['report_period'=>'monthly_summary','summary_grouping'=>'family_cv',
            'customer_ids'=>[$maker->Id,$other->Id],'cv_ids'=>[],'submission_key'=>(string)Str::uuid()]);
        $request = Request::create('/exports','POST',$input);$request->setUserResolver(fn()=>$actor);
        $response = app(ExportController::class)->store($request,$workflow);
        check($response->getStatusCode()===202,'Submission failed');
        $batch = $response->getData(true)['batch_id'];
        $requests = $workflow->authorizedBatch($actor,$batch);
        check(count($requests)===2,'Expected two makers');
        foreach($requests as $r) {
            check(count(MonthlySummaryCv::bindings($r->SourceReferences['Snapshots']))>0,'Missing binding');
            if($r->CarMakerId===$other->Id) {
                $data=$provider->aggregate($actor,pinned($r));
                check($data['groups'][0]['cv_state']===0 && $data['groups'][0]['rows'][0]['qty']['2026-01']==='11.000','NULL binding changed Qty');
            }
        }
        Gate::define(Permission::ExportByCv->value,fn()=>false);
        try { rejects(fn()=>$workflow->authorizedBatch($actor,$batch),Illuminate\Auth\Access\AuthorizationException::class); }
        finally { Gate::define(Permission::ExportByCv->value,fn(User $u)=>Permission::ExportByCv->allows($u->Role)); }
        $book=IOFactory::load(finishBatch($actor,$batch));
        try { check($book->getSheetCount()===2,'Multi-maker merge failed');foreach($book->getAllSheets()as$s)check($s->getCell('C1')->getValue()==='CV','Merged CV column missing'); }
        finally { $book->disconnectWorksheets(); }
    });
    $case('CV-filtered manifest excludes makers without matches and keeps the full snapshot timeline', function () use ($workflow,$actor,$base,$maker,$other,$cvB,$versions): void {
        $batch=$workflow->submit($actor,array_replace($base,['summary_grouping'=>'family_cv','cv_ids'=>[$cvB->Id],
            'customer_ids'=>[$maker->Id,$other->Id],'submission_key'=>(string)Str::uuid()]));
        $requests=$workflow->authorizedBatch($actor,$batch);
        check(count($requests)===1 && $requests->first()->CarMakerId===$maker->Id,'Empty maker was queued');
        check(array_column($requests->first()->SourceReferences['Snapshots'],'SnapshotVersionId')===$versions,'Timeline was filtered by CV');
        check(is_file(finishBatch($actor,$batch)),'Filtered export failed');
    });
    $case('Missing/stale bindings fail closed and a rebind invalidates an existing request', function () use ($workflow,$actor,$base,$provider,$cvInput,$versions,$v1,$v3): void {
        $missing=$cvInput;unset($missing['snapshot_cv_bindings']);
        rejects(fn()=>$provider->aggregate($actor,$missing),ExportRejected::class);
        $batch=$workflow->submit($actor,$cvInput+['submission_key'=>(string)Str::uuid()]);
        $request=$workflow->authorizedBatch($actor,$batch)->first();
        app(App\Support\Cv\MasterCvManagement::class)->rebind($actor,$versions[0],$v1->Id,$v3->VersionNumber,'Isolated CV binding test');
        rejects(fn()=>$provider->aggregate($actor,pinned($request)),ExportRejected::class);
        $provider->aggregate($actor,$base); // Family has no dependency on CV bindings.
    });
} catch (Throwable $e) {
    $failed = $e::class.': '.$e->getMessage();
    echo 'FAIL ', $failed, PHP_EOL, $e->getTraceAsString(), PHP_EOL;
} finally {
    while (DB::transactionLevel()>0) DB::rollBack();
}
}
check($before===$inventory(),'Fixture rollback changed row inventory');
check((int)DB::scalar("SELECT is_disabled FROM sys.triggers WHERE object_id=OBJECT_ID('dbo.TR_CvMappings_Ranges')")===0,'Mapping trigger left disabled');
if ($failed === null && ! in_array('--view-only', $argv, true)) {
    try {
        $case('Shared readers coexist while a snapshot binding writer is blocked', function () use ($connection): void {
            config(['database.connections.summary_reader'=>$connection,'database.connections.summary_writer'=>$connection]);
            $reader=DB::connection('summary_reader');$writer=DB::connection('summary_writer');
            check($reader->scalar('SELECT DB_NAME()')===SUMMARY_TEST_DATABASE && $writer->scalar('SELECT DB_NAME()')===SUMMARY_TEST_DATABASE,'Lock test isolation failed');
            $snapshot=DB::table('dbo.SnapshotVersions')->first(['Id','CvVersionId']);
            DB::beginTransaction();$reader->beginTransaction();$writer->beginTransaction();
            try {
                CvVersionLock::acquire(DB::connection(),exclusive:false);
                CvVersionLock::acquire($reader,exclusive:false);
                MonthlySummaryCv::verifyBindings([(int)$snapshot->Id],[(int)$snapshot->Id=>$snapshot->CvVersionId===null?null:(int)$snapshot->CvVersionId]);
                $reader->table('dbo.SnapshotVersions')->where('Id',$snapshot->Id)->sharedLock()->first();
                check($reader->scalar("SELECT APPLOCK_MODE('public','NoraPpc.CvVersions','Transaction')")==='Shared','CV reader acquired exclusive lock');
                $writer->getPdo()->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 5);
                try {
                    // SQLSRV scopes SET inside its prepared batch; keep the timeout with the read.
                    $writer->select('SET LOCK_TIMEOUT 0; SELECT CvVersionId FROM dbo.SnapshotVersions WITH (XLOCK, ROWLOCK) WHERE Id=?',[$snapshot->Id]);
                    throw new RuntimeException('Writer bypassed pinned snapshot row lock');
                } catch (Illuminate\Database\QueryException $e) {
                    check((int)($e->errorInfo[1]??0)===1222,'Unexpected writer error');
                }
            } finally {
                $writer->rollBack();$reader->rollBack();DB::rollBack();
                DB::purge('summary_reader');DB::purge('summary_writer');
            }
        });
    } catch(Throwable $e) { $failed=$e::class.': '.$e->getMessage();echo 'FAIL ',$failed,PHP_EOL; }
}
if ($failed === null && ! in_array('--locks-only', $argv, true)) {
    try {
        $case('Export modal defaults to Family and gates the Family + CV option', function () use ($actor): void {
            $inspect = function (): DOMXPath {
                $dom = new DOMDocument;
                $previous = libxml_use_internal_errors(true);
                try {
                    $dom->loadHTML(view('components.export-modal')->render());
                } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
                return new DOMXPath($dom);
            };
            $xpath = $inspect();
            check($xpath->query('//select[@id="exportSummaryGrouping"]/option[@selected and @value="family"]')->length === 1, 'Family is not the default');
            check($xpath->query('//select[@id="exportSummaryGrouping"]/option[@value="family_cv"]')->length === 1, 'Family + CV option missing');
            Gate::define(Permission::ExportByCv->value, fn () => false);
            try {
                $xpath = $inspect();
                check($xpath->query('//select[@id="exportSummaryGrouping"]/option[@value="family_cv"]')->length === 0, 'Unauthorized CV option shown');
            } finally { Gate::define(Permission::ExportByCv->value, fn (User $u) => Permission::ExportByCv->allows($u->Role)); }
        });
    } catch (Throwable $e) { $failed = $e::class.': '.$e->getMessage(); echo 'FAIL ', $failed, PHP_EOL; }
}
$scope = in_array('--locks-only', $argv, true) ? 'locks-only' : (in_array('--view-only', $argv, true) ? 'view-only' : 'feature-and-locks');
$record=['database'=>SUMMARY_TEST_DATABASE,'scope'=>$scope,'results'=>$results,'error'=>$failed,'rollback'=>'PASS','peak_mib'=>memory_get_peak_usage(true)/1048576];
file_put_contents($root.'/results/focused-'.date('Ymd-His').'.json',json_encode($record,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
echo 'Rollback: PASS; ', count($results), ' focused cases; peak ', $record['peak_mib'], " MiB\n";
exit($failed===null?0:1);
