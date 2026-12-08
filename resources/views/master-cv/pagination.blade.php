<nav class="customers-pagination" aria-label="Halaman daftar Master CV">
    <p role="status">
        @if ($paginator->isNotEmpty())
            Menampilkan {{ number_format($paginator->firstItem(), 0, ',', '.') }}–{{ number_format($paginator->lastItem(), 0, ',', '.') }} dari {{ number_format($paginator->total(), 0, ',', '.') }} data
        @else
            Menampilkan 0 dari {{ number_format($paginator->total(), 0, ',', '.') }} data
        @endif
    </p>
    <div class="customer-actions">
        @if ($paginator->previousPageUrl())
            <a href="{{ $paginator->previousPageUrl() }}" class="btn btn-secondary" rel="prev">Sebelumnya</a>
        @else
            <button type="button" class="btn btn-secondary" disabled>Sebelumnya</button>
        @endif
        @foreach ($elements as $element)
            @if (is_string($element))
                <span aria-hidden="true">{{ $element }}</span>
            @else
                @foreach ($element as $page => $url)
                    @if ($page === $paginator->currentPage())
                        <span class="btn btn-primary" aria-current="page" aria-label="Halaman {{ $page }}">{{ $page }}</span>
                    @else
                        <a href="{{ $url }}" class="btn btn-secondary" aria-label="Halaman {{ $page }}">{{ $page }}</a>
                    @endif
                @endforeach
            @endif
        @endforeach
        @if ($paginator->nextPageUrl())
            <a href="{{ $paginator->nextPageUrl() }}" class="btn btn-secondary" rel="next">Berikutnya</a>
        @else
            <button type="button" class="btn btn-secondary" disabled>Berikutnya</button>
        @endif
    </div>
</nav>

