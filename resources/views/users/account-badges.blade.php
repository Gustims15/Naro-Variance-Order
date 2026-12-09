<div class="user-account-badges">
    <span class="customer-status user-role-badge" data-role="{{ $account->Role->value }}">{{ $account->Role->label() }}</span>
    <span class="customer-status" data-status="{{ $account->IsActive ? 'active' : 'inactive' }}">
        {{ $account->IsActive ? 'Aktif' : 'Nonaktif' }}
    </span>
</div>
