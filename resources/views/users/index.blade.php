@extends('layouts.app')

@section('title', 'Kelola Pengguna')

@section('content')
<div class="page-stack" id="usersPage">
    @include('users.feedback')

    <section class="card" aria-label="Daftar Pengguna">
        <header class="card-heading users-toolbar">
            <span>Daftar Pengguna</span>
            <button type="button" class="btn btn-primary" data-open-modal="userModal">Tambah Pengguna</button>
        </header>

        <div class="card-body">
            <form class="users-filters" method="GET" action="{{ route('users.index') }}" data-user-submit>
                <input class="form-control" type="search" id="userSearch" name="search"
                       value="{{ $filters['search'] ?? '' }}" placeholder="Cari username, nama, atau NIK" aria-label="Cari pengguna">
                <select class="form-control" id="userRoleFilter" name="role" aria-label="Filter Role">
                    <option value="">Semua Role</option>
                    @foreach ($roles as $role)
                        <option value="{{ $role->value }}" @selected(($filters['role'] ?? '') === $role->value)>{{ $role->label() }}</option>
                    @endforeach
                </select>
                <select class="form-control" name="status" aria-label="Filter Status">
                    <option value="">Semua Status</option>
                    <option value="active" @selected(($filters['status'] ?? '') === 'active')>Aktif</option>
                    <option value="inactive" @selected(($filters['status'] ?? '') === 'inactive')>Nonaktif</option>
                </select>
                <button class="btn btn-secondary" type="submit">Terapkan</button>
                @if (array_filter($filters))
                    <a class="btn btn-secondary" href="{{ route('users.index') }}">Reset</a>
                @endif
            </form>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th scope="col">No.</th>
                            <th scope="col">NIK</th>
                            <th scope="col">Username</th>
                            <th scope="col">Nama</th>
                            <th scope="col">Role</th>
                            <th scope="col">Status</th>
                            <th scope="col">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($accounts as $account)
                            <tr>
                                <td>{{ $accounts->firstItem() + $loop->index }}</td>
                                <td>{{ $account->Nik }}</td>
                                <td>{{ $account->User }}</td>
                                <td>{{ $account->FullName }}</td>
                                <td>{{ $account->Role->label() }}</td>
                                <td>{{ $account->IsActive ? 'Aktif' : 'Nonaktif' }}</td>
                                <td>
                                    <div class="users-actions">
                                        @can('update', $account)
                                            <a class="btn btn-secondary" href="{{ route('users.edit', $account) }}">Edit</a>
                                            @if (! $account->is(auth()->user()))
                                                <form method="POST" action="{{ route('users.status', $account) }}" data-user-submit>
                                                    @csrf
                                                    @method('PATCH')
                                                    <input type="hidden" name="is_active" value="{{ $account->IsActive ? '0' : '1' }}">
                                                    <button class="btn btn-secondary" type="submit">{{ $account->IsActive ? 'Nonaktifkan' : 'Aktifkan' }}</button>
                                                </form>
                                            @endif
                                        @endcan
                                        @can('resetPassword', $account)
                                            <a class="btn btn-secondary" href="{{ route('users.edit', $account) }}#reset-password">Reset password</a>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="empty-row">{{ array_filter($filters) ? 'Tidak ada pengguna yang cocok.' : 'Belum ada data pengguna.' }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <nav class="users-toolbar users-summary" aria-label="Halaman daftar pengguna">
                <span>{{ $accounts->firstItem() ?? 0 }}–{{ $accounts->lastItem() ?? 0 }} dari {{ $accounts->total() }} pengguna</span>
                <div class="users-actions">
                    @if ($accounts->previousPageUrl())
                        <a class="btn btn-secondary" rel="prev" href="{{ $accounts->previousPageUrl() }}">Sebelumnya</a>
                    @endif
                    @if ($accounts->nextPageUrl())
                        <a class="btn btn-secondary" rel="next" href="{{ $accounts->nextPageUrl() }}">Berikutnya</a>
                    @endif
                </div>
            </nav>
        </div>
    </section>

    <dialog class="modal" id="userModal" aria-labelledby="userModalTitle"
            @if ($errors->createUser->any()) data-reopen-user-modal @endif>
        <header class="modal-header">
            <h2 id="userModalTitle">Tambah Pengguna</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
        </header>

        <form id="userForm" method="POST" action="{{ route('users.store') }}" data-user-submit>
            @csrf
            <div class="modal-body">
                @if ($errors->createUser->any())
                    <ul class="users-errors" role="alert">
                        @foreach ($errors->createUser->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                @endif
                @include('users.identity-fields', ['account' => null, 'canChangeRole' => true])
                @include('users.password-fields')
            </div>
            <footer class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
                <button type="submit" class="btn btn-primary">Simpan</button>
            </footer>
        </form>
    </dialog>
</div>
@endsection
