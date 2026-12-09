@php
    $warnings = $totals->get('WARNING', 0);
    $errorCount = $totals->get('ERROR', 0);
    $canSave = $batch->isReadyDraft() && $preview !== null && $errorCount === 0;
    $labels = [
        'STRUCTURE' => 'Struktur worksheet dan periode',
        'NO_ORDER' => 'Worksheet order tidak ditemukan',
        'ORPHAN_QTY' => 'Qty tanpa Product No',
        'INVALID_QTY' => 'Qty tidak valid',
        'INVALID_CUM' => 'Cum tidak valid',
        'MISSING_QTY' => 'Qty kosong',
        'MISSING_CUM_ROW' => 'Pasangan baris Cum tidak ditemukan',
        'MISSING_CUM_VALUE' => 'Nilai Cum kosong',
        'UNVERIFIED' => 'Cum belum dapat diverifikasi',
        'MISMATCH' => 'Cum berbeda dari hasil perhitungan',
        'DUPLICATE_PRODUCT' => 'Product No ganda',
        'PRODUCT_ROW' => 'Data produk tidak valid',
    ];
    $detailToggleBase = $historyQueryParams + ['batch' => $batch->Id];
@endphp

<dialog class="modal review-modal import-review-modal" id="orderImportReview" aria-labelledby="orderImportReviewTitle">
    <header class="modal-header">
        <h2 id="orderImportReviewTitle">Ringkasan Validasi Impor</h2>
        <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
    </header>

    <form class="review-modal-stack" id="importConfirmForm" method="POST" action="{{ route('imports.confirm', $batch->Id) }}">
        @csrf
        <div class="modal-body review-modal-body">
            @if ($errors->any())
                <ul class="users-errors" role="alert">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif

            <div class="import-review-file-bar">
                <div class="import-file-cell">
                    <svg class="import-file-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/>
                        <path d="M14 2v6h6"/>
                    </svg>
                    <strong class="import-review-filename">{{ $batch->OriginalFileName }}</strong>
                </div>
                <span class="customer-status"
                      data-status="{{ $batch->statusKey() }}"
                      @if ($batch->isPollingStatus())
                          data-import-status="{{ route('imports.status', $batch->Id) }}"
                      @endif>
                    {{ $batch->statusLabel() }}
                </span>
            </div>

            <dl class="import-summary-grid">
                <div class="import-summary-item">
                    <dt>Worksheet</dt>
                    <dd>{{ $batch->TotalWorksheets !== null ? number_format($batch->TotalWorksheets, 0, ',', '.') : '—' }}</dd>
                </div>
                <div class="import-summary-item">
                    <dt>Model Type</dt>
                    <dd>{{ $batch->TotalCarModels !== null ? number_format($batch->TotalCarModels, 0, ',', '.') : '—' }}</dd>
                </div>
                <div class="import-summary-item">
                    <dt>Produk</dt>
                    <dd>{{ $batch->TotalProducts !== null ? number_format($batch->TotalProducts, 0, ',', '.') : '—' }}</dd>
                </div>
                <div class="import-summary-item">
                    <dt>Periode</dt>
                    <dd>{{ $periodCount !== null ? number_format($periodCount, 0, ',', '.') : '—' }}</dd>
                </div>
                <div class="import-summary-item" @if ($warnings > 0) data-severity="warning" @endif>
                    <dt>Peringatan</dt>
                    <dd>{{ number_format($warnings, 0, ',', '.') }}</dd>
                </div>
                <div class="import-summary-item" @if ($errorCount > 0) data-severity="error" @endif>
                    <dt>Kesalahan</dt>
                    <dd>{{ number_format($errorCount, 0, ',', '.') }}</dd>
                </div>
            </dl>

            @if ($batch->IsDeleted)
                <p class="customer-alert" role="status">Data impor ini telah dihapus.</p>
            @elseif ($batch->Status === 'FAILED' && $errorCount === 0)
                <p class="customer-alert customer-alert-error" role="alert">Impor gagal dipublikasikan. Unggah ulang file untuk meninjau data yang berlaku.</p>
            @elseif ($batch->isExpiredDraft() || $batch->Status === 'EXPIRED')
                <p class="customer-alert" role="status">Draft validasi ini telah kedaluwarsa. Unggah ulang file Excel untuk melanjutkan impor.</p>
            @elseif ($batch->Status === 'CANCELLED')
                <p class="customer-alert" role="status">Draft impor ini telah dibatalkan.</p>
            @endif

            @foreach (['ERROR' => 'Kesalahan', 'WARNING' => 'Peringatan'] as $severity => $heading)
                @if ($groups->contains('Severity', $severity))
                    <section class="import-review-issues" data-severity="{{ strtolower($severity) }}">
                        <h3>{{ $heading }}</h3>
                        <ul>
                            @foreach ($groups->where('Severity', $severity) as $group)
                                <li>{{ $labels[$group->ValidationCode] ?? $group->ValidationCode }} ({{ number_format((int) $group->issue_count, 0, ',', '.') }})</li>
                            @endforeach
                        </ul>
                    </section>
                @endif
            @endforeach

            @if ($groups->isNotEmpty())
                @if ($issues === null)
                    <div class="import-detail-toggle">
                        <a class="btn btn-secondary" href="{{ route('imports.index', $detailToggleBase + ['validation' => 1]) }}">Lihat detail validasi</a>
                    </div>
                @else
                    <section class="import-validation-details" aria-label="Detail validasi">
                        <div class="import-detail-header">
                            <h3>Detail Validasi</h3>
                            <a class="btn btn-secondary" href="{{ route('imports.index', $detailToggleBase) }}">Tutup detail validasi</a>
                        </div>
                        <ul class="import-issue-list">
                            @foreach ($issues as $issue)
                                <li class="import-issue-item" data-severity="{{ strtolower($issue->Severity) }}">
                                    <div class="import-issue-meta">
                                        <strong>{{ $issue->Severity === 'ERROR' ? 'Kesalahan' : 'Peringatan' }}</strong>
                                        @if ($issue->WorksheetName) <span>· {{ $issue->WorksheetName }}</span> @endif
                                        @if ($issue->RowNumber) <span>· baris {{ $issue->RowNumber }}</span> @endif
                                        @if ($issue->ColumnNumber) <span>· kolom {{ \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($issue->ColumnNumber) }}</span> @endif
                                        @if ($issue->ProductNo) <span>· {{ $issue->ProductNo }}</span> @endif
                                    </div>
                                    <div class="import-issue-message">{{ $issue->Message }}</div>
                                </li>
                            @endforeach
                        </ul>
                        {{ $issues->onEachSide(1)->links('components.table-pagination', ['label' => 'Halaman hasil validasi']) }}
                    </section>
                @endif
            @endif

            <div class="field">
                @if ($canSave)
                    <label for="actualDate">Actual sampai tanggal</label>
                    <select class="form-control" id="actualDate" name="actual_date" required>
                        <option value="">Pilih SR ISSUE DATE</option>
                        @foreach ($preview['dates'] as $date)
                            <option value="{{ $date }}" @selected(old('actual_date') === $date)>{{ $date }}</option>
                        @endforeach
                    </select>
                @else
                    <div class="import-readonly-meta">
                        <span>Actual sampai tanggal: <strong>{{ $batch->ActualUntilDate?->format('d/m/Y') ?? '—' }}</strong></span>
                        @if ($batch->RevisionReason)
                            <span>Alasan revisi: <strong>{{ $batch->RevisionReason }}</strong></span>
                        @endif
                    </div>
                @endif
            </div>

            @if ($canSave && $batch->ImportType === 'REVISION')
                <div class="field">
                    <label for="revisionReason">Alasan revisi</label>
                    <textarea class="form-control" id="revisionReason" name="reason" maxlength="500" rows="2" required>{{ old('reason') }}</textarea>
                </div>
            @endif

            @if ($canSave && $warnings > 0)
                <label class="import-acknowledge">
                    <input type="checkbox" name="acknowledge" value="1" @checked(old('acknowledge')) required>
                    <span>Saya sudah meninjau peringatan data order.</span>
                </label>
            @endif
        </div>

        <footer class="modal-footer">
            <button class="btn btn-secondary" type="button" data-close-modal>{{ $canSave ? 'Batal' : 'Tutup' }}</button>
            @if ($batch->Status === 'READY' || $errorCount > 0)
                <button class="btn btn-primary" type="submit" @disabled(! $canSave)>Simpan Data</button>
            @endif
        </footer>
    </form>
</dialog>
