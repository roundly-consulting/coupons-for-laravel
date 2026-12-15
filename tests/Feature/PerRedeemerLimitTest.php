<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use RoundlyConsulting\Coupons\Exceptions\CouponAlreadyRedeemed;
use RoundlyConsulting\Coupons\Facades\Coupons;
use RoundlyConsulting\Coupons\Models\Coupon;
use RoundlyConsulting\Coupons\Models\CouponRedemption;
use RoundlyConsulting\Coupons\Tests\Fixtures\Customer;
use RoundlyConsulting\Money\Money;
use RoundlyConsulting\PackageToolkit\Exceptions\InvalidConfigurationException;

it('enforces a one-per-customer cap', function (): void {
    $coupon = Coupon::factory()->fixed(500, 'EUR')->active()->create(['max_usage_per_redeemer' => 1]);
    $ada = Customer::query()->create(['name' => 'Ada']);
    $lin = Customer::query()->create(['name' => 'Lin']);

    $coupon->redeemBy($ada, Money::ofMinor(5000, 'EUR'));

    expect(fn () => $coupon->redeemBy($ada, Money::ofMinor(5000, 'EUR')))
        ->toThrow(CouponAlreadyRedeemed::class);

    $coupon->redeemBy($lin, Money::ofMinor(5000, 'EUR'));

    expect($coupon->usageBy($ada))->toBe(1)
        ->and($coupon->usageBy($lin))->toBe(1)
        ->and($coupon->fresh()->usage)->toBe(2);
});

it('removes redemptions when the coupon is deleted', function (): void {
    $coupon = Coupon::factory()->fixed(500, 'EUR')->active()->create();
    $coupon->redeemBy(Customer::query()->create(['name' => 'Ada']), Money::ofMinor(5000, 'EUR'));

    $coupon->forceDelete();

    expect(CouponRedemption::withTrashed()->count())->toBe(0);
});

// Regression: `coupons.redeemer.track` had to be the exact bool `true`. The env yields strings,
// so COUPONS_TRACK_REDEEMERS=1 silently switched tracking off — and "one per customer" with it.
it('reads redeemer tracking from env-style values', function (mixed $track, bool $tracked): void {
    config()->set('coupons.redeemer.track', $track);
    $coupon = Coupon::factory()->fixed(500, 'EUR')->active()->create(['code' => 'ONCE', 'max_usage_per_redeemer' => 1]);
    $ada = Customer::query()->create(['name' => 'Ada']);

    $coupon->redeemBy($ada, Money::ofMinor(5000, 'EUR'));

    expect($coupon->redemptions()->count())->toBe($tracked ? 1 : 0)
        ->and($coupon->remainingUsageFor($ada))->toBe($tracked ? 0 : null);

    if ($tracked) {
        expect(fn () => $coupon->redeemBy($ada, Money::ofMinor(5000, 'EUR')))->toThrow(CouponAlreadyRedeemed::class);
    }

    $this->artisan('about', ['--only' => 'coupons'])
        ->expectsOutputToContain($tracked ? 'ON' : 'OFF')
        ->assertSuccessful();
})->with([
    'string 1' => ['1', true],
    'string true' => ['true', true],
    'string on' => ['on', true],
    'string yes' => ['yes', true],
    'int 1' => [1, true],
    'bool true' => [true, true],
    'string 0' => ['0', false],
    'string false' => ['false', false],
    'string off' => ['off', false],
    'int 0' => [0, false],
    'bool false' => [false, false],
]);

it('refuses a mistyped redeemer tracking switch (strict config)', function (): void {
    config()->set('coupons.redeemer.track', 'disabled');
    $coupon = Coupon::factory()->fixed(500, 'EUR')->active()->create(['code' => 'ONCE', 'max_usage_per_redeemer' => 1]);

    expect(fn () => $coupon->redeemBy(Customer::query()->create(['name' => 'Ada']), Money::ofMinor(5000, 'EUR')))
        ->toThrow(
            InvalidConfigurationException::class,
            'Configuration value [coupons.redeemer.track] must be a boolean (true/false, 1/0, on/off or yes/no), [disabled] given.',
        )
        ->and($coupon->redemptions()->count())->toBe(0);
});

// Regression: with tracking switched off the guard still counted the rows written while it was
// on, so the redeemers who had them stayed refused forever while everyone else was unlimited —
// and remainingUsageFor() already answered null ("not enforced").
it('stops enforcing the per-redeemer cap once tracking is switched off', function (): void {
    $coupon = Coupon::factory()->fixed(500, 'EUR')->active()->create(['code' => 'ONCE', 'max_usage_per_redeemer' => 1]);
    $ada = Customer::query()->create(['name' => 'Ada']);

    $coupon->redeemBy($ada, Money::ofMinor(5000, 'EUR'));
    config()->set('coupons.redeemer.track', false);

    expect(Coupons::check($coupon, redeemer: $ada))->toBeNull()
        ->and($coupon->isAtMaximumUsageFor($ada))->toBeFalse()
        ->and($coupon->remainingUsageFor($ada))->toBeNull()
        ->and($coupon->redeemBy($ada, Money::ofMinor(5000, 'EUR'))->discount->minor())->toBe('500')
        // History stays readable: the earlier row is still there, no new one is written.
        ->and($coupon->usageBy($ada))->toBe(1)
        ->and($coupon->fresh()?->usage)->toBe(2);
});

// Regression: the per-redeemer count was a plain read. Inside a host's MySQL transaction
// (REPEATABLE READ) that had already read, it saw the snapshot of that first read, so a
// redemption another connection committed meanwhile was missed and a cap of one passed twice.
// The coupon row is locked and current; the redeemer's rows are now read with a lock too.
it('counts a redemption committed after the host transaction first read', function (): void {
    $default = config('database.default');
    config()->set('database.connections.racer', config("database.connections.{$default}"));
    $coupon = Coupon::factory()->fixed(500, 'EUR')->active()->create(['max_usage_per_redeemer' => 1]);
    $ada = Customer::query()->create(['name' => 'Ada']);

    $redeem = fn () => DB::transaction(function () use ($coupon, $ada): void {
        // The host's own read first: MySQL takes the transaction's snapshot here.
        CouponRedemption::query()->count();

        // Another connection redeems for Ada and commits.
        DB::connection('racer')->table('coupon_redemptions')->insert([
            'coupon_id' => $coupon->getKey(),
            'redeemer_type' => $ada->getMorphClass(),
            'redeemer_id' => $ada->getKey(),
            'amount_discounted' => 500,
            'currency' => 'EUR',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection('racer')->table('coupons')->where('id', $coupon->getKey())->increment('usage');

        $coupon->redeemBy($ada, Money::ofMinor(5000, 'EUR'));
    });

    expect($redeem)->toThrow(CouponAlreadyRedeemed::class)
        ->and($coupon->redemptions()->count())->toBe(1);
})->skip(fn (): bool => DB::connection()->getDriverName() === 'sqlite', 'a second SQLite connection opens another in-memory database');
