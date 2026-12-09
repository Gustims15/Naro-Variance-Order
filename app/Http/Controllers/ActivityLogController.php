<?php

namespace App\Http\Controllers;

use App\Enums\ActivityEvent;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\User;
use App\Support\Audit\AuditService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ActivityLogController extends Controller
{
    public const string TIMEZONE = 'Asia/Jakarta';

    public function index(Request $request): View
    {
        $query = $this->visibleTo($request->user());
        $modules = ActivityEvent::modules();
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:50'],
            'date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1753-01-02', 'before:9999-12-31'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:214748365'],
        ]);

        if (isset($filters['search'])) {
            $search = strtr($filters['search'], ['!' => '!!', '%' => '!%', '_' => '!_', '[' => '![']);
            $query->whereRaw("[User] LIKE ? ESCAPE '!'", ['%'.$search.'%']);
        }
        if (isset($filters['date'])) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $filters['date'], self::TIMEZONE);
            $query->where('RegisterDate', '>=', $date->utc()->format('Y-m-d\TH:i:s'))
                ->where('RegisterDate', '<', $date->addDay()->utc()->format('Y-m-d\TH:i:s'));
        }

        $activities = $query->orderByDesc('RegisterDate')->orderByDesc('Id')
            ->paginate(10, ['Id', 'User', 'Module', 'Action', 'RegisterDate'])
            ->appends(collect($filters)->except('page')->all());

        return view('activity-logs.index', compact('activities', 'filters', 'modules'));
    }

    public function show(Request $request, int $activity, AuditService $audit): Response
    {
        $log = $this->visibleTo($request->user())->findOrFail($activity, [
            'Id', 'User', 'Role', 'Module', 'Action', 'Description', 'ReferenceId', 'RegisterDate', 'OldValues', 'NewValues',
        ]);
        $event = ActivityEvent::tryFrom($log->Action);
        $before = $event === null ? [] : $audit->activityValues($event, $log->OldValues ?? []);
        $after = $event === null ? [] : $audit->activityValues($event, $log->NewValues ?? []);

        $changes = $audit->activityChanges($before, $after);
        $description = match ($event) {
            ActivityEvent::OrderImportDeleted => match ($after['Status'] ?? null) {
                'FAILED' => 'Data impor dengan status Gagal telah dihapus.',
                'COMPLETED' => 'Data impor telah dihapus dan tidak lagi digunakan dalam proses operasional.',
                default => 'Data impor telah dihapus.',
            },
            default => $after['Result'] ?? $after['Subject'] ?? $log->Description,
        };

        return response()->view('activity-logs.detail', compact('log', 'event', 'changes', 'description'))
            ->header('Cache-Control', 'no-store');
    }

    /** @return Builder<ActivityLog> */
    private function visibleTo(User $actor): Builder
    {
        Gate::forUser($actor)->authorize(Permission::ViewActivityLogs->value);
        $query = ActivityLog::query()->where('Module', '<>', 'navigation');

        if ($actor->Role === UserRole::Admin) {
            $query->where(fn (Builder $visible): Builder => $visible
                ->where('Role', UserRole::Staff->value)
                ->orWhere(fn (Builder $own): Builder => $own->where('UserId', $actor->Id)
                    ->where('Role', UserRole::Admin->value)));
        }

        return $query;
    }
}
