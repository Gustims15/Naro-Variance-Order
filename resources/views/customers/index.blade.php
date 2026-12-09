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
                        data-open-modal="customerFormModal">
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

                    <tbody>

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
                                        <button type="button" class="btn btn-secondary action-icon-btn"
                                                popovertarget="customer-actions-{{ $customer->Id }}"
                                                aria-label="Aksi untuk {{ $customer->CustomerName }}">
                                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="currentColor">
                                                <circle cx="5" cy="12" r="1.75"/>
                                                <circle cx="12" cy="12" r="1.75"/>
                                                <circle cx="19" cy="12" r="1.75"/>
                                            </svg>
                                        </button>
                                        <div class="action-popover" id="customer-actions-{{ $customer->Id }}" popover>

                                            <button type="button"
                                                    data-open-modal="customerFormModal"
                                                    data-customer-name="{{ $customer->CustomerName }}"
                                                    data-customer-status="{{ $customer->IsActive ? 'active' : 'inactive' }}"
                                                    data-update-url="{{ route('customers.update', ['customer' => $customer] + $listQuery) }}">
                                                <svg class="action-popover-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
                                                    <path d="m14 5 5 5M4 20l5-1L20 8l-4-4L5 15z"/>
                                                </svg>
                                                Edit
                                            </button>

                                            <button type="button"
                                                    data-open-modal="customerConfirmModal"
                                                    data-customer-name="{{ $customer->CustomerName }}"
                                                    data-next-status="{{ $customer->IsActive ? 'inactive' : 'active' }}"
                                                    data-confirm-url="{{ route('customers.status', ['customer' => $customer] + $listQuery) }}">
                                                <svg class="action-popover-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
                                                    <circle cx="12" cy="12" r="8"/>
                                                    <path d="{{ $customer->IsActive ? 'M8 12h8' : 'm8 12 3 3 5-6' }}"/>
                                                </svg>
                                                {{ $customer->IsActive ? 'Nonaktifkan' : 'Aktifkan' }}
                                            </button>
                                            @can(\App\Enums\Permission::DeleteCustomers->value)
                                                <button type="button" class="action-popover-danger"
                                                        data-open-modal="customerConfirmModal"
                                                        data-customer-name="{{ $customer->CustomerName }}"
                                                        data-confirm-url="{{ route('customers.destroy', ['customer' => $customer] + $listQuery) }}">
                                                    <svg class="action-popover-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
                                                        <path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13m-8 3v7m4-7v7"/>
                                                    </svg>
                                                    Hapus
                                                </button>
                                            @endcan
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

            {{ $customers->onEachSide(1)->links('components.table-pagination', ['label' => 'Halaman daftar Customer']) }}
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
                    data-recovery-update-url="{{ $recoveryCustomer ? route('customers.update', ['customer' => $recoveryCustomer] + $listQuery) : '' }}">

                @csrf

                <input type="hidden"
                       name="_method"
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
                id="customerConfirmModal"
                aria-labelledby="customerConfirmTitle"
                aria-describedby="customerConfirmMessage">

            <header class="modal-header">

                <h2 id="customerConfirmTitle">
                    Ubah Status Customer
                </h2>

                <button type="button"
                        class="modal-close"
                        data-close-modal
                        aria-label="Tutup">
                    &times;
                </button>
            </header>

            <form id="customerConfirmForm" method="POST">

                @csrf
                <input type="hidden" name="_method">

                <input type="hidden"
                       name="status"
                       disabled>

                <div class="modal-body">

                    <p id="customerConfirmMessage">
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
                            disabled>
                        Konfirmasi
                    </button>
                </footer>
            </form>
        </dialog>
    @endif
</div>

@endsection
