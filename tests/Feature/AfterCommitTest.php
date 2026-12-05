<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use RoundlyConsulting\Coupons\DataTransferObjects\CreateCouponData;
use RoundlyConsulting\Coupons\Events\CouponCreated;
use RoundlyConsulting\Coupons\Events\CouponExhausted;
use RoundlyConsulting\Coupons\Events\CouponRedeemed;
use RoundlyConsulting\Coupons\Events\CouponRevoked;
use RoundlyConsulting\Coupons\Exceptions\CouponAtMaxUsage;
use RoundlyConsulting\Coupons\Exceptions\CouponCodeTaken;
use RoundlyConsulting\Coupons\Facades\Coupons;
use RoundlyConsulting\Coupons\Models\Coupon;
use RoundlyConsulting\Money\Money;

/**
 * The coupon events are `ShouldDispatchAfterCommit`: a listener failing on one runs once the
 * write is stored. It is reported, never thrown, so a caller does not retry a redemption that
 * already used the coupon, or a creation that already holds the code.
 */
function failingListener(string $event): void
{
    Exceptions::fake();
    Event::listen($event, function (): void {
        throw new RuntimeException('listener failed');
    });
}

it('never fails a stored redemption when a listener fails after the commit', function (string $event): void {
    failingListener($event);
    Coupon::factory()->active()->fixed(500, 'EUR')->create(['code' => 'ONCE', 'max_usage' => 1]);

    $result = Coupons::redeem('ONCE', Money::ofMinor(5000, 'EUR'));

    expect($result->total->minor())->toBe('4500')
        ->and(Coupon::query()->where('code', 'ONCE')->value('usage'))->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'listener failed');

    expect(fn () => Coupons::redeem('ONCE', Money::ofMinor(5000, 'EUR')))->toThrow(CouponAtMaxUsage::class);
})->with([CouponRedeemed::class, CouponExhausted::class]);

it('never fails a stored coupon when a CouponCreated listener fails', function (): void {
    failingListener(CouponCreated::class);

    $coupon = Coupons::create(CreateCouponData::fixed(Money::ofMinor(100, 'EUR'), 'MADE'));

    expect($coupon->exists)->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'listener failed');
    expect(fn () => Coupons::create(CreateCouponData::fixed(Money::ofMinor(100, 'EUR'), 'MADE')))
        ->toThrow(CouponCodeTaken::class);
});

it('never fails a stored revocation when a CouponRevoked listener fails', function (): void {
    failingListener(CouponRevoked::class);
    Coupon::factory()->active()->create(['code' => 'KILL']);

    expect(Coupons::revoke('KILL')->isExpired())->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'listener failed');
});
