@php
    $fieldPrefix = 'editUser'.$account->Id;
    $reopen = $errors->editUser->any() && session('edit_user_account') === $account->Id;
@endphp
<dialog class="modal review-modal user-edit-modal" id="editUserModal{{ $account->Id }}" aria-labelledby="{{ $fieldPrefix }}Title"
        @if ($reopen) data-reopen-user-modal @endif>
    <header class="modal-header">
        <h2 id="{{ $fieldPrefix }}Title">Edit Pengguna</h2>
        <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
    </header>

    <header class="card-body users-toolbar user-profile-header">
        <div class="user-profile-details">
            @include('users.account-identity')
            @include('users.account-badges')
        </div>
        @can('resetPassword', $account)
            @include('users.reset-password-trigger', ['buttonClass' => 'btn btn-secondary user-icon-button'])
        @endcan
    </header>

    <form class="review-modal-stack" method="POST" action="{{ route('users.update', ['account' => $account] + $listQuery) }}" data-user-submit>
        @csrf
        @method('PUT')
        <div class="modal-body review-modal-body user-form-body">
            @if ($reopen)
                <div class="customer-alert customer-alert-error" role="alert">
                    <ul class="users-errors">
                        @foreach ($errors->editUser->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @include('users.identity-fields', [
                'canChangeRole' => auth()->user()->can('changeRole', [$account, $account->Role]),
                'useOldInput' => $reopen,
            ])
        </div>
        <footer class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
            <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
        </footer>
    </form>
</dialog>
