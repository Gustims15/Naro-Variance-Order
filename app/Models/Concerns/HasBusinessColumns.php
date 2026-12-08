<?php

namespace App\Models\Concerns;

use App\Support\Audit\AuditService;
use Illuminate\Database\Eloquent\Model;
use LogicException;

trait HasBusinessColumns
{
    public $timestamps = false;

    public $incrementing = true;

    protected $primaryKey = 'Id';

    protected $keyType = 'int';

    protected static function bootHasBusinessColumns(): void
    {
        static::saving(function (Model $model): void {
            $audit = app(AuditService::class);

            if (! $model->exists) {
                $model->setRawAttributes($audit->insertAttributes($audit->requireContext(), $model->getAttributes()));

                return;
            }

            $auditKeys = array_flip(AuditService::COLUMNS);
            $model->setRawAttributes(array_replace(
                array_diff_key($model->getAttributes(), $auditKeys),
                array_intersect_key($model->getRawOriginal(), $auditKeys),
            ));

            if (! $model->isDirty()) {
                return;
            }

            if ($model->isAppendOnly()) {
                throw new LogicException('This record is append-only.');
            }

            $model->setRawAttributes(array_replace($model->getAttributes(), $audit->updateAttributes($audit->requireContext())));
        });

        static::deleting(function (Model $model): void {
            if ($model->isAppendOnly()) {
                throw new LogicException('This record is append-only.');
            }

            app(AuditService::class)->requireContext();
        });
    }

    protected function initializeHasBusinessColumns(): void
    {
        $this->mergeCasts([
            'RegisterDate' => 'immutable_datetime',
            'UpdateDate' => 'immutable_datetime',
        ]);
    }

    protected function isAppendOnly(): bool
    {
        return false;
    }

    protected function incrementOrDecrement(mixed $column, mixed $amount, mixed $extra, mixed $method): never
    {
        throw new LogicException('Use an explicit audited Query Builder update for atomic counters.');
    }

    /**
     * @param  array<string, int|float>  $columns
     * @param  array<string, mixed>  $extra
     */
    protected function incrementOrDecrementEach(array $columns, array $extra, string $method): never
    {
        throw new LogicException('Use an explicit audited Query Builder update for atomic counters.');
    }
}
