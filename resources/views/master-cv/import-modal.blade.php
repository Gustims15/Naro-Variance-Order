<dialog class="modal" id="importCvModal" aria-labelledby="importCvTitle">
    <header class="modal-header">
        <h2 id="importCvTitle">Import Excel</h2>
        <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
    </header>
    <form method="post" action="{{ route('master-cv.upload') }}" enctype="multipart/form-data" data-cv-fetch="upload">
        @csrf
        <div class="modal-body">
            <p data-cv-fetch-error class="customer-alert" role="alert" hidden></p>
            <div class="field">
                <label for="cvExcelFile">Pilih file Excel</label>
                <input type="file" class="form-control" id="cvExcelFile" name="file" accept=".xlsx,.xls"
                       aria-describedby="cvExcelRequirements cvExcelStatus" data-max-bytes="{{ $uploadLimit }}" required>
                <p class="form-note" id="cvExcelRequirements">XLS dan XLSX, maksimal {{ number_format($uploadLimit / 1048576, 1, ',', '.') }} MiB dan 25.000 baris data. Kolom Product No. dan CV mendukung Text, Number, dan hasil formula terakhir yang tersimpan.</p>
                <div class="cv-selected-file" hidden>
                    <span id="cvExcelStatus" role="status"></span>
                    <button type="button" class="btn btn-secondary" data-cv-replace-file>Ganti File</button>
                </div>
            </div>
        </div>
        <footer class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
            <button type="submit" class="btn btn-primary">Unggah dan Tinjau</button>
        </footer>
    </form>
</dialog>

