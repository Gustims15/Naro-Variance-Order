<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\ExportRequest;
use App\Support\Exports\ExcelReportGenerator;
use App\Support\Exports\ExportDownload;
use App\Support\Exports\ExportFilter;
use App\Support\Exports\ExportScope;
use App\Support\Exports\ExportWorkflow;
use App\Support\Exports\FirstOccurrence;
use App\Support\Monthly\MonthlyCvOptions;
use App\Support\Monthly\MonthlyFilterScope;
use App\Support\Monthly\MonthlyIdentityOptions;
use App\Support\Monthly\MonthlyReportFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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
                'summary_grouping' => ['sometimes', 'required', 'in:family,family_cv'],
            ]) + $request->only(['customer_ids', 'model_ids', 'families', 'cv_ids', 'start_period', 'end_period']);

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
                'report_type' => ['required', 'in:'.ExcelReportGenerator::ORDER.','.ExcelReportGenerator::ORDER_VARIANCE.','.implode(',', FirstOccurrence::TYPES)],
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
        $input = $request->validate(['download_attempt' => ['sometimes', 'required', 'uuid']]);

        return $download->response($request->user(), $batch, $input['download_attempt'] ?? null);
    }

    public function options(Request $request)
    {
        $input = $request->validate([
            'kind' => ['required', 'in:carmakers,models,products,cvs,families,years,months,periods'],
            'report_period' => ['sometimes', 'in:weekly,monthly,monthly_summary'],
            'summary_grouping' => ['sometimes', 'required', 'in:family,family_cv'],
            'customer_ids' => ['sometimes', 'array', 'max:1000'],
            'customer_ids.*' => ['integer', 'min:1', 'max:2147483647'],
            'model_ids' => ['sometimes', 'array', 'max:1000'],
            'model_ids.*' => ['integer', 'min:1', 'max:2147483647'],
            'families' => ['sometimes', 'array', 'max:1000'],
            'families.*' => ['required', 'string', 'max:100'],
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
            if ($input['kind'] === 'cvs') {
                if (! MonthlyReportFilter::summaryUsesCv($input)) {
                    throw ValidationException::withMessages(['kind' => 'CV hanya tersedia pada mode Family + CV.']);
                }
                Gate::forUser($request->user())->authorize(Permission::ExportByCv->value);
            }
            if (in_array($input['kind'], ['families', 'cvs'], true) && isset($input['start_period'], $input['end_period'])) {
                MonthlyReportFilter::fromArray($input);
            } else {
                unset($input['start_period'], $input['end_period']);
            }

            return response()->json(['data' => $this->monthlyOptions($input)])->header('Cache-Control', 'no-store');
        }
        unset($input['start_period'], $input['end_period'], $input['summary_grouping']);
        if ($input['kind'] === 'periods') {
            throw ValidationException::withMessages(['kind' => 'Rentang bulan hanya untuk Monthly Summary.']);
        }
        if (($input['report_period'] ?? 'weekly') === 'monthly') {
            if ($input['kind'] === 'products') {
                throw ValidationException::withMessages(['kind' => 'Daftar produk tidak digunakan pada filter Monthly.']);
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
        if (($input['report_period'] ?? '') === 'monthly'
            && in_array($input['kind'], ['carmakers', 'models'], true)) {
            return MonthlyIdentityOptions::query($input)->get()->all();
        }
        $base = MonthlyFilterScope::query($input);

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

        return MonthlyCvOptions::query($base)->get()->all();
    }
}
