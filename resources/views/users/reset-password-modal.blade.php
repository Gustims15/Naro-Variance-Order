<dialog class="modal review-modal user-reset-modal" id="resetUserPasswordModal" aria-labelledby="resetUserPasswordTitle"
        @if ($resetAccount !== null && $errors->resetUserPassword->any() && session('reset_password_account') === $resetAccount->Id)
            data-reopen-user-modal
        @endif>
    <header class="modal-header">
        <div class="user-modal-heading">
            <span class="user-modal-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
                    <rect x="5" y="10" width="14" height="11" rx="2"/>
                    <path d="M8 10V7a4 4 0 0 1 8 0v3m-4 4v3"/>
                </svg>
            </span>
            <h2 id="resetUserPasswordTitle">Reset Password</h2>
        </div>
        <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
    </header>
    <form class="review-modal-stack" method="POST" @if ($resetAccount !== null) action="{{ route('users.password', ['account' => $resetAccount] + $listQuery) }}" @endif data-user-submit>
        @csrf
        @method('PUT')
        <div class="modal-body review-modal-body user-form-body">
            <div class="user-reset-account">
                <strong data-reset-name>{{ $resetAccount?->FullName }}</strong>
                <span data-reset-username>{{ $resetAccount?->User }}</span>
            </div>
            @if ($errors->resetUserPassword->any())
                <div class="customer-alert customer-alert-error" role="alert" data-reset-errors>
                    <ul class="users-errors">
                        @foreach ($errors->resetUserPassword->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <div class="form-grid user-password-grid">
                @include('users.password-fields', ['passwordFieldPrefix' => 'resetUser'])
            </div>
            <p class="user-security-note">Sesi lama pengguna akan berakhir setelah password direset.</p>
        </div>
        <footer class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Batal</button>
            <button type="submit" class="btn btn-primary">Reset Password</button>
        </footer>
    </form>
</dialog>
