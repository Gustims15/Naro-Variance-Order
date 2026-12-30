@extends('layouts.app')

@section('title', 'CarMaker')

@section('content')
@php
    $canManage = auth()->user()->can(\App\Enums\Permission::ManageCarMakers->value);

    $createErrors = $errors->getBag('createCarMaker');
    $editErrors = $errors->getBag('editCarMaker');

    $recoveryMode = $editErrors->any()
        ? 'edit'
        : ($createErrors->any() ? 'create' : '');

    $formErrors = $recoveryMode === 'edit'
        ? $editErrors
        : $createErrors;

    $recoveryCarMakerId = $recoveryMode === 'edit'
        ? old('_customer_id')
        : null;

    $recoveryCarMaker = $canManage
        && $recoveryMode === 'edit'
        && is_scalar($recoveryCarMakerId)
        ? $carmakers->getCollection()->first(
            fn ($carmaker) => (string) $carmaker->Id === (string) $recoveryCarMakerId
        )
        : null;

    $canRecover = $recoveryMode === 'create'
        || ($recoveryMode === 'edit' && $recoveryCarMaker !== null);

    $recoveryName = is_string(old('name'))
        ? old('name')
        : '';

    $recoveryStatus = in_array(old('status'), ['active', 'inactive'], true)
        ? old('status')
        : '';
@endphp

<div class="page-stack" id="carmakersPage">

    <section class="card" aria-labelledby="carmakersTitle">

        <header class="card-heading users-toolbar">
            <h1 class="carmakers-title" id="carmakersTitle">
                Daftar CarMaker
            </h1>

            @if ($canManage)
                <button type="button"
                        class="btn btn-primary"
                        data-open-modal="carmakerFormModal">
                    Tambah CarMaker
                </button>
            @endif
        </header>

        <div class="card-body">

            @if (session('status'))
                <div class="carmaker-alert carmaker-alert-success"
                     role="status">
                    {{ session('status') }}
                </div>
            @endif

            @php
                $pageErrors = [];

                foreach ($errors->getBags() as $bagName => $bag) {
                    if (
                        $canRecover
                        && in_array($bagName, ['createCarMaker', 'editCarMaker'], true)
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
                <div class="carmaker-alert carmaker-alert-error"
                    role="alert">

                    @foreach ($pageErrors as $error)
                        <p>{{ $error }}</p>
                    @endforeach

                    @if ($recoveryMode === 'edit' && !$canRecover)
                        <p>
                            CarMaker tidak tersedia pada halaman ini.
                            Silakan cari dan buka kembali CarMaker terkait.
                        </p>
                    @endif

                </div>
            @endif
            <form method="GET"
                  action="{{ route('carmakers.index') }}"
                  class="users-filters">

                <input type="search"
                       class="form-control"
                       id="carmakerSearch"
                       name="search"
                       value="{{ $search }}"
                       maxlength="150"
                       placeholder="Cari carmaker..."
                       aria-label="Cari carmaker">

                <select class="form-control"
                        id="carmakerStatusFilter"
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
                    <a href="{{ route('carmakers.index') }}"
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
                            <th scope="col">CarMaker</th>
                            <th scope="col">Status</th>

                            @if ($canManage)
                                <th scope="col">Aksi</th>
                            @endif
                        </tr>
                    </thead>

                    <tbody>

                        @forelse ($carmakers as $carmaker)

                            <tr>
                                <td>
                                    {{ $carmakers->firstItem() + $loop->index }}
                                </td>

                                <td>
                                    {{ $carmaker->CarMakerName }}
                                </td>

                                <td>
                                    <span class="carmaker-status"
                                          data-status="{{ $carmaker->IsActive ? 'active' : 'inactive' }}">

                                        {{ $carmaker->IsActive ? 'Aktif' : 'Nonaktif' }}

                                    </span>
                                </td>

                                @if ($canManage)
                                    <td>
                                        <button type="button" class="btn btn-secondary action-icon-btn"
                                                popovertarget="carmaker-actions-{{ $carmaker->Id }}"
                                                aria-label="Aksi untuk {{ $carmaker->CarMakerName }}">
                                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="currentColor">
                                                <circle cx="5" cy="12" r="1.75"/>
                                                <circle cx="12" cy="12" r="1.75"/>
                                                <circle cx="19" cy="12" r="1.75"/>
                                            </svg>
                                        </button>
                                        <div class="action-popover" id="carmaker-actions-{{ $carmaker->Id }}" popover>

                                            <button type="button"
                                                    data-open-modal="carmakerFormModal"
                                                    data-carmaker-name="{{ $carmaker->CarMakerName }}"
                                                    data-carmaker-status="{{ $carmaker->IsActive ? 'active' : 'inactive' }}"
                                                    data-update-url="{{ route('carmakers.update', ['carmaker' => $carmaker] + $listQuery) }}">
                                                <svg class="action-popover-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
                                                    <path d="m14 5 5 5M4 20l5-1L20 8l-4-4L5 15z"/>
                                                </svg>
                                                Edit CarMaker
                                            </button>

                                            <button type="button"
                                                    data-open-modal="carmakerConfirmModal"
                                                    data-carmaker-name="{{ $carmaker->CarMakerName }}"
                                                    data-next-status="{{ $carmaker->IsActive ? 'inactive' : 'active' }}"
                                                    data-confirm-url="{{ route('carmakers.status', ['carmaker' => $carmaker] + $listQuery) }}">
                                                <svg class="action-popover-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
                                                    <circle cx="12" cy="12" r="8"/>
                                                    <path d="{{ $carmaker->IsActive ? 'M8 12h8' : 'm8 12 3 3 5-6' }}"/>
                                                </svg>
                                                {{ $carmaker->IsActive ? 'Nonaktifkan' : 'Aktifkan' }}
                                            </button>
                                            @can(\App\Enums\Permission::DeleteCarMakers->value)
                                                <button type="button" class="action-popover-danger"
                                                        data-open-modal="carmakerConfirmModal"
                                                        data-carmaker-name="{{ $carmaker->CarMakerName }}"
                                                        data-confirm-url="{{ route('carmakers.destroy', ['carmaker' => $carmaker] + $listQuery) }}">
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
                                        Tidak ada CarMaker yang cocok.
                                    @else
                                        Belum ada data CarMaker.
                                    @endif

                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{ $carmakers->onEachSide(1)->links('components.table-pagination', ['label' => 'Halaman daftar CarMaker']) }}
        </div>
    </section>

    @if ($canManage)

        <dialog class="modal"
                id="carmakerFormModal"
                aria-labelledby="carmakerFormTitle">

            <header class="modal-header">

                <h2 id="carmakerFormTitle">
                    Tambah CarMaker
                </h2>

                <button type="button"
                        class="modal-close"
                        data-close-modal
                        aria-label="Tutup">
                    &times;
                </button>

            </header>

            <form id="carmakerForm"
                    method="POST"
                    action="{{ route('carmakers.store') }}"
                    data-store-url="{{ route('carmakers.store') }}"
                    data-recovery-mode="{{ $canRecover ? $recoveryMode : '' }}"
                    data-recovery-update-url="{{ $recoveryCarMaker ? route('carmakers.update', ['carmaker' => $recoveryCarMaker] + $listQuery) : '' }}">

                @csrf

                <input type="hidden"
                       name="_method"
                       value="PUT"
                       disabled>

                <div class="modal-body">

                    <div class="field">

                        <label for="carmakerName">
                            Nama CarMaker
                        </label>

                       <input type="text"
                                class="form-control {{ $canRecover && $formErrors->has('name') ? 'carmaker-input-invalid' : '' }}"
                                id="carmakerName"
                                name="name"
                                value="{{ $canRecover ? $recoveryName : '' }}"
                                autocomplete="off"
                                required
                                maxlength="150"
                                aria-invalid="{{ $canRecover && $formErrors->has('name') ? 'true' : 'false' }}"
                                aria-describedby="carmakerNameError"
                                autofocus>

                            <p class="carmaker-field-error"
                            id="carmakerNameError"
                            @if (!$canRecover || !$formErrors->has('name')) hidden @endif>
                                {{ $canRecover ? $formErrors->first('name') : '' }}
                            </p>
                    </div>

                    <div class="field">

                        <label for="carmakerStatus">
                            Status
                        </label>

                        <select class="form-control {{ $canRecover && $formErrors->has('status') ? 'carmaker-input-invalid' : '' }}"
                                id="carmakerStatus"
                                name="status"
                                aria-invalid="{{ $canRecover && $formErrors->has('status') ? 'true' : 'false' }}"
                                aria-describedby="carmakerStatusError"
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

                        <p class="carmaker-field-error"
                        id="carmakerStatusError"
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
                id="carmakerConfirmModal"
                aria-labelledby="carmakerConfirmTitle"
                aria-describedby="carmakerConfirmMessage">

            <header class="modal-header">

                <h2 id="carmakerConfirmTitle">
                    Ubah Status CarMaker
                </h2>

                <button type="button"
                        class="modal-close"
                        data-close-modal
                        aria-label="Tutup">
                    &times;
                </button>
            </header>

            <form id="carmakerConfirmForm" method="POST">

                @csrf
                <input type="hidden" name="_method">

                <input type="hidden"
                       name="status"
                       disabled>

                <div class="modal-body">

                    <p id="carmakerConfirmMessage">
                        Konfirmasi perubahan status CarMaker.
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
