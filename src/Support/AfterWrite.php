<?php

declare(strict_types=1);

namespace RoundlyConsulting\Coupons\Support;

use Closure;
use Throwable;

/**
 * Fires an event about a write that is already stored. Outside a transaction a
 * `ShouldDispatchAfterCommit` event runs its listeners at once, and a failing one would throw
 * out of an action whose write happened: the caller would retry it (a second coupon with a taken
 * code). Here the failure is reported instead. Inside a host's transaction the listeners wait
 * for the host's commit, so nothing changes.
 *
 * @internal
 */
final class AfterWrite
{
    public static function dispatch(Closure $dispatch): void
    {
        try {
            $dispatch();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
