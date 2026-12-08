<dialog class="modal" id="manualCvModal" aria-labelledby="manualCvTitle" @if ($errors->manualCv->any()) data-cv-reopen @endif>
    <header class="modal-header">
        <h2 id="manualCvTitle">Mapping CV</h2>
        <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
    </header>
    <form method="post" action="{{ route('master-cv.manual') }}" data-cv-submit>
        @csrf
        <input type="hidden" name="operation" value="{{ old('operation', 'create') }}">
        <input type="hidden" name="mapping_id" value="{{ old('mapping_id') }}">
        <div class="modal-body">
            @if ($errors->manualCv->any())
                <div class="customer-alert" role="alert">
                    @foreach ($errors->manualCv->all() as $message)<p>{{ $message }}</p>@endforeach
                </div>
            @endif
            <div class="field">
                <label for="cvProduct">Product No.</label>
                <input type="text" class="form-control" id="cvProduct" name="product_no" value="{{ old('product_no') }}"
                       autocomplete="off" required>
            </div>
            <div class="field" data-cv-code-field>
                <label for="cvCode">CV</label>
                <input type="text" class="form-control" id="cvCode" name="cv" value="{{ old('cv') }}" autocomplete="off">
            </div>
            <div class="field" data-cv-reason-field>
                <label for="cvReason">Alasan</label>
                <textarea class="form-control" id="cvReason" name="reason" maxlength="500">{{ old('reason') }}</textarea>
            </div>
        </div>
        <footer class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
            <button type="submit" class="btn btn-primary">Tinjau Perubahan</button>
        </footer>
    </form>
</dialog>

