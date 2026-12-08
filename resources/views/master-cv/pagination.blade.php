@if ($paginator->hasPages())
    <nav class="customers-pagination" aria-label="Pagination {{ $label }}">
        <p>Halaman {{ $paginator->currentPage() }}</p>
        <div class="customer-actions">
            @if ($paginator->previousPageUrl())
                <a href="{{ $paginator->previousPageUrl() }}" class="btn btn-secondary">Sebelumnya</a>
            @endif
            @if ($paginator->nextPageUrl())
                <a href="{{ $paginator->nextPageUrl() }}" class="btn btn-secondary">Berikutnya</a>
            @endif
        </div>
    </nav>
@endif

