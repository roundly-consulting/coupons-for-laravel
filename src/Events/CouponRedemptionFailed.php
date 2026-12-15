<?php

declare(strict_types=1);

namespace RoundlyConsulting\Coupons\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use RoundlyConsulting\Coupons\Enums\RedemptionFailureReason;

/**
 * Dispatched on every rejected redemption attempt that flows through the
 * redemption action, carrying the attempted code, the failing reason, and the
 * redeemer (when one was supplied). Useful for fraud and analytics hooks. Fires right
 * away, even inside a host's transaction: the attempt happened whether or not anything commits.
 * It fires after the redemption's own transaction ends, so a listener's writes are not rolled
 * back with the refusal, and a failing listener is reported instead of replacing the refusal.
 */
final class CouponRedemptionFailed
{
    use Dispatchable;

    public function __construct(
        public string $code,
        public RedemptionFailureReason $reason,
        public ?Model $redeemer = null,
    ) {}
}
