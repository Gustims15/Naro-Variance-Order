@extends('layouts.app')

@section('title', 'Kelola Pengguna')

@section('content')
<div class="page-stack">
    @include('users.feedback')

    <section class="card" aria-labelledby="usersTitle">
        <header class="card-heading users-toolbar user-directory-heading">
            <h1 id="usersTitle">Kelola Pengguna</h1>
            <button type="button" class="btn btn-primary user-add-button" data-open-modal="userModal">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M12 5v14M5 12h14"/>
                </svg>
                Tambah Pengguna
            </button>
        </header>

        <div class="card-body user-directory-body">
            <form class="users-filters" method="GET"
                    action="{{ route('users.index') }}" data-user-submit>

                    <input class="form-control" type="search"
                        id="userSearch" name="search" maxlength="100"
                        value="{{ $filters['search'] ?? '' }}"
                        placeholder="Nama, username, atau NIK"
                        aria-label="Cari pengguna">

                    <select class="form-control" id="userRoleFilter"
                            name="role" aria-label="Filter peran">
                        <option value="">Semua peran</option>
                        @foreach ($roles as $role)
                            <option value="{{ $role->value }}"
                                @selected(($filters['role'] ?? '') === $role->value)>
                                {{ $role->label() }}
                            </option>
                        @endforeach
                    </select>

                    <select class="form-control" id="userStatusFilter"
                            name="status" aria-label="Filter status">
                        <option value="">Semua status</option>
                        <option value="active"
                            @selected(($filters['status'] ?? '') === 'active')>
                            Aktif
                        </option>
                        <option value="inactive"
                            @selected(($filters['status'] ?? '') === 'inactive')>
                            Nonaktif
                        </option>
                    </select>

                    <button class="btn btn-primary" type="submit">Cari</button>

                    @if (array_filter($filters))
                        <a class="btn btn-secondary"
                        href="{{ route('users.index') }}">Reset</a>
                    @endif

                </form>

            <div class="table-responsive user-directory-table" tabindex="0" role="region" aria-label="Daftar pengguna">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th scope="col">Pengguna</th>
                            <th scope="col">NIK</th>
                            <th scope="col">Peran</th>
                            <th scope="col">Status</th>
                            <th scope="col">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($accounts as $account)
                            <tr>
                                <th scope="row">@include('users.account-identity')</th>
                                <td>{{ $account->Nik }}</td>
                                <td>
                                    <div class="user-account-badges">
                                        <span class="carmaker-status user-role-badge"
                                            data-role="{{ $account->Role->value }}">
                                            {{ $account->Role->label() }}
                                        </span>
                                    </div>
                                </td>

                                <td>
                                    <span class="carmaker-status"
                                        data-status="{{ $account->IsActive ? 'active' : 'inactive' }}">
                                        {{ $account->IsActive ? 'Aktif' : 'Nonaktif' }}
                                    </span>
                                </td>
                                <td>
                                    @can('update', $account)
                                        <button type="button" class="btn btn-secondary action-icon-btn" popovertarget="user-actions-{{ $account->Id }}"
                                                aria-label="Aksi untuk {{ $account->User }}">
                                            <svg aria-hidden="true" viewBox="0 0 24 24" fill="currentColor">
                                                <circle cx="5" cy="12" r="1.75"/>
                                                <circle cx="12" cy="12" r="1.75"/>
                                                <circle cx="19" cy="12" r="1.75"/>
                                            </svg>
                                        </button>
                                        <div class="action-popover" id="user-actions-{{ $account->Id }}" popover>
                                            <button type="button" data-open-modal="editUserModal{{ $account->Id }}">
                                                <svg class="action-popover-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
                                                    <path d="m14 5 5 5M4 20l5-1L20 8l-4-4L5 15z"/>
                                                </svg>
                                                Edit Pengguna
                                            </button>
                                            @unless ($account->is(auth()->user()))
                                                <form method="POST" action="{{ route('users.status', $account) }}" data-user-submit>
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="is_active" value="{{ $account->IsActive ? '0' : '1' }}">
                                                    <button type="submit" @class(['action-popover-danger' => $account->IsActive])>
                                                        <svg class="action-popover-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
                                                            <circle cx="9" cy="7" r="4"/>
                                                            <path d="M2 21v-2a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v2"/>
                                                            <path d="{{ $account->IsActive ? 'm17 8 5 5m0-5-5 5' : 'm16 11 2 2 4-5' }}"/>
                                                        </svg>
                                                        {{ $account->IsActive ? 'Nonaktifkan' : 'Aktifkan' }}
                                                    </button>
                                                </form>
                                            @endunless
                                            @can('resetPassword', $account)
                                                @include('users.reset-password-trigger')
                                            @endcan
                                            @unless ($account->is(auth()->user()))
                                                @can('deactivate', $account)
                                                    <button type="button" class="action-popover-danger" data-open-modal="deleteUserModal{{ $account->Id }}">
                                                        <svg class="action-popover-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
                                                            <path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13m-8 3v7m4-7v7"/>
                                                        </svg>
                                                        Hapus
                                                    </button>
                                                @endcan
                                            @endunless
                                        </div>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="empty-row">{{ array_filter($filters) ? 'Tidak ada pengguna yang cocok.' : 'Belum ada data pengguna.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{ $accounts->onEachSide(1)->links('components.table-pagination', ['label' => 'Halaman daftar pengguna']) }}
        </div>
    </section>

    <dialog class="modal review-modal user-create-modal" id="userModal" aria-labelledby="userModalTitle" aria-describedby="userModalDescription"
            @if ($errors->createUser->any()) data-reopen-user-modal @endif>
        <header class="modal-header">
            <div class="user-modal-heading">
                <span class="user-modal-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
                        <circle cx="9" cy="7" r="3.5"/>
                        <path d="M2 20v-2a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v2m3-14v8m-4-4h8"/>
                    </svg>
                </span>
                <div>
                    <h2 id="userModalTitle">Tambah Pengguna</h2>
                    <p id="userModalDescription">Buat akun dan tentukan akses pengguna.</p>
                </div>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
        </header>

        <form class="review-modal-stack" method="POST" action="{{ route('users.store') }}" data-user-submit>
            @csrf
            <div class="modal-body review-modal-body user-form-body">
                @if ($errors->createUser->any())
                    <div class="carmaker-alert carmaker-alert-error" role="alert">
                        <ul class="users-errors">
                            @foreach ($errors->createUser->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                @include('users.identity-fields', ['account' => null, 'canChangeRole' => true, 'fieldPrefix' => 'createUser', 'useOldInput' => $errors->createUser->any()])
                <section class="user-form-section" aria-labelledby="userSecurityTitle">
                    <h2 class="user-section-title" id="userSecurityTitle">Keamanan Akun</h2>
                    <div class="form-grid user-password-grid">
                        @include('users.password-fields', ['passwordLabel' => 'Password awal', 'passwordFieldPrefix' => 'createUser'])
                    </div>
                </section>
            </div>
            <footer class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
                <button type="submit" class="btn btn-primary">Simpan Pengguna</button>
            </footer>
        </form>
    </dialog>

    @foreach ($accounts as $account)
        @can('update', $account)
            @include('users.edit-modal')
            @unless ($account->is(auth()->user()))
                @can('deactivate', $account)
                    @include('users.delete-modal')
                @endcan
            @endunless
        @endcan
    @endforeach

    @php
        $resetAccount = $accounts->firstWhere('Id', session('reset_password_account'));
        if ($resetAccount !== null && auth()->user()->cannot('resetPassword', $resetAccount)) {
            $resetAccount = null;
        }
    @endphp
    @include('users.reset-password-modal', ['resetAccount' => $resetAccount])
</div>
@endsection
