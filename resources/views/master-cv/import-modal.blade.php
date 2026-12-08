<dialog class="modal" id="importCvModal" aria-labelledby="importCvTitle" @if ($errors->importCv->any()) data-cv-reopen @endif>
    <header class="modal-header">
        <h2 id="importCvTitle">Import Excel CV</h2>
        <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
    </header>
    <form method="post" action="{{ route('master-cv.upload') }}" enctype="multipart/form-data" data-cv-submit>
        @csrf
        <div class="modal-body">
            @if ($errors->importCv->any())
                <div class="customer-alert" role="alert">
                    @foreach ($errors->importCv->all() as $message)<p>{{ $message }}</p>@endforeach
                </div>
            @endif
            <div class="field">
                <label for="cvExcelFile">Pilih file Excel</label>
                <input type="file" class="form-control" id="cvExcelFile" name="file" accept=".xlsx,.xls"
                       aria-describedby="cvExcelRequirements cvExcelStatus" data-max-bytes="{{ $uploadLimit }}" required>
                <p class="form-note" id="cvExcelRequirements">XLSX atau XLS, maksimum {{ number_format($uploadLimit / 1048576, 1, ',', '.') }} MiB dan 25.000 baris di bawah header. Gunakan kolom Product No. dan CV.</p>
                <p class="form-note" id="cvExcelStatus" role="status" hidden></p>
            </div>
        </div>
        <footer class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
            <button type="submit" class="btn btn-primary">Unggah dan Tinjau</button>
        </footer>
    </form>
</dialog>

