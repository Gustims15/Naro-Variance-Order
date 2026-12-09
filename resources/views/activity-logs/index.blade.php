@extends('layouts.app')

@use('App\Enums\ActivityEvent')
@use('App\Http\Controllers\ActivityLogController')

@section('title', 'Riwayat Aktivitas')

@section('content')
<div class="page-stack">
    <section class="card" aria-labelledby="activityTitle">
        <header class="card-heading users-toolbar">
            <h1 class="customers-title" id="activityTitle">Riwayat Aktivitas</h1>
        </header>
        <div class="card-body">
            @if ($errors->any())
                <p class="customer-alert customer-alert-error" role="alert">Filter tidak valid. Pilih kembali nilai filter.</p>
            @endif
            <form action="{{ route('activity-logs.index') }}" method="get" class="users-filters">
                <input type="search" name="search" value="{{ $filters['search'] ?? '' }}" class="form-control"
                       maxlength="50" placeholder="Cari pengguna" aria-label="Cari pengguna">
                <input type="date" name="date" class="form-control" aria-label="Filter tanggal (WIB)" value="{{ $filters['date'] ?? '' }}">
                <button type="submit" class="btn btn-primary">Cari</button>
                @if (array_filter(\Illuminate\Support\Arr::except($filters, 'page')))
                    <a href="{{ route('activity-logs.index') }}" class="btn btn-secondary">Reset</a>
                @endif
            </form>

            <div class="table-responsive" tabindex="0" role="region" aria-label="Tabel Riwayat Aktivitas">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th scope="col">No.</th>
                            <th scope="col">Pengguna</th>
                            <th scope="col">Modul</th>
                            <th scope="col">Aktivitas</th>
                            <th scope="col">Waktu (WIB)</th>
                            <th scope="col">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($activities as $log)
                            <tr>
                                <td>{{ $activities->firstItem() + $loop->index }}</td>
                                <td>{{ $log->User }}</td>
                                <td>{{ $modules[$log->Module] ?? $log->Module }}</td>
                                <td>{{ ActivityEvent::tryFrom($log->Action)?->label() ?? $log->Action }}</td>
                                <td>{{ $log->RegisterDate->setTimezone(ActivityLogController::TIMEZONE)->format('d/m/Y H:i:s') }}</td>
                                <td>
                                    <button type="button" class="btn btn-secondary action-icon-btn" popovertarget="activity-actions-{{ $log->Id }}"
                                            aria-label="Aksi aktivitas {{ $activities->firstItem() + $loop->index }}">
                                        <svg aria-hidden="true" viewBox="0 0 24 24" fill="currentColor">
                                            <circle cx="5" cy="12" r="1.75"/>
                                            <circle cx="12" cy="12" r="1.75"/>
                                            <circle cx="19" cy="12" r="1.75"/>
                                        </svg>
                                    </button>
                                    <div class="action-popover" id="activity-actions-{{ $log->Id }}" popover>
                                        <button type="button" data-open-modal="activityDetail"
                                                data-modal-url="{{ route('activity-logs.show', $log->Id) }}">Detail</button>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="empty-row"><p role="status">Tidak ada aktivitas pada halaman ini.</p></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $activities->onEachSide(1)->links('components.table-pagination', ['label' => 'Halaman riwayat aktivitas']) }}
        </div>
    </section>
    <dialog class="modal review-modal" id="activityDetail" aria-labelledby="activityDetailTitle">
        <header class="modal-header">
            <h2 id="activityDetailTitle">Detail Aktivitas</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Tutup">&times;</button>
        </header>
        <div class="modal-body review-modal-body" data-modal-content aria-live="polite"></div>
        <footer class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Tutup</button>
        </footer>
    </dialog>
</div>
@endsection
