<dialog class="modal" id="exportModal"
        aria-labelledby="exportModalTitle">

    <header class="modal-header">
        <h2 id="exportModalTitle">Export Variance Order</h2>
        <button type="button"
                class="modal-close"
                data-close-modal
                aria-label="Tutup">
            &times;
        </button>
    </header>

    <form id="dashboardExportForm" method="POST">
        @csrf
        <div class="modal-body">
            <div class="field">
                <label for="exportCustomer">Customer</label>
                <select class="form-control"
                        id="exportCustomer"
                        name="customer_id"
                        required
                        disabled>
                    <option value="">Belum ada Customer</option>
                </select>
            </div>

            <div class="field">
                <label for="exportStartDate">Periode Awal</label>
                <input class="form-control"
                       type="date"
                       id="exportStartDate"
                       name="start_date"
                       required>
            </div>

            <div class="field">
                <label for="exportEndDate">Periode Akhir</label>
                <input class="form-control"
                       type="date"
                       id="exportEndDate"
                       name="end_date"
                       required>
            </div>
        </div>

        <footer class="modal-footer">
            <button type="button"
                    class="btn btn-secondary"
                    data-close-modal>
                Batal
            </button>

            <button type="button"
                    class="btn btn-primary"
                    disabled>
                Export Excel
            </button>
        </footer>
    </form>

</dialog>