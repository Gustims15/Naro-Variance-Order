@extends('layouts.app')

@section('title', 'Master CV')

@section('content')
<div class="page-stack" id="masterCvPage">
    @if ($totals)
        <dl class="card cv-metrics">
            <div><dt>Mapping aktif</dt><dd>{{ number_format($totals['active']) }}</dd></div>
            <div><dt>Kode CV terdaftar</dt><dd>{{ number_format($totals['codes']) }}</dd></div>
        </dl>
    @endif

    <section class="card" aria-labelledby="masterCvTitle">
        <header class="card-heading users-toolbar">
            <h2 class="customers-title" id="masterCvTitle">Daftar CV</h2>
            <div class="customer-actions">
                @if ($available)
                    <a href="{{ route('master-cv.versions') }}" class="btn btn-secondary">Riwayat Versi</a>
                @endif
                @if ($canImport)
                    <button type="button" class="btn btn-secondary" data-open-modal="importCvModal">Import CV</button>
                @endif
                @if ($canManage)
                    <button type="button" class="btn btn-primary" data-open-modal="manualCvModal" data-cv-operation="create">Tambah</button>
                @endif
            </div>
        </header>

        <div class="card-body">
            @if (! $available)
                <p role="status">Akses data Master CV belum diaktifkan pada lingkungan ini.</p>
            @else
                <form action="{{ route('master-cv.index') }}" method="get" class="users-filters" data-cv-submit>
                    <input type="search" name="search" value="{{ $search }}" class="form-control"
                           autocomplete="off" placeholder="Cari Product No atau CV" aria-label="Cari Product No atau CV">
                    <select name="status" class="form-control" aria-label="Filter status">
                        <option value="active" @selected($status === 'active')>Aktif</option>
                        <option value="inactive" @selected($status === 'inactive')>Nonaktif</option>
                        <option value="all" @selected($status === 'all')>Semua Status</option>
                    </select>
                    <button type="submit" class="btn btn-primary">Terapkan</button>
                    @if ($search !== '' || $status !== 'active')
                        <a href="{{ route('master-cv.index') }}" class="btn btn-secondary">Reset</a>
                    @endif
                </form>

                <div class="table-responsive" tabindex="0" role="region" aria-label="Tabel Master CV">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th scope="col">No.</th>
                                <th scope="col">Product No.</th>
                                <th scope="col">CV</th>
                                <th scope="col">Status</th>
                                <th scope="col">Terakhir Diubah</th>
                                <th scope="col">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($mappings as $mapping)
                                @php($active = $mapping->ToVersionId === null)
                                <tr>
                                    <td>{{ $mappings->firstItem() + $loop->index }}</td>
                                    <td>{{ $mapping->ProductNo }}</td>
                                    <td>{{ $mapping->masterCv->CvCode }}</td>
                                    <td><span class="customer-status" data-status="{{ $active ? 'active' : 'inactive' }}">{{ $active ? 'Aktif' : 'Nonaktif' }}</span></td>
                                    <td>{{ ($mapping->UpdateDate ?? $mapping->RegisterDate)->setTimezone(config('app.timezone'))->format('d/m/Y H:i') }}</td>
                                    <td>
                                        <div class="customer-actions">
                                            <a href="{{ route('master-cv.history', $mapping->Id) }}" class="btn btn-secondary">Riwayat</a>
                                            @if ($canManage)
                                                @foreach ($active ? ['update' => 'Edit', 'CORRECTION' => 'Koreksi', 'DEACTIVATION' => 'Nonaktifkan'] : ['reactivate' => 'Aktifkan kembali'] as $operation => $label)
                                                    <button type="button" class="btn btn-secondary" data-open-modal="manualCvModal"
                                                            data-cv-operation="{{ $operation }}" data-cv-mapping="{{ $mapping->Id }}"
                                                            data-cv-product="{{ $mapping->ProductNo }}" data-cv-code="{{ $mapping->masterCv->CvCode }}">{{ $label }}</button>
                                                @endforeach
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="empty-row">
                                    <p role="status">{{ $search !== '' || $status !== 'active' ? 'Tidak ada mapping yang cocok.' : 'Belum ada mapping CV aktif.' }}</p>
                                </td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @include('master-cv.pagination', ['paginator' => $mappings, 'label' => 'mapping'])
            @endif
        </div>
    </section>

    @if ($available)
        <section class="card" aria-labelledby="cvMonitoring">
            <header class="card-heading"><h2 class="customers-title" id="cvMonitoring">Monitoring CV</h2></header>
            <div class="card-body">
                <p class="form-note" role="status">Cakupan CV per Customer, daftar Product No. tanpa CV, dan dampak perubahan CV tersedia setelah data terhubung melalui Import Order.</p>
            </div>
        </section>
    @endif
    @if ($canManage)
        @include('master-cv.form-modal')
    @endif
    @if ($canImport)
        @include('master-cv.import-modal')
    @endif
</div>
@endsection

