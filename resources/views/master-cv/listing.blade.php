    <section class="card" aria-labelledby="masterCvTitle">
        <header class="card-heading users-toolbar">
            <h2 class="customers-title" id="masterCvTitle">Daftar CV</h2>
            <div class="customer-actions">
                @if ($canImport)
                    <button type="button" class="btn btn-secondary" data-cv-open-import>Import Excel</button>
                @endif
                @if ($canManage)
                    <button type="button" class="btn btn-primary" data-cv-operation="create">Tambah Data</button>
                @endif
            </div>
        </header>

        <div class="card-body">
            @if (! $available)
                <p role="status">Akses data Master CV belum diaktifkan pada lingkungan ini.</p>
            @else
                <form action="{{ route('master-cv.index') }}" method="get" class="users-filters">
                    <input type="search" name="search" value="{{ $search }}" class="form-control"
                           autocomplete="off" placeholder="Cari Product No atau CV" aria-label="Cari Product No atau CV">
                    <select name="status" class="form-control" aria-label="Filter status">
                        <option value="active" @selected($status === 'active')>Aktif</option>
                        <option value="inactive" @selected($status === 'inactive')>Nonaktif</option>
                        <option value="all" @selected($status === 'all')>Semua Status</option>
                    </select>
                    <button type="submit" class="btn btn-primary">Cari</button>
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
                                @if ($canManage)
                                    <th scope="col">Aksi</th>
                                @endif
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
                                    @if ($canManage)
                                        <td data-cv-mapping="{{ $mapping->Id }}" data-cv-product="{{ $mapping->ProductNo }}" data-cv-code="{{ $mapping->masterCv->CvCode }}">
                                            <button type="button" class="btn btn-secondary action-icon-btn" popovertarget="cv-actions-{{ $mapping->Id }}" title="Aksi lainnya" aria-label="Aksi lainnya untuk {{ $mapping->ProductNo }}">
                                                <svg aria-hidden="true" viewBox="0 0 24 24" fill="currentColor"><circle cx="5" cy="12" r="1.75"/><circle cx="12" cy="12" r="1.75"/><circle cx="19" cy="12" r="1.75"/></svg>
                                            </button>
                                            <div class="action-popover" id="cv-actions-{{ $mapping->Id }}" popover>
                                                @foreach (($active ? ['update' => 'Edit Data', 'DEACTIVATION' => 'Nonaktifkan'] : ['reactivate' => 'Aktifkan Kembali']) + ['delete' => 'Hapus Data'] as $operation => $label)
                                                    <button type="button" data-cv-operation="{{ $operation }}">{{ $label }}</button>
                                                @endforeach
                                            </div>
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="{{ $canManage ? 6 : 5 }}" class="empty-row">
                                    <p role="status">{{ $search !== '' || $status !== 'active' ? 'Tidak ada mapping yang cocok.' : 'Belum ada mapping CV aktif.' }}</p>
                                </td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $mappings->onEachSide(1)->links('components.table-pagination', ['label' => 'Halaman daftar Master CV']) }}
            @endif
        </div>
    </section>
