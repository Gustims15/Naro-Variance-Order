@if ($state['step'] === 'layout')
    <form method="post" action="{{ route('master-cv.layout', $draft) }}" class="review-modal-stack" data-cv-fetch="layout">
        @csrf
        <div class="modal-body review-modal-body">
            <p data-cv-fetch-error class="customer-alert" role="alert" hidden></p>
            <dl class="cv-file-details"><dt>Nama file</dt><dd>{{ $state['filename'] }}</dd></dl>
            <p class="form-note">Pilih worksheet, baris judul, dan kolom yang berisi Product No. serta CV.</p>
            <div class="cv-layout-form">
                <div class="field">
                    <label for="cvWorksheet">Worksheet</label>
                    <select class="form-control" name="worksheet" id="cvWorksheet" required>
                        <option value="">Pilih worksheet</option>
                        @foreach ($state['layout']['sheets'] as $sheet)
                            <option value="{{ $sheet }}">{{ $sheet }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="cvHeaderRow">Baris Judul</label>
                    <input class="form-control" id="cvHeaderRow" type="number" min="1" max="1048575" name="header_row" required>
                </div>
                <div class="field">
                    <label for="cvProductColumn">Kolom Product No.</label>
                    <input class="form-control" id="cvProductColumn" type="text" maxlength="3" pattern="[A-Za-z]{1,3}" name="product_column" required>
                </div>
                <div class="field">
                    <label for="cvCodeColumn">Kolom CV</label>
                    <input class="form-control" id="cvCodeColumn" type="text" maxlength="3" pattern="[A-Za-z]{1,3}" name="cv_column" required>
                </div>
            </div>
        </div>
        <footer class="modal-footer">
            <button type="button" class="btn btn-secondary" data-cv-retry-upload>Ganti File</button>
            <button type="button" class="btn btn-secondary" data-cv-close-review>Batal</button>
            <button type="submit" class="btn btn-primary">Tinjau Data</button>
        </footer>
    </form>
@else
    @php($preview = $state['preview'])
    @php($changeCount = $preview['counts']['new'] + $preview['counts']['changed'] + $preview['counts']['deactivated'])
    <form method="post" action="{{ route('master-cv.commit', $draft) }}" class="review-modal-stack" data-cv-fetch="commit">
        @csrf
        <div class="modal-body review-modal-body">
            <p data-cv-fetch-error class="customer-alert" role="alert" hidden></p>
            @if ($notice)
                <p class="customer-alert" role="status">{{ $notice }}</p>
            @endif
            <dl class="cv-file-details"><dt>Nama file</dt><dd>{{ $state['filename'] }}</dd></dl>
            <dl class="cv-metrics">
                @foreach ([
                    'Total Produk' => $preview['products'],
                    'Data Baru' => $preview['counts']['new'],
                    'CV Berubah' => $preview['counts']['changed'],
                    'Tidak Berubah' => $preview['counts']['unchanged'],
                    'Peringatan' => $preview['warning_count'],
                    'Kesalahan' => $preview['error_count'],
                ] as $label => $value)
                    <div><dt>{{ $label }}</dt><dd>{{ number_format($value, 0, ',', '.') }}</dd></div>
                @endforeach
            </dl>
            <p class="form-note">{{ number_format($preview['input_rows'], 0, ',', '.') }} baris input · {{ number_format($preview['duplicates'], 0, ',', '.') }} duplikat · {{ number_format($preview['counts']['deactivated'], 0, ',', '.') }} dinonaktifkan</p>
            @if ($preview['error_count'] === 0 && $preview['warning_count'] === 0)
                <p class="customer-alert customer-alert-success" role="status">Seluruh data valid. {{ $changeCount ? 'Tinjau ringkasan sebelum menyimpan.' : 'Tidak ada perubahan mapping yang perlu disimpan.' }}</p>
            @endif
            @foreach (['errors' => 'Kesalahan', 'warnings' => 'Peringatan'] as $key => $label)
                @if ($preview[$key] !== [])
                    <details class="cv-issues" open>
                        <summary>{{ $label }} @if ($preview[$key === 'errors' ? 'error_count' : 'warning_count'] > count($preview[$key]))(50 temuan pertama)@endif</summary>
                        <ul>
                            @foreach ($preview[$key] as $issue)
                                <li>
                                    @isset($issue['worksheet'])<strong>{{ $issue['worksheet'] }}!{{ $issue['column'] }}{{ $issue['row'] }}</strong>@endisset
                                    {{ $issue['message'] }}
                                </li>
                            @endforeach
                        </ul>
                    </details>
                @endif
            @endforeach
            @if ($preview['error_count'] > 0)
                <p role="alert">Perbaiki kesalahan di Excel, lalu unggah file yang sudah diperbaiki atau pilih file lain.</p>
            @elseif ($changeCount > 0 && $preview['warning_count'] > 0)
                <label class="cv-review-acknowledgement">
                    <input type="checkbox" name="acknowledge" value="1" required>
                    Saya telah meninjau peringatan dan ingin menyimpan perubahan.
                </label>
            @endif
        </div>
        <footer class="modal-footer">
            @if ($preview['error_count'] > 0)
                <button type="button" class="btn btn-secondary" data-cv-close-review>Tutup</button>
                <button type="button" class="btn btn-primary" data-cv-retry-upload>Ganti File</button>
            @elseif ($changeCount === 0)
                <button type="button" class="btn btn-secondary" data-cv-close-review>Tutup</button>
            @else
                <input type="hidden" name="confirmation" value="{{ $preview['confirmation'] }}">
                <button type="button" class="btn btn-secondary" data-cv-close-review>Batal</button>
                <button type="submit" class="btn btn-primary" @disabled($preview['warning_count'] > 0)>Simpan Data ({{ number_format($changeCount, 0, ',', '.') }})</button>
            @endif
        </footer>
    </form>
@endif
