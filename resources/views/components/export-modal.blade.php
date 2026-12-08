<dialog class="modal export-modal" id="exportModal" aria-labelledby="exportModalTitle">
    <header class="modal-header">
        <h2 id="exportModalTitle">Export Laporan Excel</h2>
        <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
    </header>

    <form id="dashboardExportForm" method="dialog" autocomplete="off">
        <div class="modal-body">
            <div class="form-grid export-grid">
                <div class="field">
                    <label for="exportCustomer">Customer</label>
                    <select class="form-control" id="exportCustomer" name="customer_id"></select>
                </div>
                <div class="field">
                    <label for="exportModelType">Model Type</label>
                    <select class="form-control"
                            id="exportModelType"
                            name="car_model_id"
                            data-source-url="{{ route('car-models.index') }}"
                            aria-describedby="exportModelTypeStatus"
                            disabled>
                        <option value="all">Semua Model Type</option>
                    </select>

                    <small id="exportModelTypeStatus"
                        class="dashboard-field-status"
                        role="status"
                        aria-live="polite">
                        Belum ada Model Type yang tersedia.
                    </small>
                </div>
            </div>

            <fieldset class="export-group">
                <legend>Periode Data</legend>
                <p class="form-note" id="exportPeriodContext"></p>
                <input type="hidden" id="exportPeriod" name="period_id" disabled>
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

            <fieldset class="export-group">
                <legend>Jenis Export</legend>
                <div class="export-options">
                    <label><input type="radio" name="export_mode" value="all" checked> Semua Product No.</label>
                    <label><input type="radio" name="export_mode" value="products"> Pilih Product No tertentu</label>
                    <label><input type="radio" name="export_mode" value="cv"> Berdasarkan CV</label>
                </div>
            </fieldset>

            <fieldset class="export-group" id="exportProductMode" hidden disabled>
                <legend>Pemilihan Product No</legend>
                <div class="export-options">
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
                    <ul class="export-codes" id="exportProductRows" aria-label="Hasil pencarian Product No" hidden></ul>
                    <template id="exportProductRow">
                        <li><label><input type="checkbox"> <span></span></label></li>
                    </template>
                    <div class="export-actions" role="group" aria-label="Halaman hasil produk">
                        <button type="button" class="btn btn-secondary" id="exportProductsPrevious" disabled>Sebelumnya</button>
                        <button type="button" class="btn btn-secondary" id="exportProductsNext" disabled>Berikutnya</button>
                    </div>
                    <p id="exportSelectedProducts" role="status">0 produk terpilih</p>
                    <ul class="export-codes" id="exportSelectedProductCodes" aria-label="Produk terpilih" hidden></ul>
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
                    <p class="form-note">Belum Divalidasi</p>
                    <ul class="export-codes" id="exportParsedCodes" aria-label="Product No hasil parsing" hidden></ul>
                    <div class="export-actions" id="exportParsedPagination" role="group" aria-label="Halaman hasil parsing" hidden>
                        <p id="exportParsedRange" role="status"></p>
                        <button type="button" class="btn btn-secondary" id="exportParsedPrevious">Sebelumnya</button>
                        <button type="button" class="btn btn-secondary" id="exportParsedNext">Berikutnya</button>
                    </div>
                </fieldset>
            </fieldset>

            <fieldset class="export-group" id="exportCvMode" hidden disabled>
                <legend>Berdasarkan CV</legend>
                <div class="field">
                    <label for="exportCv">CV</label>
                    <select class="form-control" id="exportCv" name="cv_id" disabled aria-describedby="exportCvEmpty">
                        <option value="">Belum ada data CV</option>
                    </select>
                    <p class="form-note" id="exportCvEmpty">Pilihan CV akan tersedia setelah Master CV terhubung.</p>
                </div>
            </fieldset>

            <section class="export-summary" aria-labelledby="exportSummaryTitle">
                <h3 id="exportSummaryTitle">Ringkasan Export</h3>
                <dl>
                    <dt>Customer</dt><dd id="exportSummaryCustomer"></dd>
                    <dt>Model Type</dt><dd id="exportSummaryModel"></dd>
                    <dt>Periode Data</dt><dd id="exportSummaryPeriod"></dd>
                    <dt>Jenis Export</dt><dd id="exportSummaryMode"></dd>
                    <dt>Product No dimasukkan</dt><dd id="exportSummaryCodes">0</dd>
                </dl>
                <p class="form-note" id="exportUnavailable">Export Excel belum tersedia. Backend export belum terhubung.</p>
            </section>
        </div>

        <footer class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
            <button type="submit" class="btn btn-primary" aria-describedby="exportUnavailable" disabled>Export Excel</button>
        </footer>
    </form>
</dialog>
