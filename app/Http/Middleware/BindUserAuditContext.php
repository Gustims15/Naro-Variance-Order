<?php

namespace App\Http\Middleware;

use App\Enums\ActivityEvent;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class BindUserAuditContext
{
    private const array AUDITED_FAILURES = [
        'dashboard' => 'Buka dasbor',
        'customers.index' => 'Buka Master Customer',
        'imports.index' => 'Buka Impor Data',
        'master-cv.index' => 'Buka Master CV',
        'users.index' => 'Buka Kelola Pengguna',
        'activity-logs.index' => 'Buka Riwayat Aktivitas',
        'profile.password' => 'Buka profil',
        'customers.store' => 'Tambah pelanggan',
        'customers.update' => 'Ubah pelanggan',
        'customers.status' => 'Ubah status pelanggan',
        'customers.destroy' => 'Hapus pelanggan',
        'imports.store' => 'Validasi file order',
        'imports.confirm' => 'Konfirmasi impor order',
        'imports.destroy' => 'Hapus data impor',
        'master-cv.manual' => 'Kelola Master CV',
        'master-cv.upload' => 'Unggah Master CV',
        'master-cv.layout' => 'Pilih tata letak workbook CV',
        'master-cv.commit' => 'Simpan perubahan Master CV',
        'users.store' => 'Tambah pengguna',
        'users.update' => 'Ubah pengguna',
        'users.status' => 'Ubah status pengguna',
        'users.password' => 'Atur ulang kata sandi pengguna',
        'profile.password.update' => 'Ubah kata sandi profil',
        'exports.store' => 'Buat export laporan',
        'exports.download' => 'Download export laporan',
    ];

    public function __construct(private readonly AuditService $audit) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 403);

        return $this->audit->runWithContext(new AuditContext($user->User), function () use ($request, $next, $user): Response {
            $action = self::AUDITED_FAILURES[$request->route()?->getName()] ?? null;
            if ($action === null) {
                return $next($request);
            }

            $failures = $this->audit->recordedFailures();
            $response = $next($request);

            if (($response->getStatusCode() >= 400 || isset($response->exception))
                && $this->audit->recordedFailures() === $failures) {
                $this->audit->record(ActivityEvent::ActionFailed, $user, after: ['Subject' => $action]);
            }

            return $response;
        });
    }
}
