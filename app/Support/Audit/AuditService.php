<?php

namespace App\Support\Audit;

use Fiber;
use InvalidArgumentException;
use LogicException;
use WeakMap;

final class AuditService
{
    public const array COLUMNS = ['RegisterDate', 'RegisterUser', 'RegisterPc', 'UpdateDate', 'UpdateUser', 'UpdatePc'];

    public const int MAX_BINDINGS = 2000;

    private ?AuditContext $context = null;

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

    public function maxRowsPerInsert(int $businessBindingsPerRow, int $reservedBindings = 0): int
    {
        if ($businessBindingsPerRow < 0 || $businessBindingsPerRow > self::MAX_BINDINGS - count(self::COLUMNS)
            || $reservedBindings < 0 || $reservedBindings > self::MAX_BINDINGS - $businessBindingsPerRow - count(self::COLUMNS)) {
            throw new InvalidArgumentException('The batch cannot fit one audited row within the SQL binding limit.');
        }

        return intdiv(self::MAX_BINDINGS - $reservedBindings, $businessBindingsPerRow + count(self::COLUMNS));
    }

    private function currentContext(): ?AuditContext
    {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? $this->context : ($this->fiberContexts[$fiber] ?? null);
    }

    private function sqlTimestamp(AuditContext $context): string
    {
        return $context->timestamp->format('Y-m-d\TH:i:s.v');
    }
}
