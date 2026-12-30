@use('App\Enums\Permission')

@extends('layouts.app')

@section('title', 'Impor Data Variance Order')

@section('navbar-actions')

    @can('select-export-filters')
    <button type="button"
            class="btn btn-primary"
            id="exportButton"
            data-open-modal="exportModal">
        Export Data
    </button>
    @endcan

@endsection

@section('content')

@php
    $canConfirmOrder = auth()->user()->can(Permission::ImportOrders->value);
    $canReviseSnapshot = auth()->user()->can(Permission::ReviseSnapshot->value);
    $maxUploadMiB = number_format($uploadLimit / 1048576, 1, ',', '.');
@endphp

<div class="page-stack import-page" id="importPage">
    @if (session('status'))
        <div class="carmaker-alert carmaker-alert-success" role="status">
            <p>{{ session('status') }}</p>
        </div>
    @endif

    @if ($errors->any() && ! $reviewOpen)
        <div class="carmaker-alert carmaker-alert-error" role="alert">
            <ul class="import-error-list">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <section class="card" aria-labelledby="uploadOrderTitle">
        <header class="card-heading import-card-header">
            <div class="import-card-title-group">
                <span class="import-header-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                        <polyline points="17 8 12 3 7 8"/>
                        <line x1="12" y1="3" x2="12" y2="15"/>
                    </svg>
                </span>
                <div>
                    <h2 class="import-card-title" id="uploadOrderTitle">Unggah Data Order</h2>
                    <p class="import-card-subtitle">Masukkan file Excel mingguan dari carmaker.</p>
                </div>
            </div>
        </header>

        <div class="card-body">
            <form id="importForm"
                  action="{{ route('imports.store') }}"
                  method="POST"
                  enctype="multipart/form-data">
                @csrf

                <div class="form-grid">
                    <div class="field">
                        <label for="importCarMaker">CarMaker</label>

                        <select class="form-control"
                                id="importCarMaker"
                                name="customer_id"
                                required
                                @disabled($carmakers->isEmpty())>

                            <option value="">
                                {{ $carmakers->isEmpty()
                                    ? 'Belum ada CarMaker aktif'
                                    : 'Pilih CarMaker' }}
                            </option>

                            @foreach ($carmakers as $carmaker)
                                <option value="{{ $carmaker->Id }}"
                                        @selected((string) old('customer_id') === (string) $carmaker->Id)>
                                    {{ $carmaker->CarMakerName }}
                                </option>
                            @endforeach

                        </select>
                    </div>

                    <div class="field">
                        <label for="snapshotDate">Tanggal Data Input</label>
                        <input class="form-control"
                               type="date"
                               id="snapshotDate"
                               name="snapshot_date"
                               value="{{ old('snapshot_date') }}"
                               required>
                    </div>
                </div>

                <div class="field import-upload-field">
                    <label for="importFile">File Excel</label>
                    <input class="import-file-input"
                           type="file"
                           id="importFile"
                           name="file"
                           accept=".xlsx,.xls,.xlsm"
                           data-max-bytes="{{ $uploadLimit }}"
                           data-max-label="{{ $maxUploadMiB }}"
                           required>

                    <div class="import-dropzone" id="importDropzone" role="region" aria-label="Area unggah file Excel">
                        <div class="import-dropzone-empty" id="importDropzoneEmpty">
                            <span class="import-excel-badge" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/>
                                    <path d="M14 2v6h6"/>
                                    <path d="M8 13h8"/>
                                    <path d="M8 17h8"/>
                                </svg>
                            </span>
                            <p class="import-dropzone-prompt">Klik untuk memilih atau seret file Excel ke sini.</p>
                            <p class="form-note">Format didukung: XLSX, XLS, dan XLSM (maksimal {{ (float) $maxUploadMiB }} MB).</p>
                            <button type="button" class="btn btn-secondary" id="importChooseButton">Pilih File</button>
                        </div>

                        <div class="import-selected-file" id="importSelectedFile" hidden>
                            <div class="import-selected-info">
                                <span class="import-excel-badge" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/>
                                        <path d="M14 2v6h6"/>
                                        <path d="M8 13h8"/>
                                        <path d="M8 17h8"/>
                                    </svg>
                                </span>
                                <div class="import-selected-meta">
                                    <strong class="import-selected-name" id="importSelectedName"></strong>
                                    <span class="form-note" id="importSelectedSize"></span>
                                </div>
                            </div>
                            <div class="import-selected-actions">
                                <button type="button" class="btn btn-secondary" id="importReplaceButton">Ganti File</button>
                                <button type="button" class="btn btn-secondary import-remove-btn" id="importRemoveButton">Hapus</button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="import-form-footer">
                    <p class="import-form-status" id="importMessage" role="status" aria-live="polite"></p>
                    <button class="btn btn-primary" type="submit" id="importValidateButton" @disabled($carmakers->isEmpty())>Validasi File</button>
                </div>
            </form>
        </div>
    </section>

    <section class="card" aria-labelledby="importHistoryTitle">
        <header class="card-heading import-card-header">
            <div>
                <h2 class="import-card-title" id="importHistoryTitle">Riwayat Impor</h2>
                <p class="import-card-subtitle">Daftar file order yang telah diproses.</p>
            </div>
        </header>

        <div class="card-body">
            @if ($history === null)
                <p class="form-note" role="status">Anda tidak memiliki akses untuk melihat riwayat impor.</p>
            @else
                <form action="{{ route('imports.index') }}" method="get" class="users-filters import-filters">
                    <input type="search"
                           name="search"
                           value="{{ $filterParams['search'] ?? '' }}"
                           class="form-control"
                           maxlength="255"
                           placeholder="Cari nama file..."
                           aria-label="Cari nama file">

                    <select name="customer_id" class="form-control" aria-label="Filter CarMaker">
                        <option value="">Semua CarMaker</option>
                        @foreach ($historyCarMakers as $carmaker)
                            <option value="{{ $carmaker->Id }}" @selected((string) ($filterParams['customer_id'] ?? '') === (string) $carmaker->Id)>
                                {{ $carmaker->CarMakerName }}{{ $carmaker->IsActive ? '' : ' (Nonaktif)' }}
                            </option>
                        @endforeach
                    </select>

                    <select name="status" class="form-control" aria-label="Filter Status">
                        <option value="">Semua Status</option>
                        @foreach ($statusOptions as $statusValue => $statusLabel)
                            <option value="{{ $statusValue }}" @selected(($filterParams['status'] ?? '') === $statusValue)>
                                {{ $statusLabel }}
                            </option>
                        @endforeach
                    </select>

                    <input type="date"
                           name="date"
                           value="{{ $filterParams['date'] ?? '' }}"
                           class="form-control"
                           aria-label="Filter Tanggal Data Input">

                    <button type="submit" class="btn btn-primary">Cari</button>
                    @if ($filterParams !== [])
                        <a href="{{ route('imports.index') }}" class="btn btn-secondary">Reset</a>
                    @endif
                </form>

                <div class="table-responsive" tabindex="0" role="region" aria-label="Tabel Riwayat Impor">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th scope="col">Tanggal Data Input</th>
                                <th scope="col">Nama File</th>
                                <th scope="col">CarMaker</th>
                                <th scope="col">Status</th>
                                <th scope="col">Produk</th>
                                <th scope="col">Actual sampai</th>
                                <th scope="col">Aksi</th>
                            </tr>
                        </thead>

                        <tbody>
                            @forelse ($history as $item)
                                @php
                                    $detailQuery = $historyQueryParams + ['batch' => $item->Id];
                                    $canContinue = $canConfirmOrder
                                        && $item->isReadyDraft()
                                        && ($item->ImportType !== 'REVISION' || $canReviseSnapshot);
                                    $canDelete = $canConfirmOrder && $item->canBeDeletedBy(auth()->user());
                                @endphp
                                <tr>
                                    <td>{{ $item->SnapshotDate?->format('d/m/Y') ?? '—' }}</td>
                                    <td>
                                        <span class="import-file-cell">
                                            <svg class="import-file-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/>
                                                <path d="M14 2v6h6"/>
                                            </svg>
                                            <a class="import-file-link" href="{{ route('imports.index', $detailQuery) }}">{{ $item->OriginalFileName }}</a>
                                        </span>
                                    </td>
                                    <td>{{ $item->carmaker?->CarMakerName ?? '—' }}</td>
                                    <td>
                                        <span class="carmaker-status"
                                              data-status="{{ $item->statusKey() }}"
                                              @if ($item->isPollingStatus())
                                                  data-import-status="{{ route('imports.status', $item->Id) }}"
                                              @endif>
                                            {{ $item->statusLabel() }}
                                        </span>
                                    </td>
                                    <td>{{ $item->TotalProducts !== null ? number_format($item->TotalProducts, 0, ',', '.') : '—' }}</td>
                                    <td>{{ $item->ActualUntilDate?->format('d/m/Y') ?? '—' }}</td>
                                    <td>
                                        <button type="button"
                                                class="btn btn-secondary action-icon-btn"
                                                popovertarget="import-actions-{{ $item->Id }}"
                                                title="Aksi lainnya"
                                                aria-label="Aksi untuk {{ $item->OriginalFileName }}">
                                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="currentColor">
                                                <circle cx="5" cy="12" r="1.75"/>
                                                <circle cx="12" cy="12" r="1.75"/>
                                                <circle cx="19" cy="12" r="1.75"/>
                                            </svg>
                                        </button>
                                        <div class="action-popover" id="import-actions-{{ $item->Id }}" popover>
                                            <a href="{{ route('imports.index', $detailQuery) }}">Lihat Detail</a>
                                            @if ($canContinue)
                                                <a href="{{ route('imports.index', $detailQuery) }}#actualDate">Lanjutkan Konfirmasi</a>
                                            @endif
                                            @if ($canDelete)
                                                <button type="button"
                                                        class="action-popover-danger"
                                                        data-delete-import
                                                        data-delete-url="{{ route('imports.destroy', $item->Id) }}"
                                                        data-delete-file="{{ $item->OriginalFileName }}"
                                                        data-delete-carmaker="{{ $item->carmaker?->CarMakerName ?? '—' }}"
                                                        data-delete-date="{{ $item->SnapshotDate?->format('d/m/Y') ?? '—' }}"
                                                        data-delete-completed="{{ $item->Status === 'COMPLETED' ? '1' : '0' }}">
                                                    <svg class="action-popover-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                        <path d="M3 6h18"/>
                                                        <path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/>
                                                        <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>
                                                        <line x1="10" y1="11" x2="10" y2="17"/>
                                                        <line x1="14" y1="11" x2="14" y2="17"/>
                                                    </svg>
                                                    <span>Hapus</span>
                                                </button>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="empty-row">
                                        {{ $filterParams !== [] ? 'Tidak ada riwayat impor yang cocok dengan filter.' : 'Belum ada riwayat impor.' }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{ $history->onEachSide(1)->links('components.table-pagination', ['label' => 'Halaman riwayat impor']) }}
            @endif
        </div>
    </section>

    @if ($batch !== null && $reviewOpen)
        @include('imports.review')
    @endif

    <dialog class="modal" id="deleteImportModal" aria-labelledby="deleteImportTitle">
        <header class="modal-header">
            <h2 id="deleteImportTitle">Hapus Data Impor</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
        </header>
        <form id="deleteImportForm" method="POST">
            @csrf
            @method('DELETE')
            @foreach ($historyQueryParams as $paramKey => $paramValue)
                <input type="hidden" name="{{ $paramKey }}" value="{{ $paramValue }}">
            @endforeach
            <div class="modal-body">
                <p id="deleteImportMessage">Apakah Anda yakin ingin menghapus data impor ini?</p>
                <dl class="cv-file-details">
                    <dt>Nama File</dt>
                    <dd id="deleteImportFileName"></dd>
                    <dt>CarMaker</dt>
                    <dd id="deleteImportCarMakerName"></dd>
                    <dt>Tanggal Data Input</dt>
                    <dd id="deleteImportSnapshotDate"></dd>
                </dl>
            </div>
            <footer class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
                <button type="submit" class="btn btn-danger" id="deleteImportConfirmBtn">Hapus</button>
            </footer>
        </form>
    </dialog>

    <template id="importExportCarMakerOptions">
        <option value="all">Semua CarMaker</option>

        @foreach ($exportCarMakers as $carmaker)
            <option value="{{ $carmaker->Id }}">
                {{ $carmaker->CarMakerName }}{{ $carmaker->IsActive ? '' : ' (Nonaktif)' }}
            </option>
        @endforeach
    </template>
    @include('components.export-modal')
</div>

@endsection
