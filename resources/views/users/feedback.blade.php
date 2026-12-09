@if (session('status'))
    <p class="customer-alert customer-alert-success" role="status">{{ session('status') }}</p>
@endif
@if ($errors->default->any())
    <div class="customer-alert customer-alert-error" role="alert">
        <ul class="users-errors">
            @foreach ($errors->default->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
