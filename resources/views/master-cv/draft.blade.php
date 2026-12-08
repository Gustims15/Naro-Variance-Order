@extends('layouts.app')
@section('title', 'Tinjau Perubahan Master CV')

@section('content')
<div class="page-stack" id="masterCvPage">
    <section class="card" aria-labelledby="cvDraftTitle">
        <header class="card-heading users-toolbar">
            <h2 id="cvDraftTitle" class="customers-title">{{ $state['step'] === 'layout' ? 'Struktur Workbook' : 'Tinjau Perubahan' }}</h2>
            <a href="{{ route('master-cv.index') }}" class="btn btn-secondary">Kembali ke Master CV</a>
        </header>
        <div class="card-body">
            @if (session('status'))
                <p class="customer-alert" role="status">{{ session('status') }}</p>
            @endif
            @if ($errors->any())
                <div class="customer-alert" role="alert">@foreach ($errors->all() as $message)<p>{{ $message }}</p>@endforeach</div>
            @endif

            @if (isset($state['filename']))
                <p class="cv-text"><strong>Nama file</strong> {{ $state['filename'] }}</p>
            @endif

            @if ($state['step'] === 'layout')
                <p class="form-note">Struktur workbook belum dapat dipilih secara pasti. Tentukan worksheet, baris header, dan huruf kedua kolom.</p>
                <form method="post" action="{{ route('master-cv.layout', $draft) }}" class="cv-layout-form" data-cv-submit>
                    @csrf
                    <div class="field">
                        <label for="cvWorksheet">Worksheet</label>
                        <select class="form-control" name="worksheet" id="cvWorksheet" required>
                            <option value="">Pilih worksheet</option>
                            @foreach ($state['layout']['sheets'] as $sheet)
                                <option value="{{ $sheet }}" @selected(old('worksheet') === $sheet)>{{ $sheet }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="cvHeaderRow">Baris header</label>
                        <input class="form-control" id="cvHeaderRow" type="number" min="1" max="1048575" name="header_row" value="{{ old('header_row') }}" required>
                    </div>
                    <div class="field">
                        <label for="cvProductColumn">Kolom Product No.</label>
                        <input class="form-control" id="cvProductColumn" type="text" maxlength="3" pattern="[A-Za-z]{1,3}" name="product_column" value="{{ old('product_column') }}" required>
                    </div>
                    <div class="field">
                        <label for="cvCodeColumn">Kolom CV</label>
                        <input class="form-control" id="cvCodeColumn" type="text" maxlength="3" pattern="[A-Za-z]{1,3}" name="cv_column" value="{{ old('cv_column') }}" required>
                    </div>
                    <button type="submit" class="btn btn-primary">Buat Preview</button>
                </form>
            @else
                @php($preview = $state['preview'])
                @if ($state['step'] === 'committed')
                    <p class="customer-alert customer-alert-success" role="status">
                        {{ $state['version'] === null ? 'Mapping sudah sesuai. Tidak ada versi baru.' : 'Perubahan tersimpan pada versi '.$state['version'].'.' }}
                    </p>
                @endif
                <dl class="cv-metrics">
                    @foreach ([
                        'Total Product No.' => $preview['products'],
                        'Baris input' => $preview['input_rows'],
                        'Baru' => $preview['counts']['new'],
                        'CV berubah' => $preview['counts']['changed'],
                        'Tidak berubah' => $preview['counts']['unchanged'],
                        'Dinonaktifkan' => $preview['counts']['deactivated'],
                        'Duplikat' => $preview['duplicates'],
                        'Warning' => $preview['warning_count'],
                        'Error' => $preview['error_count'],
                        'Versi saat preview' => $preview['version'] ?? 'Belum ada',
                    ] as $label => $value)
                        <div><dt>{{ $label }}</dt><dd>{{ is_int($value) ? number_format($value) : $value }}</dd></div>
                    @endforeach
                </dl>
                @foreach (['errors' => 'Kesalahan', 'warnings' => 'Warning'] as $key => $label)
                    @if ($preview[$key] !== [])
                        <details class="cv-issues" open>
                            <summary>{{ $label }} @if (count($preview[$key]) === 50)(50 temuan pertama)@endif</summary>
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
                @if ($preview['rows'] !== [])
                    <div class="table-responsive">
                        <table class="data-table">
                            <caption>Menampilkan {{ count($preview['rows']) }} Product No. dari preview</caption>
                            <thead><tr><th scope="col">Product No.</th><th scope="col">CV saat ini</th><th scope="col">CV baru</th><th scope="col">Perubahan</th></tr></thead>
                            <tbody>
                                @foreach ($preview['rows'] as $row)
                                    <tr>
                                        <td>{{ $row['productNo'] }}</td><td>{{ $row['currentCvCode'] ?? '—' }}</td><td>{{ $row['cvCode'] ?? '—' }}</td>
                                        <td>{{ ['new' => 'Baru', 'changed' => 'Berubah', 'unchanged' => 'Tetap', 'deactivated' => 'Dinonaktifkan'][$row['status']] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                @if ($state['step'] === 'preview' && $preview['error_count'] === 0)
                    <div class="cv-draft-actions">
                        <button type="button" class="btn btn-primary" data-open-modal="confirmCvModal">Konfirmasi Perubahan</button>
                    </div>
                    <dialog class="modal" id="confirmCvModal" aria-labelledby="confirmCvTitle">
                        <header class="modal-header">
                            <h2 id="confirmCvTitle">Simpan Perubahan CV</h2>
                            <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
                        </header>
                        <form method="post" action="{{ route('master-cv.commit', $draft) }}" data-cv-submit>
                            @csrf
                            <input type="hidden" name="confirmation" value="{{ $preview['confirmation'] }}">
                            <div class="modal-body">
                                <p>Simpan perubahan sesuai preview ini?</p>
                                @if ($preview['warning_count'] > 0)
                                    <label><input type="checkbox" name="acknowledge" value="1" required> Saya telah meninjau warning pada preview.</label>
                                @endif
                            </div>
                            <footer class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
                                <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
                            </footer>
                        </form>
                    </dialog>
                @elseif ($state['step'] === 'preview')
                    <p role="alert">Perubahan belum dapat disimpan. Perbaiki kesalahan lalu unggah kembali.</p>
                @endif
            @endif
        </div>
    </section>
</div>
@endsection

