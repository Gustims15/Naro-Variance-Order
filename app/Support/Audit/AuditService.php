<?php

namespace App\Support\Audit;

use App\Enums\ActivityEvent;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\User;
use Fiber;
use InvalidArgumentException;
use LogicException;
use WeakMap;

final class AuditService
{
    public const array COLUMNS = ['RegisterDate', 'RegisterUser', 'RegisterPc', 'UpdateDate', 'UpdateUser', 'UpdatePc'];

    public const int MAX_BINDINGS = 2000;

    public const int SQL_SERVER_MAX_BINDINGS = 2100;

    private ?AuditContext $context = null;

    private int $recordedFailures = 0;

    /** @var WeakMap<Fiber, AuditContext> */
    private WeakMap $fiberContexts;

    public function __construct()
    {
        $this->fiberContexts = new WeakMap;
    }

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $operation
     * @return TResult
     */
    public function runWithContext(AuditContext $context, callable $operation): mixed
    {
        $fiber = Fiber::getCurrent();
        $previous = $this->currentContext();

        if ($fiber === null) {
            $this->context = $context;
        } else {
            $this->fiberContexts[$fiber] = $context;
        }

        try {
            return $operation();
        } finally {
            if ($fiber === null) {
                $this->context = $previous;
            } elseif ($previous !== null) {
                $this->fiberContexts[$fiber] = $previous;
            } else {
                unset($this->fiberContexts[$fiber]);
            }
        }
    }

    public function requireContext(): AuditContext
    {
        return $this->currentContext() ?? throw new LogicException('A verified audit actor is required for this write.');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function insertAttributes(AuditContext $context, array $attributes = []): array
    {
        return array_replace($attributes, [
            'RegisterDate' => $this->sqlTimestamp($context),
            'RegisterUser' => $context->verifiedActor,
            'RegisterPc' => $context->verifiedDevice,
            'UpdateDate' => null,
            'UpdateUser' => null,
            'UpdatePc' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function updateAttributes(AuditContext $context, array $attributes = []): array
    {
        return array_replace(array_diff_key($attributes, array_flip(self::COLUMNS)), [
            'UpdateDate' => $this->sqlTimestamp($context),
            'UpdateUser' => $context->verifiedActor,
            'UpdatePc' => $context->verifiedDevice,
        ]);
    }

    public function maxRowsPerInsert(
        int $businessBindingsPerRow,
        int $reservedBindings = 0,
        int $maxBindings = self::MAX_BINDINGS,
    ): int {
        if ($maxBindings < count(self::COLUMNS) || $maxBindings > self::SQL_SERVER_MAX_BINDINGS || $businessBindingsPerRow < 0
            || $businessBindingsPerRow > $maxBindings - count(self::COLUMNS)
            || $reservedBindings < 0 || $reservedBindings > $maxBindings - $businessBindingsPerRow - count(self::COLUMNS)) {
            throw new InvalidArgumentException('The batch cannot fit one audited row within the SQL binding limit.');
        }

        return intdiv($maxBindings - $reservedBindings, $businessBindingsPerRow + count(self::COLUMNS));
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function record(
        ActivityEvent $event,
        ?User $actor,
        ?int $referenceId = null,
        array $before = [],
        array $after = [],
        ?string $ip = null,
        ?string $operationId = null,
    ): void {
        $identity = $actor?->User ?? 'Tidak terautentikasi';
        $context = $this->currentContext() ?? new AuditContext($identity);

        $newValues = $this->activityValues($event, $after);
        if ($operationId !== null) {
            $newValues['OperationKey'] = hash('sha256', $operationId);
        }

        $this->runWithContext($context, function () use ($event, $actor, $identity, $referenceId, $before, $newValues, $ip): void {
            $saved = (new ActivityLog)->forceFill([
                'UserId' => $actor?->Id,
                'User' => $identity,
                'Role' => $actor?->Role,
                'Module' => $event->module(),
                'Action' => $event->value,
                'ReferenceId' => $referenceId,
                'Description' => $event->label(),
                'OldValues' => $this->activityValues($event, $before) ?: null,
                'NewValues' => $newValues ?: null,
                'IpAddress' => filter_var($ip ?? '', FILTER_VALIDATE_IP) !== false ? $ip : null,
            ])->save();
            if (! $saved) {
                throw new LogicException('Activity append was interrupted.');
            }
        });
        if ($event->failed()) {
            $this->recordedFailures++;
        }
    }

    public function recordedFailures(): int
    {
        return $this->recordedFailures;
    }

    public function recordedOperation(ActivityEvent $event, User $actor, string $operationId): ?ActivityLog
    {
        return ActivityLog::query()->where('UserId', $actor->Id)->where('Action', $event->value)
            ->where('NewValues->OperationKey', hash('sha256', $operationId))->first(['ReferenceId']);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, int|bool|string|null>
     */
    public function activityValues(ActivityEvent $event, array $values): array
    {
        // Historical activity records retain their original JSON keys.
        if (! array_key_exists('CarMakerName', $values) && array_key_exists('CustomerName', $values)) {
            $values['CarMakerName'] = $values['CustomerName'];
        }
        $allowed = array_intersect_key($values, array_flip($event->fields()));

        return array_filter($allowed, static fn (mixed $value): bool => is_bool($value) || is_int($value)
            || (is_string($value) && strlen($value) <= 255) || $value === null);
    }

    /**
     * @param  array<string, int|bool|string|null>  $before
     * @param  array<string, int|bool|string|null>  $after
     * @return list<array{label: string, before: string, after: string}>
     */
    public function activityChanges(array $before, array $after): array
    {
        $labels = [
            'User' => 'Nama pengguna', 'FullName' => 'Nama lengkap', 'NikChanged' => 'NIK diperbarui',
            'CarMakerName' => 'Nama CarMaker', 'Role' => 'Peran', 'IsActive' => 'Status aktif',
            'ProductNo' => 'Nomor produk', 'CvCode' => 'Kode CV', 'Input' => 'Baris input',
            'New' => 'Mapping baru', 'Changed' => 'Mapping berubah', 'Unchanged' => 'Mapping tetap',
            'Deactivated' => 'Mapping dinonaktifkan', 'Duplicates' => 'Baris duplikat',
            'Worksheets' => 'Lembar kerja', 'Products' => 'Produk', 'Periods' => 'Periode',
            'Details' => 'Detail order', 'Duplicate' => 'Data identik', 'Errors' => 'Kesalahan validasi',
            'Status' => 'Status impor', 'IsDeleted' => 'Penghapusan',
            'RegisteredModels' => 'Model kendaraan baru',
        ];
        $changes = [];
        foreach ($labels as $field => $label) {
            $old = $this->displayActivityValue($field, $before[$field] ?? null);
            $new = $this->displayActivityValue($field, $after[$field] ?? null);
            if ($old !== $new) {
                $changes[] = ['label' => $label, 'before' => $old, 'after' => $new];
            }
        }

        return $changes;
    }

    private function displayActivityValue(string $field, int|bool|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return match ($field) {
            'IsActive' => (bool) $value ? 'Aktif' : 'Nonaktif',
            'IsDeleted' => (bool) $value ? 'Dihapus' : 'Tersedia',
            'Role' => UserRole::tryFrom((string) $value)?->label() ?? '—',
            'Status' => match ($value) {
                'READY' => 'Menunggu Konfirmasi',
                'COMPLETED' => 'Berhasil',
                'FAILED' => 'Gagal',
                'CANCELLED' => 'Dibatalkan',
                'EXPIRED' => 'Kedaluwarsa',
                'QUEUED', 'PENDING', 'PROCESSING', 'COMMITTING' => 'Diproses',
                default => '—',
            },
            default => is_bool($value) ? ($value ? 'Ya' : 'Tidak') : (string) $value,
        };
    }

    private function currentContext(): ?AuditContext
    {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? $this->context : ($this->fiberContexts[$fiber] ?? null);
    }

    private function sqlTimestamp(AuditContext $context): string
    {
        return $context->writeTimestamp()->format('Y-m-d\TH:i:s.v');
    }
}
