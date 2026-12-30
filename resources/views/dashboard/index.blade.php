@extends('layouts.app')

@section('title', 'Dashboard')

@section('navbar-context')
    <div class="dashboard-navbar-scope" role="group" aria-label="Filter dashboard aktif" aria-live="polite">
        <span class="dashboard-scope-chip dashboard-scope-maker">
            <strong id="dashboardScopeCarMaker" class="dashboard-scope-value">Pilih CarMaker</strong>
        </span>
        <span class="dashboard-scope-chip dashboard-scope-lane">
            <strong id="dashboardScopeCarLane" class="dashboard-scope-value">Pilih CarLane</strong>
        </span>
        <span class="dashboard-scope-chip dashboard-scope-period">
            <strong id="dashboardScopePeriod" class="dashboard-scope-value">Weekly</strong>
        </span>
    </div>
@endsection

@section('navbar-actions')

    <div class="navbar-actions">
    <button type="button"
            class="btn btn-secondary"
            id="openFilterModal"
            data-open-modal="filterModal"
            title="Filter"
            aria-label="Filter">
        <svg xmlns="http://www.w3.org/2000/svg"
             width="18"
             height="18"
             viewBox="0 0 24 24"
             fill="none"
             stroke="currentColor"
             stroke-width="2"
             stroke-linecap="round"
             stroke-linejoin="round"
             aria-hidden="true">
            <path d="M22 3H2l8 9.46V19l4 2v-8.54L22 3z"/>
        </svg>
        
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
    <section class="dashboard-kpi-grid" aria-label="Ringkasan order">
        @foreach ($kpis as $id => $label)
            <article class="card dashboard-kpi-card">
                <div class="kpi-label">{{ $label }}</div>
                <div class="kpi-value" id="{{ $id }}">—</div>
                @if ($id === 'kpiTotalProducts')
                    <small class="kpi-context" id="dashboardProductContext">Produk pada periode terpilih</small>
                @elseif ($id === 'kpiTotalOrderQty')
                    <small class="kpi-context" id="dashboardQtyContext">Qty pada periode terpilih</small>
                @else
                    <small class="kpi-context">Order yang dapat dibandingkan</small>
                @endif
            </article>
        @endforeach
    </section>

    <div class="dashboard-data-notice" id="dashboardStatus" role="status" aria-live="polite" data-state="idle"></div>

    <section class="dashboard-chart-grid" aria-label="Analisis order">
        <article class="card dashboard-chart-card">
            <header class="dashboard-chart-header">
                <h2>Order Trend</h2>
                <span class="dashboard-chart-tag" id="trendContext">Total Qty per snapshot mingguan</span>
            </header>
            <div class="dashboard-chart-body" id="orderTrendChart">Pilih filter untuk menampilkan data.</div>
        </article>
        <article class="card dashboard-chart-card">
            <header class="dashboard-chart-header">
                <h2>Forecast vs Actual</h2>
                <span class="dashboard-chart-tag">Qty per SR Issue Date </span>
            </header>
            <div class="dashboard-chart-body" id="actualForecastChart">Pilih filter untuk menampilkan data.</div>
        </article>
        <article class="card dashboard-chart-card">
            <header class="dashboard-chart-header">
                <h2>Order Variance</h2>
                <span class="dashboard-chart-tag" id="varianceContext">Perubahan terhadap snapshot sebelumnya</span>
            </header>
            <div class="dashboard-chart-body" id="orderVarianceChart">Pilih filter untuk menampilkan data.</div>
        </article>
        <article class="card dashboard-chart-card">
            <header class="dashboard-chart-header">
                <h2>Order by Family</h2>
                <span class="dashboard-chart-tag" id="orderFamilyContext">Qty SR terakhir</span>
            </header>
            <div class="dashboard-chart-body" id="orderFamilyChart">Pilih filter untuk menampilkan data.</div>
        </article>
    </section>

    <dialog class="modal" id="filterModal"
            aria-labelledby="filterModalTitle">
        <form id="dashboardFilterForm">
            <header class="modal-header">
                <h2 id="filterModalTitle">Filter Dashboard</h2>
                <fieldset class="dashboard-period-mode" aria-label="Jenis periode">
                    <label><input type="radio" name="dashboard_mode" value="weekly" checked> Weekly</label>
                    <label><input type="radio" name="dashboard_mode" value="monthly"> Monthly</label>
                </fieldset>
                <button type="button"
                        class="modal-close"
                        data-close-modal
                        aria-label="Tutup">
                    &times;
                </button>
            </header>

            <div class="modal-body">
                <div class="dashboard-filter-scope">
                    <div class="field">
                        <label for="dashboardCarMaker">CarMaker</label>
                        <select class="form-control"
                                id="dashboardCarMaker"
                                name="customer_id" required>
                            <option value="" selected>Pilih CarMaker</option>
                            @foreach ($carmakers as $carmaker)
                                <option value="{{ $carmaker->Id }}" data-name="{{ $carmaker->CarMakerName }}">
                                    {{ $carmaker->CarMakerName }}{{ $carmaker->IsActive ? '' : ' (Nonaktif)' }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="field">
                        <label for="dashboardModelType">CarLane</label>
                        <select class="form-control"
                                id="dashboardModelType"
                                name="model_id"
                                required
                                data-source-url="{{ route('car-models.index') }}"
                                aria-describedby="dashboardModelTypeStatus"
                                disabled>
                            <option value="" selected>Pilih CarLane</option>
                        </select>
                    </div>
                </div>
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
                <div class="dashboard-filter-status">
                    <small id="dashboardModelTypeStatus"
                           class="dashboard-field-status"
                           role="status"
                           aria-live="polite">Pilih CarMaker terlebih dahulu.</small>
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
                        id="applyDashboardFilter" disabled>
                    Terapkan Filter
                </button>
            </footer>
        </form>
    </dialog>
    @include('components.export-modal')
</div>
@endsection
