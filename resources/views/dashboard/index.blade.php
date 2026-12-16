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
        'kpiTotalOrderQty' => 'Total Order Qty',
        'kpiNetVariance' => 'Selisih Order',
        'kpiVarianceRate' => 'Perubahan Order',
    ];
@endphp

<div class="dashboard-page" id="dashboardPage" data-dashboard-url="{{ route('dashboard') }}">
    <div class="dashboard-monitoring" id="dashboardMonitoring">
        <strong id="dashboardScope">Semua Customer · Semua Model Type</strong>
        <span id="dashboardStatus" role="status" aria-live="polite">Memuat data...</span>
    </div>

    <section class="dashboard-kpi-grid" aria-label="Ringkasan order" aria-describedby="dashboardMonitoring">
        @foreach ($kpis as $id => $label)
            <article class="card dashboard-kpi-card">
                <div class="kpi-label">{{ $label }}</div>
                <div class="kpi-value" id="{{ $id }}">—</div>
                @if ($id === 'kpiTotalProducts')
                    <small class="kpi-context">Produk per customer dan model</small>
                @elseif ($id === 'kpiTotalOrderQty')
                    <small class="kpi-context">Seluruh periode pada snapshot</small>
                @else
                    <small class="kpi-context">Order yang dapat dibandingkan</small>
                @endif
            </article>
        @endforeach
    </section>

    <section class="dashboard-chart-grid" aria-label="Analisis order">
        <article class="card dashboard-chart-card chart-full-width">
            <header class="dashboard-chart-header dashboard-trend-header">
                <div>
                    <h2>Order Trend</h2>
                    <span class="dashboard-chart-tag">Per SR Issue Date · order sebanding</span>
                    <div id="dashboardComparisonSources" class="dashboard-comparison-sources" hidden></div>
                </div>
                <div class="dashboard-chart-legend" aria-label="Legenda grafik">
                    <span><i class="legend-dot legend-previous"></i>Previous Order</span>
                    <span><i class="legend-dot legend-current"></i>Current Order</span>
                </div>
            </header>
            <div class="dashboard-chart-body" id="orderVarianceTrendChart">Memuat data...</div>
        </article>

        <article class="card dashboard-chart-card">
            <header class="dashboard-chart-header">
                <h2>Variance Distribution</h2>
                <span class="dashboard-chart-tag">Jumlah produk dianalisis</span>
            </header>
            <div class="dashboard-chart-body" id="varianceDistributionChart">Memuat data...</div>
        </article>

        <article class="card dashboard-chart-card">
            <header class="dashboard-chart-header">
                <h2>Order by Model Type</h2>
                <span class="dashboard-chart-tag">Kontribusi terhadap total Qty</span>
            </header>
            <div class="dashboard-chart-body" id="orderByModelChart">Memuat data...</div>
        </article>
    </section>

    <dialog class="modal" id="filterModal"
            aria-labelledby="filterModalTitle">
        <header class="modal-header">
            <h2 id="filterModalTitle">Filter Dashboard</h2>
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
                    <select class="form-control" id="dashboardPeriod" aria-describedby="dashboardPeriodStatus" disabled>
                        <option value="">Memuat periode...</option>
                    </select>
                    <small class="dashboard-field-status" id="dashboardPeriodStatus" role="status"></small>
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
                    Terapkan
                </button>
            </footer>
        </form>
    </dialog>
    @include('components.export-modal')
</div>
@endsection
