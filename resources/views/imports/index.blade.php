@extends('layouts.app')

@section('title', 'Impor Data Variance Order')

@section('navbar-actions')

    <button type="button"
            class="btn btn-primary"
            id="exportButton"
            data-open-modal="exportModal">
        Export Data
    </button>

@endsection

@section('content')

<div class="page-stack import-page" id="importPage">
    <section class="card">
        <h2 class="card-heading">
            Unggah File Variance Order Mingguan
        </h2>

        <div class="card-body">
            <form id="importForm"
                  method="POST"
                  enctype="multipart/form-data">
                @csrf

                <div class="form-grid">
                    <div class="field">
                        <label for="importFile">File Excel</label>
                        <input class="form-control"
                               type="file"
                               id="importFile"
                               name="file"
                               accept=".xls,.xlsx,.xlsm"
                               aria-describedby="importFileError"
                               required>
                    </div>

                    <div class="field">
                        <label for="importCustomer">Customer</label>

                        <select class="form-control"
                                id="importCustomer"
                                name="customer_id"
                                required
                                @disabled($customers->isEmpty())>

                            <option value="">
                                {{ $customers->isEmpty()
                                    ? 'Belum ada Customer aktif'
                                    : 'Pilih Customer' }}
                            </option>

                            @foreach ($customers as $customer)
                                <option value="{{ $customer->Id }}"
                                        @selected((string) old('customer_id') === (string) $customer->Id)>
                                    {{ $customer->CustomerName }}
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
                               required>
                    </div>

                    <div class="field">
                        <label for="actualDate">Actual sampai tanggal</label>
                        <select class="form-control"
                                id="actualDate"
                                name="actual_date"
                                disabled>
                            <option value="">Menunggu pembacaan Excel</option>

                        </select>
                    </div>
                </div>

                <section class="card import-file-information" id="importFileInformation"
                         aria-labelledby="importFileInformationTitle" hidden>
                    <h3 class="card-heading" id="importFileInformationTitle">Informasi File</h3>
                    <div class="card-body">
                        <dl class="import-file-summary">
                            <div>
                                <dt class="form-note">Total Worksheet</dt>
                                <dd id="importWorksheetCount">—</dd>
                            </div>
                            <div>
                                <dt class="form-note">Total Car Model</dt>
                                <dd id="importModelTypeCount">—</dd>
                            </div>
                            <div>
                                <dt class="form-note">Total Product No.</dt>
                                <dd id="importUniqueProductCount">—</dd>
                            </div>
                        </dl>
                        <p class="form-note" id="importMessage" role="status"></p>
                        <p class="form-note" id="importFileError" role="alert"></p>
                    </div>
                </section>

                <div class="form-actions">
                    <button class="btn btn-primary"
                            type="button"
                            disabled>
                        Simpan File
                    </button>
                </div>
            </form>
        </div>
    </section>

    <section class="card">
        <h2 class="card-heading">Riwayat Impor</h2>
        <div class="table-responsive">
            <table class="data-table">

                <thead>
                    <tr>
                        <th>Tanggal Data Input</th>
                        <th>Nama File</th>
                        <th>Customer</th>
                        <th>Status</th>
                        <th>Produk</th>
                        <th>Periode</th>
                    </tr>
                </thead>

                <tbody>
                    <tr>
                        <td colspan="6" class="empty-row">
                            Belum ada riwayat impor.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

    </section>

       <template id="importExportCustomerOptions">
        <option value="all">Semua Customer</option>

        @foreach ($exportCustomers as $customer)
            <option value="{{ $customer->Id }}">
                {{ $customer->CustomerName }}{{ $customer->IsActive ? '' : ' (Nonaktif)' }}
            </option>
        @endforeach
    </template>
    @include('components.export-modal')
</div>

@endsection