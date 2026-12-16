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
                    <small class="kpi-context" id="dashboardProductContext">Snapshot minggu terakhir</small>
                @elseif ($id === 'kpiTotalOrderQty')
                    <small class="kpi-context" id="dashboardQtyContext">Total Qty snapshot minggu terakhir</small>
                @else
                    <small class="kpi-context">Order yang dapat dibandingkan</small>
                @endif
            </article>
        @endforeach
    </section>

    <section class="dashboard-chart-grid" aria-label="Analisis order">
        <article class="card dashboard-chart-card">
            <header class="dashboard-chart-header">
                <h2>Order Trend</h2>
                <span class="dashboard-chart-tag" id="trendContext">Total Qty per snapshot mingguan</span>
            </header>
            <div class="dashboard-chart-body" id="orderTrendChart">Memuat data...</div>
        </article>
        <article class="card dashboard-chart-card">
            <header class="dashboard-chart-header">
                <h2>Actual vs Forecast</h2>
                <span class="dashboard-chart-tag">Qty sebanding per SR Issue Date · forecast sebelum aktual</span>
            </header>
            <div class="dashboard-chart-body" id="actualForecastChart">Memuat data...</div>
        </article>
        <article class="card dashboard-chart-card">
            <header class="dashboard-chart-header">
                <h2>Order Variance</h2>
                <span class="dashboard-chart-tag" id="varianceContext">Perubahan terhadap snapshot sebelumnya</span>
            </header>
            <div class="dashboard-chart-body" id="orderVarianceChart">Memuat data...</div>
        </article>
        <article class="card dashboard-chart-card">
            <header class="dashboard-chart-header">
                <h2>Variance Distribution</h2>
                <span class="dashboard-chart-tag" id="distributionContext">Klasifikasi snapshot minggu terakhir</span>
            </header>
            <div class="dashboard-chart-body" id="varianceDistributionChart">Memuat data...</div>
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

                <fieldset class="dashboard-period-mode">
                    <legend>Jenis Periode</legend>
                    <label><input type="radio" name="dashboard_mode" value="weekly" checked> Weekly</label>
                    <label><input type="radio" name="dashboard_mode" value="monthly"> Monthly</label>
                </fieldset>
                <div class="dashboard-date-grid" id="dashboardWeeklyFields">
                    <div class="field">
                        <label for="dashboardStartDate">Tanggal Awal</label>
                        <input class="form-control" type="date" id="dashboardStartDate">
                    </div>
                    <div class="field">
                        <label for="dashboardEndDate">Tanggal Akhir</label>
                        <input class="form-control" type="date" id="dashboardEndDate">
                    </div>
                </div>
                <div class="dashboard-date-grid" id="dashboardMonthlyFields" hidden>
                    <div class="field">
                        <label for="dashboardYear">Tahun</label>
                        <select class="form-control" id="dashboardYear"></select>
                    </div>
                    <div class="field">
                        <label for="dashboardMonth">Bulan</label>
                        <select class="form-control" id="dashboardMonth"></select>
                    </div>
                </div>
                <small class="dashboard-field-status" id="dashboardPeriodStatus" role="status"></small>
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
