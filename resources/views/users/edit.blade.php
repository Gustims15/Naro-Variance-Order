@extends('layouts.app')

@section('title', 'Edit Pengguna')

@section('content')
<div class="page-stack">
    @include('users.feedback')

    <section class="card" aria-labelledby="editUserTitle">
        <header class="card-heading users-toolbar">
            <h2 id="editUserTitle">Edit Pengguna</h2>
            <a class="btn btn-secondary" href="{{ route('users.index') }}">Kembali</a>
        </header>
        <form method="POST" action="{{ route('users.update', $account) }}" data-user-submit>
            @csrf
            @method('PUT')
            <div class="card-body form-grid">
                @include('users.identity-fields', ['canChangeRole' => auth()->user()->can('changeRole', [$account, $account->Role])])
            </div>
            <footer class="modal-footer">
                <button class="btn btn-primary" type="submit">Simpan</button>
            </footer>
        </form>
    </section>

    @can('resetPassword', $account)
        <section class="card" id="reset-password" aria-labelledby="resetPasswordTitle">
            <header class="card-heading"><h2 id="resetPasswordTitle">Reset Password</h2></header>
            <form method="POST" action="{{ route('users.password', $account) }}" data-user-submit>
                @csrf
                @method('PUT')
                <div class="card-body form-grid">
                    @include('users.password-fields')
                </div>
                <footer class="modal-footer">
                    <button class="btn btn-primary" type="submit">Reset password</button>
                </footer>
            </form>
        </section>
    @endcan
</div>
@endsection
