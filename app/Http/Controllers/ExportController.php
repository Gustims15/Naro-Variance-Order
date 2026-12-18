<?php

namespace App\Http\Controllers;

use App\Models\ExportRequest;
use App\Support\Exports\ExcelReportGenerator;
use App\Support\Exports\ExportDownload;
use App\Support\Exports\ExportFilter;
use App\Support\Exports\ExportScope;
use App\Support\Exports\ExportWorkflow;
use App\Support\Monthly\MonthlyReportDataProvider;
use App\Support\Monthly\MonthlyReportFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ExportController extends Controller
{
    public function store(Request $request, ExportWorkflow $workflow)
    {
        $reportPeriod = $request->input('report_period', 'weekly');
        if ($reportPeriod === 'monthly_summary') {
            $input = $request->validate([
                'submission_key' => ['required', 'uuid'],
                'report_type' => ['required', 'in:MONTHLY_SUMMARY'],
                'summary_grouping' => ['required', 'in:family,family_cv'],
            ]) + $request->only(['customer_ids', 'model_ids', 'families', 'cv_ids', 'start_period', 'end_period']);
            // Share the existing monthly queue/artifact protocol. The report type
            // and grouping distinguish summary requests from the detail workbook.
            $input['report_period'] = 'monthly';
            $batch = $workflow->submit($request->user(), $input);

            return response()->json($workflow->status($request->user(), $batch), 202)->header('Cache-Control', 'no-store');
        }
        if ($reportPeriod === 'monthly') {
            $input = $request->validate([
                'submission_key' => ['required', 'uuid'],
                'report_period' => ['required', 'in:monthly'],
                'report_type' => ['required', 'in:MONTHLY'],
                'time_chart_year' => ['required', 'integer', 'between:1,32767'],
                'time_chart_month' => ['required', 'integer', 'between:1,12'],
                'customer_ids' => ['sometimes', 'array', 'max:1000'],
                'customer_ids.*' => ['required', 'integer', 'min:1', 'max:2147483647', 'distinct'],
                'model_ids' => ['sometimes', 'array', 'max:1000'],
                'model_ids.*' => ['required', 'integer', 'min:1', 'max:2147483647', 'distinct'],
                'families' => ['sometimes', 'array', 'max:1000'],
                'families.*' => ['required', 'string', 'max:100', 'distinct'],
                'cv_ids' => ['sometimes', 'array', 'max:1000'],
                'cv_ids.*' => ['required', 'integer', 'min:1', 'max:2147483647', 'distinct'],
            ]);
            $period = sprintf('%04d-%02d', $input['time_chart_year'], $input['time_chart_month']);
            $input['start_period'] = $period;
            $input['end_period'] = $period;
        } elseif ($reportPeriod === 'weekly') {
            $input = $request->validate([
                'submission_key' => ['required', 'uuid'],
                'report_type' => ['required', 'in:'.ExcelReportGenerator::ORDER.','.ExcelReportGenerator::ORDER_VARIANCE],
            ]) + $request->only(['customer_ids', 'model_ids', 'families', 'start_date', 'end_date', 'mode', 'product_nos', 'cv_ids']);
        } else {
            throw ValidationException::withMessages([
                'report_period' => 'Jenis periode laporan tidak valid.',
            ]);
        }
        $input['report_period'] = $reportPeriod;
        if ($reportPeriod === 'monthly') {
            $batch = $workflow->submit($request->user(), $input);

            return response()->json($workflow->status($request->user(), $batch), 202)->header('Cache-Control', 'no-store');
        }
        $filter = ExportFilter::fromArray($input);
        foreach (['customer_ids' => 'dbo.CarMakers', 'model_ids' => 'dbo.CarModels'] as $field => $table) {
            $ids = $filter->values[$field];
            $query = DB::table($table)->whereIntegerInRaw('Id', $ids);
            if ($field === 'model_ids' && $filter->values['customer_ids'] !== []) {
                $query->whereIntegerInRaw('CarMakerId', $filter->values['customer_ids']);
            }
            if ($ids !== [] && $query->count() !== count($ids)) {
                throw ValidationException::withMessages([$field => 'Pilihan CarMaker/CarLane tidak valid.']);
            }
        }
        if ($filter->values['mode'] === 'cv' && DB::table('dbo.MasterCvs')->whereIntegerInRaw('Id', $filter->values['cv_ids'])->count() !== count($filter->values['cv_ids'])) {
            throw ValidationException::withMessages(['cv_ids' => 'Satu atau beberapa CV tidak tersedia.']);
        }
        $batch = $workflow->submit($request->user(), $input);

        return response()->json($workflow->status($request->user(), $batch), 202)->header('Cache-Control', 'no-store');
    }

    public function status(Request $request, string $batch, ExportWorkflow $workflow)
    {
        return response()->json($workflow->status($request->user(), $batch))->header('Cache-Control', 'no-store');
    }

    public function submissionStatus(Request $request, string $submission, ExportWorkflow $workflow)
    {
        $row = ExportRequest::query()->where('UserId', $request->user()->Id)
            ->where('FilterParameters->SubmissionKey', $submission)
            ->selectRaw("JSON_VALUE(FilterParameters, '$.BatchId') AS BatchId")->firstOrFail();

        return response()->json($workflow->status($request->user(), $row->BatchId))->header('Cache-Control', 'no-store');
    }

    public function download(Request $request, string $batch, ExportDownload $download)
    {
        return $download->response($request->user(), $batch);
    }

    public function options(Request $request)
    {
        $input = $request->validate([
            'kind' => ['required', 'in:carmakers,models,products,cvs,families,years,months,periods'],
            'report_period' => ['sometimes', 'in:weekly,monthly,monthly_summary'],
            'customer_ids' => ['sometimes', 'array', 'max:1000'],
            'customer_ids.*' => ['integer', 'min:1', 'max:2147483647'],
            'model_ids' => ['sometimes', 'array', 'max:1000'],
            'model_ids.*' => ['integer', 'min:1', 'max:2147483647'],
            'families' => ['sometimes', 'array', 'max:1000'],
            'families.*' => ['required', 'string', 'max:100'],
            'summary_grouping' => ['sometimes', 'in:family,family_cv'],
            'start_period' => ['sometimes', 'regex:/\A\d{4}-(0[1-9]|1[0-2])\z/'],
            'end_period' => ['sometimes', 'regex:/\A\d{4}-(0[1-9]|1[0-2])\z/'],
            'time_chart_year' => ['sometimes', 'integer', 'min:1', 'max:32767'],
            'time_chart_month' => ['sometimes', 'integer', 'between:1,12'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:100'], 'after' => ['nullable', 'string', 'max:100'],
        ]);
        if (($input['report_period'] ?? 'weekly') === 'monthly_summary') {
            if (! in_array($input['kind'], ['carmakers', 'models', 'periods', 'families', 'cvs'], true)) {
                throw ValidationException::withMessages(['kind' => 'Pilihan filter Monthly Summary tidak valid.']);
            }
            $input['summary_grouping'] ??= 'family';
            if (in_array($input['kind'], ['families', 'cvs'], true)) {
                if (empty($input['start_period']) || empty($input['end_period'])) {
                    throw ValidationException::withMessages(['start_period' => 'Pilih bulan awal dan akhir.']);
                }
                MonthlyReportFilter::fromArray($input);
            } else {
                unset($input['start_period'], $input['end_period']);
            }
            if ($input['kind'] === 'cvs' && $input['summary_grouping'] !== 'family_cv') {
                throw ValidationException::withMessages(['kind' => 'CV hanya tersedia pada mode Family & CV.']);
            }

            return response()->json(['data' => $this->monthlyOptions($input)])->header('Cache-Control', 'no-store');
        }
        // Prevent summary-only inputs from changing existing monthly option queries.
        unset($input['summary_grouping'], $input['start_period'], $input['end_period']);
        if ($input['kind'] === 'periods') {
            throw ValidationException::withMessages(['kind' => 'Rentang bulan hanya untuk Monthly Summary.']);
        }
        if (($input['report_period'] ?? 'weekly') === 'monthly') {
            if ($input['kind'] === 'products') {
                throw ValidationException::withMessages(['kind' => 'Daftar produk tidak digunakan pada filter Monthly.']);
            }
            if ($input['kind'] === 'months' && empty($input['time_chart_year'])) {
                throw ValidationException::withMessages(['time_chart_year' => 'Pilih tahun untuk memuat bulan Monthly.']);
            }
            if (in_array($input['kind'], ['families', 'cvs'], true)
                && (empty($input['time_chart_year']) || empty($input['time_chart_month']))) {
                throw ValidationException::withMessages(['time_chart_month' => 'Pilih tahun dan bulan TIME CHART terlebih dahulu.']);
            }

            return response()->json(['data' => $this->monthlyOptions($input)])->header('Cache-Control', 'no-store');
        }
        if (in_array($input['kind'], ['years', 'months'], true)) {
            throw ValidationException::withMessages(['kind' => 'Pilihan tahun dan bulan hanya tersedia untuk Monthly Report.']);
        }
        if (! empty($input['start_date']) && ! empty($input['end_date']) && $input['end_date'] < $input['start_date']) {
            throw ValidationException::withMessages(['end_date' => 'Tanggal akhir mendahului tanggal awal.']);
        }
        $base = ExportScope::identities($input);
        if ($input['kind'] === 'carmakers') {
            $data = $base->join('dbo.CarMakers as c', 'c.Id', '=', 'v.CarMakerId')->distinct()->orderBy('c.CarMakerName')
                ->get(['c.Id as id', 'c.CarMakerName as label']);
        } else {
            if ($input['kind'] === 'models') {
                $data = $base->join('dbo.CarModels as model', 'model.Id', '=', 'p.CarModelId')
                    ->distinct()->orderBy('model.CarModelName')->get(['model.Id as id', 'model.CarModelName as label']);
            } elseif ($input['kind'] === 'families') {
                $data = $base->whereNotNull('p.Family')->distinct()->orderBy('p.Family')
                    ->get(['p.Family as id', 'p.Family as label']);
            } elseif ($input['kind'] === 'cvs') {
                $data = ExportScope::withCv($base)
                    ->distinct()->orderBy('cv.CvCode')->get(['cv.Id as id', 'cv.CvCode as label']);
            } else {
                if (! empty($input['search'])) {
                    $base->whereRaw('CHARINDEX(?, p.ProductNo) > 0', [$input['search']]);
                }
                if (! empty($input['after'])) {
                    $base->where('p.ProductNo', '>', $input['after']);
                }
                $data = $base->distinct()->orderBy('p.ProductNo')->limit(51)->get(['p.ProductNo as id', 'p.ProductNo as label']);
                $more = $data->count() > 50;
                $data = $data->take(50)->values();

                return response()->json(['data' => $data, 'next' => $more ? $data->last()->id : null])->header('Cache-Control', 'no-store');
            }
        }

        return response()->json(['data' => $data])->header('Cache-Control', 'no-store');
    }

    private function monthlyOptions(array $input): array
    {
        $base = MonthlyReportDataProvider::monthlyOrderRows($input);

        if ($input['kind'] === 'carmakers') {
            return $base->join('dbo.CarMakers as c', 'c.Id', '=', 'v.CarMakerId')
                ->distinct()->orderBy('c.CarMakerName')->get(['c.Id as id', 'c.CarMakerName as label'])->all();
        }
        if ($input['kind'] === 'models') {
            return $base->join('dbo.CarModels as model', 'model.Id', '=', 'worksheet.CarModelId')
                ->distinct()->orderBy('model.CarModelName')->get(['model.Id as id', 'model.CarModelName as label'])->all();
        }
        if ($input['kind'] === 'periods') {
            return $base->distinct()->orderBy('period.TimeChartYear')->orderBy('period.TimeChartMonth')
                ->get(['period.TimeChartYear as year', 'period.TimeChartMonth as month'])
                ->map(static fn (object $row): array => [
                    'id' => sprintf('%04d-%02d', $row->year, $row->month),
                    'label' => sprintf('%04d-%02d', $row->year, $row->month),
                ])->all();
        }
        if ($input['kind'] === 'years') {
            return $base->distinct()->orderBy('period.TimeChartYear')->get(['period.TimeChartYear as id'])
                ->map(static fn (object $row): array => ['id' => (int) $row->id, 'label' => (string) $row->id])->all();
        }
        if ($input['kind'] === 'months') {
            return $base->distinct()->orderBy('period.TimeChartMonth')->get(['period.TimeChartMonth as id'])
                ->map(static fn (object $row): array => [
                    'id' => (int) $row->id,
                    'label' => str_pad((string) $row->id, 2, '0', STR_PAD_LEFT),
                ])->all();
        }
        if ($input['kind'] === 'families') {
            return $base->whereNotNull('p.Family')->distinct()->orderBy('p.Family')
                ->get(['p.Family as id', 'p.Family as label'])->all();
        }

        $carmakerIds = $input['customer_ids'] ?? [];
        if ($carmakerIds === []) {
            $carmakerIds = (clone $base)->distinct()->select('v.CarMakerId')
                ->orderBy('v.CarMakerId')->pluck('v.CarMakerId')
                ->map(static fn (mixed $value): int => (int) $value)->unique()->values()->all();
        }

        $cvs = $base->joinSub(
            MonthlyReportDataProvider::strictMappings($carmakerIds),
            'strict_cv',
            function ($join): void {
                $join->on('strict_cv.SnapshotVersionId', '=', 'v.Id')
                    ->on('strict_cv.ProductNo', '=', 'p.ProductNo');
            },
        )->where('strict_cv.CvMappingCount', 1)->distinct()->orderBy('strict_cv.CvCode')
            ->get(['strict_cv.CvId as id', 'strict_cv.CvCode as label']);

        return $cvs->all();
    }
}
