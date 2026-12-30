<?php

namespace App\Console\Commands;

use App\Enums\Permission;
use App\Models\CarMaker;
use App\Models\CarModel;
use App\Models\User;
use App\Support\Dashboard\DashboardCache;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Throwable;

#[Signature('nora:dashboard-warm {user} {--maker=} {--lane=} {--weeks=4,12} {--end=} {--month=} {--weekly-only} {--watch} {--interval=120}')]
#[Description('Siapkan cache dashboard dan ukur waktu baca ulang dalam ms')]
final class WarmDashboard extends Command
{
    public function handle(DashboardCache $cache): int
    {
        $user = (int) $this->argument('user');
        $maker = $this->option('maker');
        $lane = $this->option('lane');
        $weeks = array_unique(explode(',', (string) $this->option('weeks')));
        $end = $this->option('end');
        $month = $this->option('month');
        $interval = (int) $this->option('interval');
        foreach ([$this->argument('user'), $maker, $lane] as $id) {
            if ($id !== null && (! ctype_digit((string) $id) || (int) $id < 1)) {
                $this->error('Gunakan ID numerik positif.');

                return self::INVALID;
            }
        }
        foreach ($weeks as $length) {
            if (! ctype_digit($length) || (int) $length < 1 || (int) $length > 12) {
                $this->error('Panjang filter Weekly harus 1–12 minggu.');

                return self::INVALID;
            }
        }
        if ($interval < 30 || ($month !== null && ! preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $month))
            || ($end !== null && (! preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $end, $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])))) {
            $this->error('Gunakan --interval minimal 30, --month=YYYY-MM dan --end=YYYY-MM-DD.');

            return self::INVALID;
        }

        do {
            $actor = User::query()->where('IsActive', true)->where('IsDeleted', false)->findOrFail($user);
            Gate::forUser($actor)->authorize(Permission::ViewDashboard->value);
            $models = CarModel::query()
                ->whereIn('CarMakerId', CarMaker::query()->availableForReporting()->select('Id'))
                ->when($maker !== null, fn ($q) => $q->where('CarMakerId', (int) $maker))
                ->when($lane !== null, fn ($q) => $q->whereKey((int) $lane))
                ->orderBy('CarMakerId')->orderBy('Id')->get(['Id', 'CarMakerId']);
            if ($models->isEmpty()) {
                $this->error('Pasangan CarMaker dan CarLane tidak tersedia.');

                return self::FAILURE;
            }
            $failed = false;
            foreach ($models as $model) {
                $cm = (int) $model->CarMakerId;
                $cl = (int) $model->Id;
                $lock = Cache::store('dashboard')->lock("warm-$cm-$cl", 600);
                if (! $lock->get()) {
                    $this->warn("CM-$cm CL-$cl sedang diproses.");
                    $failed = true;
                    continue;
                }
                try {
                    [$options] = $cache->periods($actor, $cm, $cl);
                    $dates = $options['periods'];
                    if ($dates !== []) {
                        $last = CarbonImmutable::parse($end ?? $dates[0])->startOfWeek(CarbonImmutable::MONDAY);
                        $until = $last->addDays(6)->toDateString();
                        $starts = [];
                        foreach ($weeks as $length) {
                            $from = $last->subWeeks((int) $length - 1)->toDateString();
                            if ($end === null) {
                                $from = max($from, end($dates));
                            }
                            if (isset($starts[$from])) {
                                continue;
                            }
                            $starts[$from] = true;
                            $this->measure("CM-$cm CL-$cl Weekly $from / $until",
                                fn () => $cache->weekly($actor, $cm, $cl, $from, $until, true));
                        }
                    }
                    $period = $month ?? ($options['months'][0] ?? null);
                    if (! $this->option('weekly-only') && $period !== null && in_array($period, $options['months'], true)) {
                        $this->measure("CM-$cm CL-$cl Monthly $period",
                            fn () => $cache->monthly($actor, $cm, $cl, $period));
                    }
                } catch (Throwable $error) {
                    report($error);
                    $this->error("CM-$cm CL-$cl gagal. Periksa log Laravel.");
                    $failed = true;
                } finally {
                    $lock->release();
                }
            }
            if (! $this->option('watch')) {
                return $failed ? self::FAILURE : self::SUCCESS;
            }
            sleep($interval);
        } while (true);
    }

    private function measure(string $label, callable $load): void
    {
        $started = hrtime(true);
        [$data, $state] = $load();
        $first = (hrtime(true) - $started) / 1_000_000;
        $this->line(sprintf('%s | %s %.1f ms', $label, $state, $first));
        if ($state === 'HIT') {
            return;
        }
        if ($state === 'BYPASS') {
            throw new RuntimeException('Dashboard cache unavailable or source changed for '.$label);
        }
        $started = hrtime(true);
        [$cached, $next] = $load();
        $elapsed = (hrtime(true) - $started) / 1_000_000;
        $this->line(sprintf('%s | %s %.1f ms', $label, $next, $elapsed));
        if ($next !== 'HIT' || $data !== $cached) {
            throw new RuntimeException('Dashboard cache verification failed for '.$label);
        }
    }
}
