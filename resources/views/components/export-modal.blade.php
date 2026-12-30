@can('select-export-filters')
<dialog class="modal export-modal" id="exportModal" aria-labelledby="exportModalTitle">
    <header class="modal-header">
        <div class="export-heading">
            <span class="export-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h8M12 13v4"/></svg>
            </span>
            <div>
                <h2 id="exportModalTitle">Export Laporan Excel</h2>
            </div>
        </div>
        <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
    </header>

    <form id="dashboardExportForm" method="post" action="{{ route('exports.store') }}" autocomplete="off"
          data-options-url="{{ route('exports.options') }}" data-base-url="{{ url('/exports') }}" data-user-id="{{ auth()->id() }}">
        @csrf
        <div class="modal-body">
            <fieldset id="exportInputs" class="export-inputs">
                <fieldset class="export-cycle">
                    <legend class="export-sr-only">Jenis Laporan</legend>
                    <div class="export-cycle-options">
                        <p class="export-nav-title" aria-hidden="true">Laporan</p>
                        <label>
                            <input type="radio" name="report_period" value="weekly" checked>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18M7 14h3m4 0h3M7 17h3"/></svg>
                            <span>Weekly Report</span>
                        </label>
                        <label>
                            <input type="radio" name="report_period" value="monthly">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18M7 14h10M7 17h10"/></svg>
                            <span>Monthly Report</span>
                        </label>
                        <label>
                            <input type="radio" name="report_period" value="monthly_summary">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M7 17v-4m5 4V7m5 10v-6"/></svg>
                            <span>Monthly Summary</span>
                        </label>
                        <p class="export-nav-title export-nav-divider" aria-hidden="true">Perubahan order</p>
                        <label>
                            <input type="radio" name="report_period" value="new_product">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 7 9-4 9 4v10l-9 4-9-4V7Zm0 0 9 4 9-4m-9 4v10"/><path d="m7.5 5 9 4"/></svg>
                            <span>New Product</span>
                        </label>
                        <label>
                            <input type="radio" name="report_period" value="new_order">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9l-6-6Zm0 0v6h6M8 15h8m-4-4v8"/></svg>
                            <span>New Order</span>
                        </label>
                    </div>
                </fieldset>

                <div class="export-config">
                    <h3 class="export-section-title">Data dan periode</h3>

                    <div class="field">
                        <label for="exportCarMaker">CarMaker</label>
                        <div class="export-picker" id="exportCarMakerPicker">
                            <button type="button" class="form-control export-picker-trigger" id="exportCarMaker"
                                    aria-expanded="false" aria-controls="exportCarMakerPanel" aria-describedby="exportCarMakerHint">
                                <span data-picker-caption>Semua CarMaker</span>
                                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m5 7.5 5 5 5-5"/></svg>
                            </button>
                            <div class="export-picker-panel" id="exportCarMakerPanel" hidden>
                                <input type="search" class="form-control" data-picker-search placeholder="Cari carmaker..." aria-label="Cari carmaker" autocomplete="off">
                                <label class="export-picker-option export-picker-all"><input type="checkbox" data-picker-all checked> <span>Semua CarMaker</span></label>
                                <button type="button" class="btn btn-secondary" data-picker-clear disabled>Hapus pilihan</button>
                                <div class="export-picker-list" data-picker-list role="group" aria-label="Pilihan carmaker"></div>
                                <p class="form-note" data-picker-status role="status" aria-live="polite"></p>
                            </div>
                        </div>
                        <small id="exportCarMakerHint">Bisa pilih beberapa carmaker.</small>
                    </div>
                    <div class="field">
                        <label for="exportModelType">CarLane</label>
                        <select class="form-control"
                                id="exportModelType"
                                name="car_model_id"
                                aria-describedby="exportModelTypeStatus"
                                disabled>
                            <option value="all">Semua CarLane</option>
                        </select>

                        <small id="exportModelTypeStatus"
                            class="dashboard-field-status"
                            role="status"
                            aria-live="polite">
                            Belum ada CarLane yang tersedia.
                        </small>
                    </div>
                    <fieldset class="export-period-row" id="weeklyPeriodFilters">
                        <legend class="export-sr-only">Periode Data</legend>
                        <div class="form-grid export-grid">
                            <div class="field">
                                <label for="exportStartDate">Periode Awal</label>
                                <input class="form-control" type="date" id="exportStartDate" name="start_date" required>
                            </div>
                            <div class="field">
                                <label for="exportEndDate">Periode Akhir</label>
                                <input class="form-control" type="date" id="exportEndDate" name="end_date" required>
                            </div>
                        </div>
                    </fieldset>

                    <fieldset class="export-period-row" id="monthlyPeriodFilters" hidden disabled>
                        <legend class="export-sr-only">Periode Laporan</legend>
                        <div class="form-grid export-grid">
                            <div class="field">
                                <label for="exportTimeChartYear">Tahun</label>
                                <select class="form-control" id="exportTimeChartYear" name="time_chart_year" required disabled>
                                    <option value="">Pilih tahun</option>
                                </select>
                            </div>
                            <div class="field">
                                <label for="exportTimeChartMonth">Bulan</label>
                                <select class="form-control" id="exportTimeChartMonth" name="time_chart_month" required disabled>
                                    <option value="">Pilih bulan</option>
                                </select>
                            </div>
                        </div>
                    </fieldset>

                    <fieldset class="export-period-row" id="summaryPeriodFilters" hidden disabled>
                        <legend class="export-sr-only">Rentang TIME CHART MONTH</legend>
                        <div class="form-grid export-grid">
                            <div class="field">
                                <label for="exportSummaryStart">Bulan Awal</label>
                                <select class="form-control" id="exportSummaryStart" required disabled>
                                    <option value="">Pilih bulan awal</option>
                                </select>
                            </div>
                            <div class="field">
                                <label for="exportSummaryEnd">Bulan Akhir</label>
                                <select class="form-control" id="exportSummaryEnd" required disabled>
                                    <option value="">Pilih bulan akhir</option>
                                </select>
                            </div>
                        </div>
                    </fieldset>

                    <fieldset class="field" id="summaryGroupingFilters" hidden disabled>
                        <label for="exportSummaryGrouping">Pengelompokan Laporan</label>
                        <select class="form-control" id="exportSummaryGrouping" name="summary_grouping">
                            <option value="family" selected>Family</option>
                            @can('export-by-cv')
                                <option value="family_cv">Family + CV</option>
                            @endcan
                        </select>
                    </fieldset>

                    <div class="field">
                        <label for="exportFamily">Family</label>
                        <div class="export-picker" id="exportFamilyPicker">
                            <button type="button" class="form-control export-picker-trigger" id="exportFamily" disabled
                                    aria-expanded="false" aria-controls="exportFamilyPanel" aria-describedby="exportFamilyEmpty">
                                <span data-picker-caption>Semua Family</span>
                                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m5 7.5 5 5 5-5"/></svg>
                            </button>
                            <div class="export-picker-panel" id="exportFamilyPanel" hidden>
                                <input type="search" class="form-control" data-picker-search placeholder="Cari Family..." aria-label="Cari Family" autocomplete="off">
                                <label class="export-picker-option export-picker-all"><input type="checkbox" data-picker-all checked> <span>Semua Family</span></label>
                                <button type="button" class="btn btn-secondary" data-picker-clear disabled>Hapus pilihan</button>
                                <div class="export-picker-list" data-picker-list role="group" aria-label="Pilihan Family"></div>
                                <p class="form-note" data-picker-status role="status" aria-live="polite"></p>
                            </div>
                        </div>
                        <p class="form-note" id="exportFamilyEmpty">Mengikuti CarMaker, CarLane, dan periode.</p>
                    </div>
                    <fieldset class="field" id="weeklyReportType">
                        <label for="exportReportType" id="exportReportTypeTitle">Tipe Laporan</label>
                        <select class="form-control" id="exportReportType" name="report_type" aria-labelledby="exportReportTypeTitle">
                            <option value="ORDER">Rekap Order</option>
                            <option value="ORDER_VARIANCE">Rekap Order + Variance</option>
                        </select>
                    </fieldset>

                    <fieldset class="export-scope" id="weeklyExportMode">
                        <label for="exportMode" class="export-section-title">Cakupan produk</label>
                        <select class="form-control" id="exportMode" name="export_mode">
                            <option value="all" selected>Semua Product No.</option>
                            <option value="products">Pilih Product No tertentu</option>
                            <option value="cv">Berdasarkan CV</option>
                        </select>
                    </fieldset>

                    <fieldset class="export-group" id="exportProductMode" hidden disabled>
                        <legend>Pemilihan Product No</legend>
                        <div class="export-options export-selection-options">
                            <label><input type="radio" name="product_selection" value="list" checked> Daftar produk</label>
                            <label><input type="radio" name="product_selection" value="paste"> Paste Product No</label>
                        </div>

                        <fieldset class="export-panel" id="exportProductList">
                            <div class="field">
                                <label for="exportProductSearch">Cari Product No</label>
                                <input type="search" class="form-control" id="exportProductSearch">
                            </div>
                            <div class="export-actions">
                                <label><input type="checkbox" id="exportSelectVisible" disabled> Pilih semua pada halaman hasil ini</label>
                                <button type="button" class="btn btn-secondary" id="exportClearProducts" disabled>Hapus pilihan</button>
                            </div>
                            <p class="form-note" id="exportProductState" role="status">Daftar produk belum tersedia.</p>
                            <div class="export-options" id="exportProductResults"></div>
                            <div class="export-actions" role="group" aria-label="Halaman hasil produk">
                                <button type="button" class="btn btn-secondary" id="exportProductsPrevious" disabled>Sebelumnya</button>
                                <button type="button" class="btn btn-secondary" id="exportProductsNext" disabled>Berikutnya</button>
                            </div>
                            <p id="exportSelectedProducts" role="status">0 produk terpilih</p>
                        </fieldset>

                        <fieldset class="export-panel" id="exportProductPaste" hidden disabled>
                            <div class="field">
                                <label for="exportProductInput">Daftar Product No dari Excel</label>
                                <textarea class="form-control" id="exportProductInput" rows="4"
                                          spellcheck="false" aria-describedby="exportPasteHint"></textarea>
                                <p class="form-note" id="exportPasteHint">Pisahkan kode dengan baris baru, tab, koma, atau titik koma.</p>
                            </div>

                            <div class="export-actions">
                                <p role="status" id="exportPasteCounts">Total input 0 · Product No unik 0 · Duplikasi 0</p>
                                <button type="button" class="btn btn-secondary" id="exportResetPaste" disabled>Reset</button>
                            </div>
                            <p class="form-note">Product No divalidasi saat permintaan dikirim.</p>
                            <ul class="export-codes" id="exportParsedCodes" aria-label="Product No hasil parsing" hidden></ul>
                            <div class="export-actions" id="exportParsedPagination" role="group" aria-label="Halaman hasil parsing" hidden>
                                <p id="exportParsedRange" role="status"></p>
                                <button type="button" class="btn btn-secondary" id="exportParsedPrevious">Sebelumnya</button>
                                <button type="button" class="btn btn-secondary" id="exportParsedNext">Berikutnya</button>
                            </div>
                        </fieldset>
                    </fieldset>

                    <fieldset class="export-cv-field" id="exportCvMode" hidden disabled>
                        <div class="field">
                            <label for="exportCv" id="exportCvTitle">Berdasarkan CV</label>
                            <div class="export-picker" id="exportCvPicker">
                                <button type="button" class="form-control export-picker-trigger" id="exportCv" disabled
                                        aria-expanded="false" aria-controls="exportCvPanel" aria-describedby="exportCvEmpty">
                                    <span data-picker-caption aria-live="polite">0 CV dipilih</span>
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m5 7.5 5 5 5-5"/></svg>
                                </button>
                                <div class="export-picker-panel" id="exportCvPanel" hidden>
                                    <input type="search" class="form-control" data-picker-search placeholder="Cari CV..." aria-label="Cari CV" autocomplete="off">
                                    <label class="export-picker-option export-picker-all"><input type="checkbox" data-picker-all> <span>Pilih semua CV</span></label>
                                    <button type="button" class="btn btn-secondary" data-picker-clear disabled>Hapus pilihan</button>
                                    <div class="export-picker-list" data-picker-list role="group" aria-label="Pilihan CV"></div>
                                    <p class="form-note" data-picker-status role="status" aria-live="polite"></p>
                                </div>
                            </div>
                            <p class="form-note" id="exportCvEmpty">CV mengikuti data masing-masing snapshot.</p>
                        </div>
                    </fieldset>
                </div>
            </fieldset>
        </div>

        <footer class="modal-footer">
            <div class="export-progress" id="exportProgress" hidden>
                <div class="export-progress-header">
                    <span class="export-progress-indicator" aria-hidden="true"></span>
                    <strong id="exportProgressTitle" role="status" aria-live="polite">Memproses laporan...</strong>
                    <span id="exportProgressPercent" class="export-progress-percent" aria-hidden="true">0%</span>
                </div>
                <div class="export-progress-track" id="exportProgressTrack" role="progressbar"
                     aria-label="Tahapan export selesai" aria-valuemin="0" aria-valuemax="100">
                    <span class="export-progress-fill" id="exportProgressFill"></span>
                </div>
                <div class="export-progress-detail">
                    <span id="exportProgressCarMakers"></span>
                    <span id="exportProgressCaption">Tahapan selesai</span>
                </div>
            </div>
            <p class="form-note" id="exportUnavailable" role="status" aria-live="polite" hidden></p>
            <button type="button" class="btn btn-secondary" id="exportRetryDownload" hidden>Unduh Ulang</button>
            <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
            <button type="submit" class="btn btn-primary" aria-describedby="exportUnavailable"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 16v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/></svg>Export Excel</button>
        </footer>
    </form>
</dialog>
@endcan
