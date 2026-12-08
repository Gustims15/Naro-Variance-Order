@use('App\Enums\UserRole')

<div class="field">
    <label for="userNik">NIK</label>
    <input class="form-control" id="userNik" name="nik" type="text" maxlength="50"
           value="{{ old('nik', $account?->Nik) }}" required>
</div>
<div class="field">
    <label for="userName">Nama lengkap</label>
    <input class="form-control" id="userName" name="full_name" type="text" maxlength="150"
           value="{{ old('full_name', $account?->FullName) }}" required>
</div>
<div class="field">
    <label for="userUsername">Username</label>
    <input class="form-control" id="userUsername" name="username" type="text" maxlength="50" autocomplete="off"
           value="{{ old('username', $account?->User) }}" required>
</div>
<div class="field">
    <label for="userRole">Role</label>
    @if ($canChangeRole)
        <select class="form-control" id="userRole" name="role" required>
            @foreach ($roles as $role)
                <option value="{{ $role->value }}" @selected(old('role', $account?->Role->value ?? UserRole::Staff->value) === $role->value)>
                    {{ $role->label() }}
                </option>
            @endforeach
        </select>
    @else
        <input class="form-control" id="userRole" value="{{ $account->Role->label() }}" readonly>
    @endif
</div>
<div class="field">
    <label for="userStatus">Status</label>
    <select class="form-control" id="userStatus" name="is_active" required>
        <option value="1" @selected((string) old('is_active', $account === null || $account->IsActive ? '1' : '0') === '1')>Aktif</option>
        @if ($account === null || ! $account->is(auth()->user()))
            <option value="0" @selected((string) old('is_active', $account?->IsActive === false ? '0' : '1') === '0')>Nonaktif</option>
        @endif
    </select>
</div>
