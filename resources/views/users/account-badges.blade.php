<div class="user-account-badges">
    <span class="carmaker-status user-role-badge" data-role="{{ $account->Role->value }}">{{ $account->Role->label() }}</span>
    <span class="carmaker-status" data-status="{{ $account->IsActive ? 'active' : 'inactive' }}">
        {{ $account->IsActive ? 'Aktif' : 'Nonaktif' }}
    </span>
</div>
