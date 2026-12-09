@use('Illuminate\Support\Str')

<div class="user-account-identity">
    <span class="user-account-initial" aria-hidden="true">{{ Str::upper(Str::substr($account->FullName, 0, 1)) }}</span>
    <div>
        <strong>{{ $account->FullName }}</strong>
        <span>{{ $account->User }}</span>
    </div>
</div>
