@extends('layouts.app')

@section('title', 'Kelola Pengguna')

@section('content')

<div class="page-stack" id="usersPage">
    <section class="card">
        <header class="card-heading users-toolbar">
            <span>Daftar Pengguna</span>
            <button type="button"
                    class="btn btn-primary"
                    data-open-modal="userModal">
                Tambah Pengguna
            </button>
        </header>

        <div class="card-body">
            <div class="users-filters">
                <input class="form-control"
                       type="search"
                       id="userSearch"
                       placeholder="Cari NIK atau nama"
                       aria-label="Cari pengguna"
                       disabled>

                <select class="form-control"
                        id="userRoleFilter"
                        aria-label="Filter Role"
                        disabled>

                    <option>Semua Role</option>
                    <option>Admin</option>
                    <option>Staff</option>

                </select>

            </div>

            <div class="table-responsive">
                <table class="data-table">

                    <thead>
                        <tr>
                            <th>No.</th>
                            <th>NIK</th>
                            <th>Nama</th>
                            <th>Role</th>
                            <th>Status</th>
                            <th>Aksi</th>
                        </tr>

                    </thead>

                    <tbody>
                        <tr>
                            <td colspan="6" class="empty-row">
                                Belum ada data pengguna.
                            </td>
                        </tr>
                    </tbody>

                </table>

            </div>

        </div>

    </section>

    <dialog class="modal" id="userModal"
            aria-labelledby="userModalTitle">

        <header class="modal-header">
            <h2 id="userModalTitle">Tambah Pengguna</h2>
            <button type="button"
                    class="modal-close"
                    data-close-modal
                    aria-label="Tutup">
                &times;
            </button>
        </header>

        <form id="userForm" method="POST">
            @csrf
            <div class="modal-body">
                <div class="field">
                    <label for="userNik">NIK</label>
                    <input class="form-control"
                           id="userNik"
                           name="nik"
                           type="text"
                           autocomplete="username"
                           required>

                </div>

                <div class="field">
                    <label for="userName">Nama</label>
                    <input class="form-control"
                           id="userName"
                           name="name"
                           autocomplete="off"
                           required>
                </div>

                <div class="field">
                    <label for="userPassword">Password</label>
                    <input class="form-control"
                           id="userPassword"
                           type="password"
                           name="password"
                           autocomplete="new-password"
                           required>
                </div>

                <div class="field">
                    <label for="userRole">Role</label>
                    <select class="form-control"
                            id="userRole"
                            name="role">
                        <option value="Staff">Staff</option>
                        <option value="Admin">Admin</option>

                    </select>
                </div>

                <div class="field">
                    <label for="userStatus">Status</label>
                    <select class="form-control"
                            id="userStatus"
                            name="is_active">
                        <option value="1">Aktif</option>
                        <option value="0">Nonaktif</option>

                    </select>
                </div>

            </div>

            <footer class="modal-footer">
                <button type="button"
                        class="btn btn-secondary"
                        data-close-modal>
                    Batal
                </button>

                <button type="button"
                        class="btn btn-primary"
                        disabled>
                    Simpan
                </button>

            </footer>

        </form>

    </dialog>

</div>

@endsection
