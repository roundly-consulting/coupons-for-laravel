<?php

declare(strict_types=1);

namespace RoundlyConsulting\Coupons\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RoundlyConsulting\Coupons\DataTransferObjects\RedeemCouponData;
use RoundlyConsulting\Coupons\DataTransferObjects\RedemptionResult;
use RoundlyConsulting\Coupons\Enums\RedemptionFailureReason;
use RoundlyConsulting\Coupons\Events\CouponExhausted;
use RoundlyConsulting\Coupons\Events\CouponRedeemed;
use RoundlyConsulting\Coupons\Events\CouponRedemptionFailed;
use RoundlyConsulting\Coupons\Exceptions\CouponAlreadyRedeemed;
use RoundlyConsulting\Coupons\Exceptions\CouponAtMaxUsage;
use RoundlyConsulting\Coupons\Exceptions\CouponExpired;
use RoundlyConsulting\Coupons\Exceptions\CouponNotFound;
use RoundlyConsulting\Coupons\Exceptions\CouponNotRedeemable;
use RoundlyConsulting\Coupons\Exceptions\CurrencyMismatch;
use RoundlyConsulting\Coupons\Exceptions\MinimumSpendNotMet;
use RoundlyConsulting\Coupons\Models\Coupon;
use RoundlyConsulting\Coupons\Support\CodeFormat;
use RoundlyConsulting\Coupons\Support\CommittedTransaction;
use RoundlyConsulting\Coupons\Support\CouponModel;
use RoundlyConsulting\Coupons\Support\RedemptionGuard;
use RoundlyConsulting\Money\Money;
use RoundlyConsulting\PackageToolkit\Support\Config;
use Throwable;

final readonly class RedeemCouponAction
{
    public function __construct(
        private RedemptionGuard $guard,
    ) {}

    /**
     * Validate a coupon and redeem it atomically: the eligibility checks and the
     * usage increment run inside a single transaction against a row locked with
     * lockForUpdate, so two concurrent redemptions can never exceed max_usage. The
     * transaction runs on the coupon model's own connection — a lock taken outside a
     * transaction on that connection would be released the moment it was taken.
     *
     * @throws CouponNotFound when the code resolves to no coupon.
     * @throws CurrencyMismatch|MinimumSpendNotMet|CouponExpired|CouponAtMaxUsage|CouponAlreadyRedeemed
     */
    public function execute(RedeemCouponData $data): RedemptionResult
    {
        $couponId = $this->resolveCouponId($data->coupon, $data->redeemer);

        // A refusal leaves the transaction as a value: it ends without a write, and
        // CouponRedemptionFailed runs after it, so its listeners' writes are never rolled back.
        /** @var array{string, RedemptionFailureReason, CouponNotFound|CouponNotRedeemable}|null $refusal */
        $refusal = null;

        $result = CommittedTransaction::run($this->newQuery()->getModel()->getConnection(), function () use ($couponId, $data, &$refusal): ?RedemptionResult {
            $refusal = null;

            $coupon = $this->newQuery()
                ->whereKey($couponId)
                ->lockForUpdate()
                ->first();

            if ($coupon === null) {
                $code = $this->describe($data->coupon);
                $refusal = [$code, RedemptionFailureReason::NotFound, CouponNotFound::forCode($code)];

                return null;
            }

            $reason = $this->guard->redemptionFailure($coupon, $data->price, $data->redeemer);

            if ($reason !== null) {
                $refusal = [$coupon->code, $reason, $this->guard->exceptionFor($coupon, $reason, $data->price)];

                return null;
            }

            $discount = $coupon->discountFor($data->price);
            $total = $data->price->subtract($discount);

            $coupon->increment('usage');
            $coupon->refresh();

            $this->recordRedemption($coupon, $discount, $data->redeemer);

            $result = new RedemptionResult(
                coupon: $coupon,
                discount: $discount,
                total: $total,
                redeemer: $data->redeemer,
                freeShipping: $coupon->isFreeShipping(),
            );

            CouponRedeemed::dispatch($coupon, $result);

            // Fire exactly once: only the redemption that brings usage up to the
            // cap matches; the next attempt is rejected before it can increment.
            if ($coupon->max_usage > 0 && $coupon->usage === $coupon->max_usage) {
                CouponExhausted::dispatch($coupon);
            }

            return $result;
        });

        if ($refusal !== null || $result === null) {
            [$code, $reason, $exception] = $refusal ?? [$this->describe($data->coupon), RedemptionFailureReason::NotFound, CouponNotFound::forCode($this->describe($data->coupon))];

            $this->fail($code, $reason, $data->redeemer);

            throw $exception;
        }

        return $result;
    }

    /**
     * Fire CouponRedemptionFailed. A failing listener is reported, never thrown: the caller gets
     * the refusal it asked about, not the listener's exception.
     */
    private function fail(string $code, RedemptionFailureReason $reason, ?Model $redeemer): void
    {
        try {
            CouponRedemptionFailed::dispatch($code, $reason, $redeemer);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function recordRedemption(Coupon $coupon, Money $discount, ?Model $redeemer): void
    {
        // Env-style values ('1', 'true', 'on', 'yes' / '0', 'false', 'off', 'no') count.
        if ($redeemer === null || ! Config::boolean('coupons.redeemer.track', true)) {
            return;
        }

        $coupon->redemptions()->create([
            'redeemer_type' => $redeemer->getMorphClass(),
            'redeemer_id' => $redeemer->getKey(),
            // money's cast writes the amount and its currency column together.
            'amount_discounted' => $discount,
        ]);
    }

    private function resolveCouponId(Coupon|string $coupon, ?Model $redeemer): int
    {
        if ($coupon instanceof Coupon) {
            return (int) $coupon->getKey();
        }

        $found = $this->newQuery()->whereCode($coupon)->first();

        if ($found === null) {
            $code = CodeFormat::normalize($coupon);

            $this->fail($code, RedemptionFailureReason::NotFound, $redeemer);

            throw CouponNotFound::forCode($code);
        }

        return (int) $found->getKey();
    }

    private function describe(Coupon|string $coupon): string
    {
        return $coupon instanceof Coupon ? $coupon->code : $coupon;
    }

    /**
     * @return Builder<Coupon>
     */
    private function newQuery(): Builder
    {
        return CouponModel::class()::query();
    }
}
