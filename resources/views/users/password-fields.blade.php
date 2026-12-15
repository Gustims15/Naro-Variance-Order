@php
    $enhanced = isset($passwordFieldPrefix);
    $policyId = $enhanced ? $passwordFieldPrefix.'Policy' : 'passwordPolicy';
    $policy = \App\Support\Auth\UserAccountInput::PASSWORD_MESSAGE;
@endphp

@foreach ([
    ['name' => 'password', 'id' => $enhanced ? $passwordFieldPrefix.'Password' : 'newPassword',
        'label' => $passwordLabel ?? 'Password baru'],
    ['name' => 'password_confirmation', 'id' => $enhanced ? $passwordFieldPrefix.'Confirmation' : 'confirmPassword',
        'label' => 'Konfirmasi '.lcfirst($passwordLabel ?? 'Password baru')],
] as $field)
    <div class="field">
        <label for="{{ $field['id'] }}">{{ $field['label'] }}</label>
        @if ($enhanced)<div class="user-password-control">@endif
        <input class="form-control" id="{{ $field['id'] }}" name="{{ $field['name'] }}" type="password"
               @if ($enhanced) placeholder="{{ $loop->first ? 'Masukkan password' : 'Ulangi password' }}" @endif
               autocomplete="new-password" data-new-password
               data-password-message="{{ $policy }}"
               data-required-message="{{ \App\Support\Auth\UserAccountInput::PASSWORD_REQUIRED_MESSAGE }}"
               data-confirmation-message="{{ \App\Support\Auth\UserAccountInput::PASSWORD_CONFIRMATION_MESSAGE }}"
               data-max-bytes="{{ \App\Support\Auth\UserAccountInput::PASSWORD_MAX_BYTES }}"
               pattern="{{ \App\Support\Auth\UserAccountInput::PASSWORD_PATTERN }}"
               title="{{ $policy }}" @if ($loop->first) aria-describedby="{{ $policyId }}" @endif required>
        @if ($enhanced)
            @include('components.password-toggle', ['target' => $field['id'], 'label' => lcfirst($field['label'])])
            </div>
        @elseif ($loop->first)
            <p class="form-note" id="{{ $policyId }}">{{ $policy }}</p>
        @endif
    </div>
@endforeach

@if ($enhanced)
    <p class="form-note user-form-full" id="{{ $policyId }}">{{ $policy }}</p>
@endif
