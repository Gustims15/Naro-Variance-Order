@if (session('status'))
    <p class="card card-body" role="status">{{ session('status') }}</p>
@endif
@if ($errors->default->any())
    <div class="card card-body" role="alert">
        <ul class="users-errors">
            @foreach ($errors->default->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
