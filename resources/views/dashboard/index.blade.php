@extends('layouts.app')

@section('title', 'Ringkasan Dashboard')

@section('navbar-actions')

    <div class="navbar-actions">
        <button type="button"
                class="btn btn-secondary"
                id="openFilterModal"
                data-open-modal="filterModal">
            Filter
        </button>

        @can('select-export-filters')
        <button type="button"
                class="btn btn-primary"
                id="openExportModal"
                data-open-modal="exportModal">
            Export Data
        </button>
        @endcan
    </div>

@endsection

@section('content')

@php
    $kpis = [
        'kpiTotalProducts' => 'Total Produk',
        'kpiTotalOrderQty' => 'Total Order QTY',
        'kpiVarianceIncrease' => 'Order Meningkat',
        'kpiVarianceDecrease' => 'Order Menurun',
        'kpiNetVariance' => 'Selisih Order',
        'kpiVarianceRate' => 'Persentase Perubahan',
    ];

    $charts = [
        [
            'orderComparisonChart',
            'Order Comparison',
            ['Previous Order' => 'gray', 'Current Order' => 'blue']
        ],
        [
            'varianceDistributionChart',
            'Variance Distribution',
            ['Increase' => 'green', 'Decrease' => 'red', 'Unchanged' => 'gray']
        ],
        [
            'orderVarianceTrendChart',
            'Order Variance Trend',
            ['Variance Increase' => 'green', 'Variance Decrease' => 'red', 'Net Variance' => 'blue']
        ],
    ];
@endphp

<div class="dashboard-page" id="dashboardPage">
    <div class="dashboard-monitoring" id="dashboardMonitoring" role="status">
        Monitoring:
        <strong id="dashboardScope">
            Semua Customer · Semua Car Model · —
        </strong>
    </div>

    <section class="dashboard-kpi-grid" aria-label="Ringkasan order" aria-describedby="dashboardMonitoring">
        @foreach ($kpis as $id => $label)
            <article class="card dashboard-kpi-card">
                <div class="kpi-label">{{ $label }}</div>
                <div class="kpi-value" id="{{ $id }}">-</div>
            </article>
        @endforeach
    </section>

    <section class="dashboard-chart-grid">
        @foreach ($charts as [$id, $title, $legends])
            <article class="card {{ $loop->last ? 'chart-full-width' : '' }}">
                <h2 class="card-heading dashboard-chart-header">
                    {{ $title }}
                    <span class="dashboard-chart-tag" data-chart-scope>
                        Semua Customer · Car Model 
                    </span>
                </h2>
                <div class="dashboard-chart-body" id="{{ $id }}">
                    Belum ada data
                </div>
            </article>
        @endforeach
    </section>

    <dialog class="modal" id="filterModal"
            aria-labelledby="filterModalTitle">
        <header class="modal-header">
            <h2 id="filterModalTitle">Dashboard Filter Grafik</h2>
            <button type="button"
                    class="modal-close"
                    data-close-modal
                    aria-label="Tutup">
                &times;
            </button>
        </header>

        <form id="dashboardFilterForm">
            <div class="modal-body">
                <div class="field">
                    <label for="dashboardCustomer">Customer</label>
                    <select class="form-control"
                            id="dashboardCustomer"
                            name="customer_id">
                        <option value="all">Semua Customer</option>
                        @foreach ($customers as $customer)
                            <option value="{{ $customer->Id }}">
                                {{ $customer->CustomerName }}{{ $customer->IsActive ? '' : ' (Nonaktif)' }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="dashboardModelType">Model Type</label>
                    <select class="form-control"
                            id="dashboardModelType"
                            name="car_model_id"
                            data-source-url="{{ route('car-models.index') }}"
                            aria-describedby="dashboardModelTypeStatus"
                            disabled>
                        <option value="all">Semua Model Type</option>
                    </select>

                    <small id="dashboardModelTypeStatus"
                        class="dashboard-field-status"
                        role="status"
                        aria-live="polite">
                        Belum ada Model Type yang tersedia.
                    </small>
                </div>

                <div class="field">
                    <label for="dashboardPeriod">Periode Mingguan</label>
                    <select class="form-control" id="dashboardPeriod" disabled>
                        <option value="">Belum ada periode</option>
                    </select>
                </div>
            </div>

            <footer class="modal-footer">
                <button type="button"
                        class="btn btn-secondary"
                        id="resetDashboardFilter">
                    Reset
                </button>
                <button type="submit"
                        class="btn btn-primary"
                        id="applyDashboardFilter">
                    Cari
                </button>
            </footer>
        </form>
    </dialog>
    @include('components.export-modal')
</div>
@endsection
