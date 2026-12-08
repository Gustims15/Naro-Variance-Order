@extends('layouts.app')

@section('title', 'Customer')

@section('content')
@php
    $canManage = auth()->user()->can(\App\Enums\Permission::ManageCustomers->value);

    $createErrors = $errors->getBag('createCustomer');
    $editErrors = $errors->getBag('editCustomer');

    $recoveryMode = $editErrors->any()
        ? 'edit'
        : ($createErrors->any() ? 'create' : '');

    $formErrors = $recoveryMode === 'edit'
        ? $editErrors
        : $createErrors;

    $recoveryCustomerId = $recoveryMode === 'edit'
        ? old('_customer_id')
        : null;

    $recoveryCustomer = $canManage
        && $recoveryMode === 'edit'
        && is_scalar($recoveryCustomerId)
        ? $customers->getCollection()->first(
            fn ($customer) => (string) $customer->Id === (string) $recoveryCustomerId
        )
        : null;

    $canRecover = $recoveryMode === 'create'
        || ($recoveryMode === 'edit' && $recoveryCustomer !== null);

    $recoveryName = is_string(old('name'))
        ? old('name')
        : '';

    $recoveryStatus = in_array(old('status'), ['active', 'inactive'], true)
        ? old('status')
        : '';
@endphp

<div class="page-stack" id="customersPage">

    <section class="card" aria-labelledby="customersTitle">

        <header class="card-heading users-toolbar">
            <h1 class="customers-title" id="customersTitle">
                Daftar Customer
            </h1>

            @if ($canManage)
                <button type="button"
                        class="btn btn-primary"
                        id="addCustomerButton">
                    Tambah Customer
                </button>
            @endif
        </header>

        <div class="card-body">

            @if (session('status'))
                <div class="customer-alert customer-alert-success"
                     role="status">
                    {{ session('status') }}
                </div>
            @endif

            @php
                $pageErrors = [];

                foreach ($errors->getBags() as $bagName => $bag) {
                    if (
                        $canRecover
                        && in_array($bagName, ['createCustomer', 'editCustomer'], true)
                    ) {
                        continue;
                    }

                    $pageErrors = array_merge(
                        $pageErrors,
                        $bag->all()
                    );
                }
            @endphp

            @if (count($pageErrors) > 0)
                <div class="customer-alert customer-alert-error"
                    role="alert">

                    @foreach ($pageErrors as $error)
                        <p>{{ $error }}</p>
                    @endforeach

                    @if ($recoveryMode === 'edit' && !$canRecover)
                        <p>
                            Customer tidak tersedia pada halaman ini.
                            Silakan cari dan buka kembali Customer terkait.
                        </p>
                    @endif

                </div>
            @endif
            <form method="GET"
                  action="{{ route('customers.index') }}"
                  class="users-filters">

                <input type="search"
                       class="form-control"
                       id="customerSearch"
                       name="search"
                       value="{{ $search }}"
                       maxlength="150"
                       placeholder="Cari customer..."
                       aria-label="Cari customer">

                <select class="form-control"
                        id="customerStatusFilter"
                        name="status"
                        aria-label="Filter status">

                    <option value="" @selected($status === '')>
                        Semua Status
                    </option>

                    <option value="active" @selected($status === 'active')>
                        Aktif
                    </option>

                    <option value="inactive" @selected($status === 'inactive')>
                        Nonaktif
                    </option>

                </select>

                <button type="submit" class="btn btn-primary">
                    Cari
                </button>

                @if ($search !== '' || $status !== '')
                    <a href="{{ route('customers.index') }}"
                       class="btn btn-secondary">
                        Reset
                    </a>
                @endif
            </form>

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

                        @forelse ($customers as $customer)

                            <tr>
                                <td>
                                    {{ $customers->firstItem() + $loop->index }}
                                </td>

                                <td>
                                    {{ $customer->CustomerName }}
                                </td>

                                <td>
                                    <span class="customer-status"
                                          data-status="{{ $customer->IsActive ? 'active' : 'inactive' }}">

                                        {{ $customer->IsActive ? 'Aktif' : 'Nonaktif' }}

                                    </span>
                                </td>

                                @if ($canManage)
                                    <td>
                                        <div class="customer-actions">

                                            <button type="button"
                                                    class="btn btn-secondary"
                                                    data-edit-customer
                                                    data-customer-id="{{ $customer->Id }}"
                                                    data-customer-name="{{ $customer->CustomerName }}"
                                                    data-customer-status="{{ $customer->IsActive ? 'active' : 'inactive' }}"
                                                    data-update-url="{{ route('customers.update', $customer) }}">
                                                Edit
                                            </button>

                                            <button type="button"
                                                    class="btn btn-secondary"
                                                    data-toggle-customer
                                                    data-customer-id="{{ $customer->Id }}"
                                                    data-customer-name="{{ $customer->CustomerName }}"
                                                    data-next-status="{{ $customer->IsActive ? 'inactive' : 'active' }}"
                                                    data-status-url="{{ route('customers.status', $customer) }}">

                                                {{ $customer->IsActive ? 'Nonaktifkan' : 'Aktifkan' }}

                                            </button>

                                        </div>
                                    </td>
                                @endif

                            </tr>

                        @empty

                            <tr>
                                <td colspan="{{ $canManage ? 4 : 3 }}"
                                    class="empty-row">

                                    @if ($search !== '' || $status !== '')
                                        Tidak ada Customer yang cocok.
                                    @else
                                        Belum ada data Customer.
                                    @endif

                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="customers-pagination"
                 role="group"
                 aria-label="Pagination Customer">

                <p id="customerPageSummary" role="status">

                    @if ($customers->count() > 0)

                        {{ $customers->firstItem() }}–{{ $customers->lastItem() }}
                        dari {{ $customers->total() }} Customer

                    @else

                        0 Customer ditampilkan
                        dari {{ $customers->total() }} Customer

                    @endif

                </p>

                <div>

                    @if ($customers->onFirstPage())

                        <button type="button"
                                class="btn btn-secondary"
                                disabled>
                            Sebelumnya
                        </button>

                    @else

                        <a href="{{ $customers->previousPageUrl() }}"
                           class="btn btn-secondary">
                            Sebelumnya
                        </a>

                    @endif

                    @if ($customers->hasMorePages())

                        <a href="{{ $customers->nextPageUrl() }}"
                           class="btn btn-secondary">
                            Berikutnya
                        </a>

                    @else

                        <button type="button"
                                class="btn btn-secondary"
                                disabled>
                            Berikutnya
                        </button>
                    @endif
                </div>
            </div>
        </div>
    </section>

    @if ($canManage)

        <dialog class="modal"
                id="customerFormModal"
                aria-labelledby="customerFormTitle">

            <header class="modal-header">

                <h2 id="customerFormTitle">
                    Tambah Customer
                </h2>

                <button type="button"
                        class="modal-close"
                        data-close-modal
                        aria-label="Tutup">
                    &times;
                </button>

            </header>

            <form id="customerForm"
                    method="POST"
                    action="{{ route('customers.store') }}"
                    data-store-url="{{ route('customers.store') }}"
                    data-recovery-mode="{{ $canRecover ? $recoveryMode : '' }}"
                    data-recovery-customer-id="{{ $recoveryCustomer?->Id ?? '' }}"
                    data-recovery-update-url="{{ $recoveryCustomer ? route('customers.update', $recoveryCustomer) : '' }}">

                @csrf

                <input type="hidden"
                       name="_method"
                       id="customerFormMethod"
                       value="PUT"
                       disabled>

                <div class="modal-body">

                    <div class="field">

                        <label for="customerName">
                            Nama Customer
                        </label>

                       <input type="text"
                                class="form-control {{ $canRecover && $formErrors->has('name') ? 'customer-input-invalid' : '' }}"
                                id="customerName"
                                name="name"
                                value="{{ $canRecover ? $recoveryName : '' }}"
                                autocomplete="off"
                                required
                                maxlength="150"
                                aria-invalid="{{ $canRecover && $formErrors->has('name') ? 'true' : 'false' }}"
                                aria-describedby="customerNameError"
                                autofocus>

                            <p class="customer-field-error"
                            id="customerNameError"
                            @if (!$canRecover || !$formErrors->has('name')) hidden @endif>
                                {{ $canRecover ? $formErrors->first('name') : '' }}
                            </p>
                    </div>

                    <div class="field">

                        <label for="customerStatus">
                            Status
                        </label>

                        <select class="form-control {{ $canRecover && $formErrors->has('status') ? 'customer-input-invalid' : '' }}"
                                id="customerStatus"
                                name="status"
                                aria-invalid="{{ $canRecover && $formErrors->has('status') ? 'true' : 'false' }}"
                                aria-describedby="customerStatusError"
                                required>

                            <option value=""
                                    disabled
                                    @selected($canRecover && $recoveryStatus === '')>
                                Pilih Status
                            </option>

                            <option value="active"
                                    @selected(!$canRecover || $recoveryStatus === 'active')>
                                Aktif
                            </option>

                            <option value="inactive"
                                    @selected($canRecover && $recoveryStatus === 'inactive')>
                                Nonaktif
                            </option>

                        </select>

                        <p class="customer-field-error"
                        id="customerStatusError"
                        @if (!$canRecover || !$formErrors->has('status')) hidden @endif>
                            {{ $canRecover ? $formErrors->first('status') : '' }}
                        </p>
                    </div>
                </div>

                <footer class="modal-footer">

                    <button type="button"
                            class="btn btn-secondary"
                            data-close-modal>
                        Batal
                    </button>

                    <button type="submit"
                            class="btn btn-primary">
                        Simpan
                    </button>
                </footer>
            </form>
        </dialog>

        <dialog class="modal"
                id="customerStatusModal"
                aria-labelledby="customerStatusTitle"
                aria-describedby="customerStatusMessage">

            <header class="modal-header">

                <h2 id="customerStatusTitle">
                    Ubah Status Customer
                </h2>

                <button type="button"
                        class="modal-close"
                        data-close-modal
                        aria-label="Tutup">
                    &times;
                </button>
            </header>

            <form id="customerStatusForm" method="POST">

                @csrf
                @method('PATCH')

                <input type="hidden"
                       name="status"
                       id="customerNextStatus">

                <div class="modal-body">

                    <p id="customerStatusMessage">
                        Konfirmasi perubahan status Customer.
                    </p>

                </div>

                <footer class="modal-footer">

                    <button type="button"
                            class="btn btn-secondary"
                            data-close-modal
                            autofocus>
                        Batal
                    </button>

                    <button type="submit"
                            class="btn btn-primary"
                            id="customerConfirmStatus"
                            disabled>
                        Konfirmasi
                    </button>
                </footer>
            </form>
        </dialog>
    @endif
</div>

@endsection