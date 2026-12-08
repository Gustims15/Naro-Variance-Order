@extends('layouts.app')
@section('title', 'Riwayat Versi Master CV')

@section('content')
<section class="card" id="masterCvPage">
    <header class="card-heading users-toolbar">
        <h2 class="customers-title">Versi Master CV</h2>
        <a href="{{ route('master-cv.index') }}" class="btn btn-secondary">Kembali ke Master CV</a>
    </header>
    <div class="card-body">
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th scope="col">Versi</th><th scope="col">Sumber</th><th scope="col">File</th><th scope="col">Baru</th><th scope="col">Berubah</th><th scope="col">Tetap</th><th scope="col">Dinonaktifkan</th><th scope="col">Aktif</th><th scope="col">Actor</th></tr></thead>
                <tbody>
                    @forelse ($versions as $version)
                        <tr>
                            <td>{{ $version->VersionNumber }}</td>
                            <td>{{ $version->SourceType }} @if ($version->ChangeReason)<p class="form-note">{{ $version->ChangeReason }}</p>@endif</td>
                            <td>{{ $version->OriginalFileName ?? '—' }}</td>
                            <td>{{ $version->TotalNewMappings }}</td>
                            <td>{{ $version->TotalChangedMappings }}</td>
                            <td>{{ $version->TotalUnchangedMappings }}</td>
                            <td>{{ $version->TotalDeactivatedMappings }}</td>
                            <td>{{ $version->TotalActiveMappings }}</td>
                            <td>{{ $version->RegisterUser }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="empty-row"><p role="status">Belum ada versi Master CV.</p></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('master-cv.pagination', ['paginator' => $versions, 'label' => 'versi'])
    </div>
</section>
@endsection

