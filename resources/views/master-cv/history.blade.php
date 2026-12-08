@extends('layouts.app')
@section('title', 'Riwayat Mapping CV')

@section('content')
<section class="card" id="masterCvPage">
    <header class="card-heading users-toolbar">
        <h2 class="customers-title">{{ $product }}</h2>
        <a href="{{ route('master-cv.index') }}" class="btn btn-secondary">Kembali ke Master CV</a>
    </header>
    <div class="card-body">
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th scope="col">CV</th><th scope="col">Mulai versi</th><th scope="col">Berakhir pada versi</th><th scope="col">Sumber</th><th scope="col">Alasan</th><th scope="col">Dicatat oleh</th></tr></thead>
                <tbody>
                    @foreach ($history as $row)
                        <tr>
                            <td>{{ $row->masterCv->CvCode }}</td>
                            <td>{{ $row->fromVersion->VersionNumber }}</td>
                            <td>{{ $row->toVersion?->VersionNumber ?? 'Aktif' }}</td>
                            <td>{{ $row->fromVersion->SourceType }}</td>
                            <td>{{ $row->toVersion?->ChangeReason ?? $row->fromVersion->ChangeReason ?? '—' }}</td>
                            <td>{{ $row->RegisterUser }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @include('master-cv.pagination', ['paginator' => $history, 'label' => 'riwayat mapping'])
    </div>
</section>
@endsection

