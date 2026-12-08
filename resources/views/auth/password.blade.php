@extends('layouts.app')

@section('title', 'Ubah Password')

@section('content')
<div class="page-stack">
    @include('users.feedback')
    <section class="card" aria-labelledby="changePasswordTitle">
        <header class="card-heading"><h2 id="changePasswordTitle">Ubah Password</h2></header>
        <form method="POST" action="{{ route('profile.password.update') }}" data-user-submit>
            @csrf
            @method('PUT')
            <div class="modal-body">
                <div class="field">
                    <label for="currentPassword">Password saat ini</label>
                    <input class="form-control" id="currentPassword" name="current_password" type="password"
                           autocomplete="current-password" required>
                </div>
                @include('users.password-fields')
            </div>
            <footer class="modal-footer">
                <button class="btn btn-primary" type="submit">Ubah password</button>
            </footer>
        </form>
    </section>
</div>
@endsection
