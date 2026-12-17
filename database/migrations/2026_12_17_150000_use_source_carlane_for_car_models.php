<?php

use App\Support\CarModels\CarLaneIdentity;
use App\Support\CarModels\CarModelName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->mapNames(false);
    }

    public function down(): void
    {
        $this->mapNames(true);
    }

    private function mapNames(bool $reverse): void
    {
        if (DB::connection()->getDriverName() !== 'sqlsrv') {
            throw new RuntimeException('CarLane migration requires SQL Server.');
        }

        DB::transaction(function () use ($reverse): void {
            if (DB::table('dbo.jobs')->exists()
                || DB::table('dbo.ImportBatches')->whereIn('Status', ['QUEUED', 'PROCESSING', 'READY', 'COMMITTING'])->exists()
                || DB::table('dbo.ExportRequests')->whereIn('Status', ['QUEUED', 'PENDING', 'PROCESSING'])->exists()
                || DB::table('dbo.VarianceRuns')->whereIn('Status', ['PENDING', 'PROCESSING'])->exists()) {
                throw new RuntimeException('Selesaikan operasi aktif dan preview impor sebelum migration CarLane.');
            }

            $models = DB::table('dbo.CarModels')->orderBy('Id')->lockForUpdate()
                ->get(['Id', 'CarMakerId', 'CarModelName']);
            if ($models->isEmpty()) {
                return;
            }

            // Include all historical snapshots, including logically deleted/revised ones.
            // Only metadata is selected; no Qty, Cum, foreign key or hash is modified.
            $rows = DB::table('dbo.SnapshotWorksheets as w')
                ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'w.SnapshotVersionId')
                ->leftJoin('dbo.SnapshotProducts as p', 'p.SnapshotWorksheetId', '=', 'w.Id')
                ->select(['w.CarModelId', 'w.Id as WorksheetId', 'w.WorksheetName', 'v.CarMakerId', 'p.SourceCarName'])
                ->distinct()->get()->groupBy('CarModelId');

            $targets = $plan = [];
            foreach ($models as $model) {
                $sources = $rows->get($model->Id);
                if ($sources === null || $sources->isEmpty()) {
                    throw new RuntimeException('CarModel tanpa sumber historis: '.$model->Id);
                }
                $oldNames = $laneNames = [];
                foreach ($sources->groupBy('WorksheetId') as $worksheet) {
                    $first = $worksheet->first();
                    if ((int) $first->CarMakerId !== (int) $model->CarMakerId) {
                        throw new RuntimeException('Relasi CarMaker tidak konsisten: '.$model->Id);
                    }
                    $oldNames[] = CarModelName::normalize($first->WorksheetName);
                    $laneNames[] = CarLaneIdentity::fromNames($worksheet->pluck('SourceCarName'));
                }

                // A reversibly mapped legacy ID must represent exactly one lane and
                // one original worksheet name. After new renamed worksheets arrive,
                // down() deliberately refuses instead of guessing the legacy identity.
                $oldNames = array_values(array_unique($oldNames, SORT_STRING));
                if (count($oldNames) !== 1) {
                    throw new RuntimeException('Nama worksheet historis tidak tunggal untuk CarModel ID '.$model->Id.'; perlu review manual.');
                }
                $lane = CarLaneIdentity::fromNames($laneNames);
                $from = $reverse ? $lane : $oldNames[0];
                $to = $reverse ? $oldNames[0] : $lane;
                if ($model->CarModelName !== $from) {
                    throw new RuntimeException('Nama master tidak sesuai pemetaan sumber untuk ID '.$model->Id);
                }

                $key = $model->CarMakerId.':'.mb_strtoupper($to, 'UTF-8');
                if (isset($targets[$key])) {
                    throw new RuntimeException('Dua ID memiliki target CarLane yang sama pada satu CarMaker. Migration dihentikan.');
                }
                $targets[$key] = true;
                $plan[] = [$model, $to];
            }

            // Preflight against the database collation as well. No temporary name or merge.
            foreach ($plan as [$model, $to]) {
                if (DB::table('dbo.CarModels')->where('CarMakerId', $model->CarMakerId)
                    ->where('CarModelName', $to)->where('Id', '<>', $model->Id)->exists()) {
                    throw new RuntimeException('Target CarLane sudah digunakan ID lain: '.$to);
                }
            }

            foreach ($plan as [$model, $to]) {
                if ($model->CarModelName !== $to) {
                    DB::table('dbo.CarModels')->where('Id', $model->Id)->update(['CarModelName' => $to]);
                }
            }
        });
    }
};
