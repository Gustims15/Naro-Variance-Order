<button type="button" @isset($buttonClass) class="{{ $buttonClass }}" @endisset
        data-open-modal="resetUserPasswordModal"
        data-reset-url="{{ route('users.password', ['account' => $account] + $listQuery) }}"
        data-reset-name="{{ $account->FullName }}"
        data-reset-username="{{ $account->User }}">
    <svg class="action-popover-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
        <circle cx="8" cy="15.5" r="4.5"/>
        <path d="m11.2 12.3 7-7H21v3h-3v3h-3"/>
    </svg>
    Reset Password
</button>
