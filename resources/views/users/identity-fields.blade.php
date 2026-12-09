@use('App\Enums\UserRole')

@php
    $fieldValue = function (string $name, ?string $default) use ($useOldInput): ?string {
        $value = $useOldInput ? old($name, $default) : $default;

        return is_scalar($value) ? (string) $value : ($value === null ? null : $default);
    };
@endphp

<section class="user-form-section" aria-labelledby="{{ $fieldPrefix }}IdentityTitle">
    <h2 class="user-section-title" id="{{ $fieldPrefix }}IdentityTitle">
        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
            <rect x="3" y="5" width="18" height="14" rx="2"/>
            <circle cx="8.5" cy="10" r="1.5"/>
            <path d="M6 15a2.5 2.5 0 0 1 5 0m3-5h4m-4 4h4"/>
        </svg>
        Informasi Pengguna
    </h2>
    <div class="form-grid">
        <div class="field user-form-full">
            <label for="{{ $fieldPrefix }}Name">Nama lengkap</label>
            <input class="form-control" id="{{ $fieldPrefix }}Name" name="full_name" type="text" maxlength="150"
                   value="{{ $fieldValue('full_name', $account?->FullName) }}" placeholder="Masukkan nama lengkap" required>
        </div>
        <div class="field">
            <label for="{{ $fieldPrefix }}Nik">NIK</label>
            <input class="form-control" id="{{ $fieldPrefix }}Nik" name="nik" type="text" maxlength="50"
                   value="{{ $fieldValue('nik', $account?->Nik) }}" placeholder="Masukkan NIK karyawan" required>
        </div>
        <div class="field">
            <label for="{{ $fieldPrefix }}Username">Username</label>
            <input class="form-control" id="{{ $fieldPrefix }}Username" name="username" type="text" maxlength="50" autocomplete="off"
                   value="{{ $fieldValue('username', $account?->User) }}" placeholder="Username tanpa spasi" required>
        </div>
    </div>
</section>

<section class="user-form-section" aria-labelledby="{{ $fieldPrefix }}AccessTitle">
    <h2 class="user-section-title" id="{{ $fieldPrefix }}AccessTitle">
        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75">
            <path d="M12 3 4 6v5c0 4.5 3 8 8 10 5-2 8-5.5 8-10V6l-8-3Z"/>
            <path d="m9 12 2 2 4-4"/>
        </svg>
        Hak Akses
    </h2>
    <div class="form-grid">
        <div class="field">
            <label for="{{ $fieldPrefix }}Role">Peran</label>
            @if ($canChangeRole)
                <select class="form-control" id="{{ $fieldPrefix }}Role" name="role" required>
                    @foreach ($roles as $role)
                        <option value="{{ $role->value }}" @selected($fieldValue('role', $account?->Role->value ?? UserRole::Staff->value) === $role->value)>
                            {{ $role->label() }}
                        </option>
                    @endforeach
                </select>
            @else
                <input class="form-control" id="{{ $fieldPrefix }}Role" value="{{ $account->Role->label() }}" readonly>
            @endif
        </div>
        <div class="field">
            <label for="{{ $fieldPrefix }}Status">Status akun</label>
            <select class="form-control" id="{{ $fieldPrefix }}Status" name="is_active" required>
                <option value="1" @selected((string) $fieldValue('is_active', $account === null || $account->IsActive ? '1' : '0') === '1')>Aktif</option>
                @if ($account === null || ! $account->is(auth()->user()))
                    <option value="0" @selected((string) $fieldValue('is_active', $account?->IsActive === false ? '0' : '1') === '0')>Nonaktif</option>
                @endif
            </select>
        </div>
    </div>
</section>
