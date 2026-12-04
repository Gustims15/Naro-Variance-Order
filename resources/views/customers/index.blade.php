@extends('layouts.app')

@section('title', 'Customer')

@section('content')
@php
    $canManage = (auth()->user()?->Role ?? $previewRole) === 'Admin';
@endphp

<div class="page-stack" id="customersPage">
    <header class="users-toolbar">
        <div>
            <h1 class="customers-title">Customer</h1>
            <p>Kelola data customer yang digunakan dalam sistem NORA-PPC.</p>
        </div>

        @if ($canManage)
            <button type="button" class="btn btn-primary" data-open-modal="customerFormModal">
                Tambah Customer
            </button>
        @endif
    </header>

    <section class="card" aria-label="Daftar Customer">
        <div class="card-body">
            <div class="users-filters">
                <input type="search" class="form-control" id="customerSearch"
                       placeholder="Cari customer..." aria-label="Cari customer" disabled>
                <select class="form-control" id="customerStatusFilter" aria-label="Filter status" disabled>
                    <option value="">Semua Status</option>
                    <option value="active">Aktif</option>
                    <option value="inactive">Nonaktif</option>
                </select>
            </div>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th scope="col">No.</th>
                            <th scope="col">Customer</th>
                            <th scope="col">Status</th>
                            @if ($canManage)
                                <th scope="col">Aksi</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody id="customerRows">
                        <tr>
                            <td colspan="{{ $canManage ? 4 : 3 }}" class="empty-row">Belum ada data Customer.</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="customers-pagination" role="group" aria-label="Pagination Customer">
                <p id="customerPageSummary" role="status">0 Customer</p>
                <div>
                    <button type="button" class="btn btn-secondary" id="customerPrevious" disabled>Sebelumnya</button>
                    <button type="button" class="btn btn-secondary" id="customerNext" disabled>Berikutnya</button>
                </div>
            </div>
        </div>
    </section>

    <template id="customerRow">
        <tr>
            <td data-number></td>
            <td data-name></td>
            <td><span class="customer-status" data-status></span></td>
            @if ($canManage)
                <td>
                    <button type="button" class="btn btn-secondary" data-edit>Edit</button>
                    <button type="button" class="btn btn-secondary" data-toggle-status></button>
                </td>
            @endif
        </tr>
    </template>

    @if ($canManage)
        <dialog class="modal" id="customerFormModal" aria-labelledby="customerFormTitle">
            <header class="modal-header">
                <h2 id="customerFormTitle">Tambah Customer</h2>
                <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
            </header>

            <form id="customerForm" method="dialog">
                <div class="modal-body">
                    <div class="field">
                        <label for="customerName">Nama Customer</label>
                        <input class="form-control" id="customerName" name="name"
                               autocomplete="off" required maxlength="120" autofocus>
                    </div>
                    <div class="field">
                        <label for="customerStatus">Status</label>
                        <select class="form-control" id="customerStatus" name="status">
                            <option value="active">Aktif</option>
                            <option value="inactive">Nonaktif</option>
                        </select>
                    </div>
                </div>

                <footer class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
                    <button type="submit" class="btn btn-primary" disabled>Simpan</button>
                </footer>
            </form>
        </dialog>

        <dialog class="modal" id="customerStatusModal" aria-labelledby="customerStatusTitle"
                aria-describedby="customerStatusMessage">
            <header class="modal-header">
                <h2 id="customerStatusTitle">Ubah Status Customer</h2>
                <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
            </header>

            <form id="customerStatusForm" method="dialog">
                <div class="modal-body">
                    <p id="customerStatusMessage">—</p>
                </div>
                <footer class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-close-modal autofocus>Batal</button>
                    <button type="button" class="btn btn-primary" id="customerConfirmStatus" disabled>Konfirmasi</button>
                </footer>
            </form>
        </dialog>
    @endif
</div>
@endsection
