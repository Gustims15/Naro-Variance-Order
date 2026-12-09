@use('App\Enums\ActivityEvent')
@use('App\Http\Controllers\ActivityLogController')

<header class="activity-detail-header">
    <div class="activity-detail-user">
        <span class="user-profile-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
                <circle cx="12" cy="8" r="4"/>
                <path d="M4 21v-2a5 5 0 0 1 5-5h6a5 5 0 0 1 5 5v2"/>
            </svg>
        </span>
        <div>
            <strong>{{ $log->User }}</strong>
            <span>{{ $log->Role?->label() ?? 'Peran tidak tercatat' }}</span>
        </div>
    </div>
    @if ($event !== null)
        <span class="customer-status" data-status="{{ $event->failed() ? 'failed' : 'completed' }}">
            {{ $event->failed() ? 'Gagal' : 'Berhasil' }}
        </span>
    @endif
</header>

<dl class="form-grid activity-detail-grid">
    <div class="field">
        <dt>Modul</dt>
        <dd>{{ ActivityEvent::modules()[$log->Module] ?? 'Modul lain' }}</dd>
    </div>
    <div class="field">
        <dt>Waktu</dt>
        <dd>{{ $log->RegisterDate->setTimezone(ActivityLogController::TIMEZONE)->format('d/m/Y H:i:s') }} WIB</dd>
    </div>
    <div class="field">
        <dt>Aktivitas</dt>
        <dd>{{ $event?->label() ?? 'Aktivitas tercatat' }}</dd>
    </div>
    @if ($log->ReferenceId !== null)
        <div class="field">
            <dt>{{ $log->Module === 'master_cv' ? 'Referensi versi CV' : 'Referensi data' }}</dt>
            <dd>{{ $log->ReferenceId }}</dd>
        </div>
    @endif
</dl>

@if ($changes !== [])
    <section class="field" aria-labelledby="activityChangesTitle">
        <h3 class="activity-detail-section-title" id="activityChangesTitle">Perubahan Data</h3>
        <div class="table-responsive" tabindex="0" role="region" aria-labelledby="activityChangesTitle">
            <table class="data-table">
                <thead><tr><th scope="col">Data</th><th scope="col">Sebelum</th><th scope="col">Sesudah</th></tr></thead>
                <tbody>
                    @foreach ($changes as $change)
                        <tr>
                            <th scope="row">{{ $change['label'] }}</th>
                            <td>{{ $change['before'] }}</td>
                            <td>{{ $change['after'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif

@if ($description !== $event?->label() && filled($description))
    <section class="field">
        <h3 class="activity-detail-section-title">Keterangan</h3>
        <p>{{ $description }}</p>
    </section>
@endif
