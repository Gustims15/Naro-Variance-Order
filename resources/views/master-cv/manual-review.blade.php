@php
    $input = $state['input'];
    $operation = $input['operation'];
    $preview = $state['preview'];
    $product = $input['rows'][0]['productNo'];
    $replacement = $input['rows'][1]['productNo'] ?? $product;
    $oldCv = $preview['previous_cv'] ?? $preview['rows'][0]['currentCvCode'] ?? null;
    $newCv = $input['rows'][1]['cvCode'] ?? $input['rows'][0]['cvCode'];
    $action = match ($operation) {
        'create' => 'Tambah Data',
        'update', 'correct-product', 'CORRECTION' => 'Edit Data',
        'reactivate' => 'Aktifkan Kembali',
        'DEACTIVATION' => 'Nonaktifkan Data',
        'delete' => 'Hapus Data',
    };
@endphp
<form method="post" action="{{ route('master-cv.commit', $draft) }}" class="review-modal-stack" data-cv-fetch="commit" data-cv-review-title="{{ $action }}">
    @csrf
    <div class="modal-body review-modal-body">
        <p data-cv-fetch-error class="customer-alert" role="alert" hidden></p>
        @if ($notice)
            <p class="customer-alert" role="status">{{ $notice }}</p>
        @endif
        @if (in_array($operation, ['update', 'correct-product', 'CORRECTION'], true))
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th scope="col">Data</th><th scope="col">Sebelum</th><th scope="col">Sesudah</th></tr></thead>
                    <tbody>
                        <tr><th scope="row">Product No.</th><td>{{ $product }}</td><td>{{ $replacement }}</td></tr>
                        <tr><th scope="row">CV</th><td>{{ $oldCv ?? '—' }}</td><td>{{ $newCv }}</td></tr>
                    </tbody>
                </table>
            </div>
        @else
            <dl class="cv-file-details">
                <dt>Product No.</dt><dd>{{ $product }}</dd>
                @if ($newCv !== null)
                    <dt>CV</dt><dd>{{ $newCv }}</dd>
                @endif
            </dl>
            @if ($operation === 'delete')
                <p>Hapus data ini dari daftar Master CV? Riwayat mapping tetap tersimpan.</p>
            @elseif ($operation === 'DEACTIVATION')
                <p>Nonaktifkan mapping untuk Product No. ini?</p>
            @endif
        @endif
        @foreach ($preview['errors'] as $error)
            <p class="customer-alert" role="alert">{{ $error['message'] }}</p>
        @endforeach
    </div>
    <footer class="modal-footer">
        @if ($preview['error_count'] === 0 && ($operation === 'delete' || array_sum($preview['counts']) > $preview['counts']['unchanged']))
            <input type="hidden" name="confirmation" value="{{ $preview['confirmation'] }}">
            <button type="button" class="btn btn-secondary" data-cv-close-review>Batal</button>
            <button type="submit" class="btn btn-primary">{{ match ($operation) {
                'delete' => 'Hapus Data',
                'DEACTIVATION' => 'Nonaktifkan',
                'reactivate' => 'Aktifkan Kembali',
                default => 'Simpan Data',
            } }}</button>
        @else
            <button type="button" class="btn btn-secondary" data-cv-close-review>Tutup</button>
        @endif
    </footer>
</form>
