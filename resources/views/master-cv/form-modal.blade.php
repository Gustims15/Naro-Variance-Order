<dialog class="modal" id="manualCvModal" aria-labelledby="manualCvTitle">
    <header class="modal-header">
        <h2 id="manualCvTitle">Mapping CV</h2>
        <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
    </header>
    <form method="post" action="{{ route('master-cv.manual') }}" data-cv-fetch="manual">
        @csrf
        <input type="hidden" name="operation" value="create">
        <input type="hidden" name="mapping_id">
        <div class="modal-body">
            <p data-cv-fetch-error class="customer-alert" role="alert" hidden></p>
            <div class="field">
                <label for="cvProduct">Product No.</label>
                <input type="text" class="form-control" id="cvProduct" name="product_no"
                       autocomplete="off" required>
            </div>
            <div class="field" data-cv-code-field>
                <label for="cvCode">CV</label>
                <input type="text" class="form-control" id="cvCode" name="cv" autocomplete="off">
            </div>
        </div>
        <footer class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
            <button type="submit" class="btn btn-primary">Simpan</button>
        </footer>
    </form>
</dialog>

