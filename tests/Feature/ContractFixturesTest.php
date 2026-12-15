<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Coupons\DataTransferObjects\CreateCouponData;
use RoundlyConsulting\Coupons\Enums\DiscountType;
use RoundlyConsulting\Coupons\Enums\RedemptionFailureReason;
use RoundlyConsulting\Coupons\Events\CouponCreated;
use RoundlyConsulting\Coupons\Events\CouponExhausted;
use RoundlyConsulting\Coupons\Events\CouponRedeemed;
use RoundlyConsulting\Coupons\Events\CouponRedemptionFailed;
use RoundlyConsulting\Coupons\Events\CouponRevoked;
use RoundlyConsulting\Coupons\Exceptions\CouponAlreadyRedeemed;
use RoundlyConsulting\Coupons\Exceptions\CouponAtMaxUsage;
use RoundlyConsulting\Coupons\Exceptions\CouponCodeTaken;
use RoundlyConsulting\Coupons\Exceptions\CouponExpired;
use RoundlyConsulting\Coupons\Exceptions\CouponNotFound;
use RoundlyConsulting\Coupons\Exceptions\CurrencyMismatch;
use RoundlyConsulting\Coupons\Exceptions\InvalidCouponConfiguration;
use RoundlyConsulting\Coupons\Exceptions\InvalidCouponDefinition;
use RoundlyConsulting\Coupons\Exceptions\MinimumSpendNotMet;
use RoundlyConsulting\Coupons\Facades\Coupons;
use RoundlyConsulting\Coupons\Models\Coupon;
use RoundlyConsulting\Coupons\Support\CodeFormat;
use RoundlyConsulting\Coupons\Tests\Fixtures\Customer;
use RoundlyConsulting\Money\Money;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;

/*
 * The contract fixtures the Rust twin (coupons-for-rust-laravel) copies byte-identical: the
 * SQLite schema of both tables, and the wire shapes of the discount math (every rounding edge
 * the money Discount takes a coupon through), usage figures, code normalisation, every error
 * message, and the stored rows and event sequence of a fixed redemption scenario. Run with
 * COUPONS_WRITE_CONTRACT=1 to rewrite them. Only the default key type on SQLite produces them.
 */

function couponsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('COUPONS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function couponsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
}

/**
 * What a call returned, or the class basename and message of what it threw.
 *
 * @return array<string, mixed>
 */
function couponsOutcome(Closure $call): array
{
    try {
        return ['ok' => $call()];
    } catch (Throwable $e) {
        return ['error' => class_basename($e), 'message' => $e->getMessage()];
    }
}

/** @return array<string, mixed>|null */
function couponsMoney(?Money $money): ?array
{
    return $money === null ? null : ['minor' => $money->minor(), 'currency' => $money->currency()->code];
}

/** @return array<string, mixed> */
function couponsRow(Coupon $coupon): array
{
    return [
        'code' => $coupon->code,
        'type' => $coupon->type->value,
        'value' => $coupon->value,
        'usage' => $coupon->usage,
        'max_usage' => $coupon->max_usage,
        'max_usage_per_redeemer' => $coupon->max_usage_per_redeemer,
        'currency' => $coupon->currency?->code,
        'minimum_spend' => $coupon->minimum_spend?->minor(),
        'max_discount' => $coupon->max_discount?->minor(),
        'activated' => $coupon->activated_at !== null,
        'expired' => $coupon->isExpired(),
        'trashed' => $coupon->trashed(),
    ];
}

beforeEach(function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite' || KeyType::fromConfig('coupons.key_type') !== KeyType::BigInt) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['coupons', 'coupon_redemptions'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    couponsContract('schema.sqlite.json', couponsContractJson($tables));
});

it('matches the discount contract fixture', function (): void {
    // [type, value, currency, max_discount minor, minimum_spend minor, price minor, price currency]
    $cases = [
        ['percentage', 1000, null, null, null, 5000, 'EUR'],
        ['percentage', 3333, null, null, null, 1001, 'EUR'],
        ['percentage', 1250, null, null, null, 999, 'EUR'],
        ['percentage', 5000, null, null, null, 1, 'EUR'],
        ['percentage', 5000, null, null, null, 3, 'EUR'],
        ['percentage', 1, null, null, null, 49, 'EUR'],
        ['percentage', 1, null, null, null, 5000, 'EUR'],
        ['percentage', 1, null, null, null, 15000, 'EUR'],
        ['percentage', 2500, null, null, null, 0, 'EUR'],
        ['percentage', 2500, null, null, null, -500, 'EUR'],
        ['percentage', 10000, null, null, null, 4321, 'EUR'],
        ['percentage', 0, null, null, null, 4321, 'EUR'],
        ['percentage', 1550, null, null, null, 333, 'JPY'],
        ['percentage', 1550, null, null, null, 12345, 'BHD'],
        ['percentage', 2500, 'EUR', 500, null, 10000, 'EUR'],
        ['percentage', 2500, 'EUR', 500, null, 1000, 'EUR'],
        ['percentage', 2500, 'EUR', 500, null, 1000, 'USD'],
        ['percentage', 1000, 'EUR', null, 2000, 1999, 'EUR'],
        ['percentage', 1000, 'EUR', null, 2000, 2000, 'EUR'],
        ['fixed', 500, 'EUR', null, null, 5000, 'EUR'],
        ['fixed', 500, 'EUR', null, null, 300, 'EUR'],
        ['fixed', 500, 'EUR', null, null, 0, 'EUR'],
        ['fixed', 500, 'EUR', null, null, 5000, 'USD'],
        ['fixed', 0, 'EUR', null, null, 5000, 'EUR'],
        ['fixed', 1500, 'EUR', 1000, null, 5000, 'EUR'],
        ['fixed', 700, 'JPY', null, 1000, 999, 'JPY'],
        ['fixed', 700, 'JPY', null, 1000, 1000, 'JPY'],
        ['free_shipping', 0, null, null, null, 5000, 'EUR'],
        ['free_shipping', 0, 'EUR', null, 3000, 2500, 'EUR'],
        ['free_shipping', 0, 'EUR', null, 3000, 2500, 'USD'],
    ];

    $rows = [];

    foreach ($cases as [$type, $value, $currency, $cap, $minimum, $priceMinor, $priceCurrency]) {
        $coupon = new Coupon([
            'code' => 'CASE',
            'type' => DiscountType::from($type),
            'value' => $value,
            'currency' => $currency,
            'max_discount' => $cap === null ? null : Money::ofMinor($cap, (string) $currency),
            'minimum_spend' => $minimum === null ? null : Money::ofMinor($minimum, (string) $currency),
        ]);
        $price = Money::ofMinor($priceMinor, $priceCurrency);

        $rows[] = [
            'coupon' => [
                'type' => $type,
                'value' => $value,
                'currency' => $currency,
                'max_discount' => $cap === null ? null : (string) $cap,
                'minimum_spend' => $minimum === null ? null : (string) $minimum,
            ],
            'price' => couponsMoney($price),
            'discount_for' => couponsOutcome(fn (): ?array => couponsMoney($coupon->discountFor($price))),
            'apply' => couponsOutcome(fn (): ?array => couponsMoney($coupon->apply($price))),
            'preview' => couponsOutcome(fn (): ?array => couponsMoney($coupon->previewDiscount($price))),
            'applies_to_currency' => $coupon->appliesToCurrency($price),
            'meets_minimum_spend' => couponsOutcome(fn (): bool => $coupon->meetsMinimumSpend($price)),
            'free_shipping' => $coupon->isFreeShipping(),
        ];
    }

    $usage = [];

    foreach ([[0, 0], [5, 0], [0, 3], [1, 3], [2, 3], [3, 3], [4, 3], [1, 8], [1, 6], [1, 7], [5, 6], [1, 32], [7, 1000], [1, 2_000_000_000], [1_999_999_999, 2_000_000_000]] as [$used, $max]) {
        $coupon = new Coupon(['code' => 'USAGE', 'type' => DiscountType::Percentage, 'value' => 1000, 'usage' => $used, 'max_usage' => $max]);

        $usage[] = [
            'usage' => $used,
            'max_usage' => $max,
            'remaining_usage' => $coupon->remainingUsage(),
            'usage_percentage' => $coupon->usagePercentage(),
            'at_maximum_usage' => $coupon->isAtMaximumUsage(),
            'used_at_least_once' => $coupon->hasBeenUsedAtLeastOnce(),
        ];
    }

    $codes = [];

    foreach (['summer', 'Summer', "  SUMMER \t", "\u{00A0}summer\u{00A0}", "\u{2003}code\u{3000}", "\u{200B}zero\u{FEFF}", "\n\r\x0B\fcode\x0C", 'ärger', 'straße', 'ﬁx', 'ǆ', 'istanbul', 'ΣΊΣΥΦΟΣ', 'σίσυφος', 'mixed-Code_2026', '   ', '', 'a b'] as $given) {
        $codes[] = ['given' => $given, 'normalized' => CodeFormat::normalize($given)];
    }

    couponsContract('discounts.json', couponsContractJson([
        'discounts' => $rows,
        'usage' => $usage,
        'codes' => $codes,
    ]));
});

it('matches the wire contract fixture', function (): void {
    // The redeemer's morph name is the PHP class basename here, the Rust model's morph name there.
    Relation::morphMap(['Customer' => Customer::class], false);

    $events = [];
    Event::listen(
        [CouponCreated::class, CouponRedeemed::class, CouponExhausted::class, CouponRedemptionFailed::class, CouponRevoked::class],
        static function (object $event) use (&$events): void {
            $events[] = match (true) {
                $event instanceof CouponCreated => ['event' => 'CouponCreated', 'code' => $event->coupon->code],
                $event instanceof CouponRedeemed => [
                    'event' => 'CouponRedeemed',
                    'code' => $event->coupon->code,
                    'usage' => $event->coupon->usage,
                    'discount' => couponsMoney($event->result->discount),
                    'total' => couponsMoney($event->result->total),
                    'redeemer' => $event->result->redeemer === null ? null : ['type' => $event->result->redeemer->getMorphClass(), 'name' => $event->result->redeemer->getAttribute('name')],
                    'free_shipping' => $event->result->freeShipping,
                ],
                $event instanceof CouponExhausted => ['event' => 'CouponExhausted', 'code' => $event->coupon->code, 'usage' => $event->coupon->usage],
                $event instanceof CouponRedemptionFailed => [
                    'event' => 'CouponRedemptionFailed',
                    'code' => $event->code,
                    'reason' => $event->reason->value,
                    'redeemer' => $event->redeemer?->getAttribute('name'),
                ],
                $event instanceof CouponRevoked => ['event' => 'CouponRevoked', 'code' => $event->coupon->code],
                default => ['event' => 'unknown'],
            };
        },
    );

    try {
        $ada = Customer::query()->create(['name' => 'Ada']);
        $lin = Customer::query()->create(['name' => 'Lin']);

        $summer = Coupons::create(CreateCouponData::percentage(25, code: ' summer ', maxDiscount: Money::ofMinor(1000, 'EUR'), maxUsage: 3));
        $summer->activate()->save();
        $summer->forceFill(['max_usage_per_redeemer' => 1])->save();

        $tenOff = Coupons::create(CreateCouponData::fixed(Money::ofMinor(1000, 'EUR'), code: 'TENOFF', minimumSpend: Money::ofMinor(5000, 'EUR')));
        $tenOff->activate()->save();

        $ship = Coupons::create(CreateCouponData::freeShipping(code: 'SHIPFREE', maxUsage: 1));
        $ship->activate()->save();

        $quiet = Coupons::createQuietly(new CreateCouponData(type: DiscountType::Percentage, value: 1250, code: 'QUIET'));

        $results = [];
        $attempts = [
            ['SUMMER', 2000, 'EUR', $ada],
            ['summer', 8000, 'EUR', $ada],
            ['summer', 8000, 'EUR', $lin],
            ['SUMMER', 8000, 'USD', null],
            ['TENOFF', 4999, 'EUR', $ada],
            ['TENOFF', 5000, 'EUR', $ada],
            ['TENOFF', 5000, 'EUR', $ada],
            ['SHIPFREE', 2500, 'EUR', $lin],
            ['SHIPFREE', 2500, 'EUR', $lin],
            ['QUIET', 1000, 'EUR', null],
            ['NOPE', 1000, 'EUR', $ada],
            ['SUMMER', 1999, 'EUR', null],
            ['SUMMER', 4000, 'EUR', null],
        ];

        foreach ($attempts as [$code, $minor, $currency, $redeemer]) {
            $results[] = [
                'code' => $code,
                'price' => couponsMoney(Money::ofMinor($minor, $currency)),
                'redeemer' => $redeemer?->getAttribute('name'),
                'check' => Coupons::check($code, Money::ofMinor($minor, $currency), $redeemer)?->value,
                'result' => couponsOutcome(function () use ($code, $minor, $currency, $redeemer): array {
                    $result = Coupons::redeem($code, Money::ofMinor($minor, $currency), $redeemer);

                    return [
                        'discount' => couponsMoney($result->discount),
                        'total' => couponsMoney($result->total),
                        'free_shipping' => $result->freeShipping,
                        'usage' => $result->coupon->usage,
                    ];
                }),
            ];
        }

        $revoked = Coupons::revoke('tenoff');
        $expiredAll = Coupons::expireAll();

        $redemptions = [];

        foreach ([$summer, $tenOff, $ship, $quiet] as $coupon) {
            foreach ($coupon->redemptions()->orderBy('id')->get() as $redemption) {
                $redemptions[] = [
                    'coupon' => $coupon->code,
                    'redeemer_type' => $redemption->redeemer_type,
                    'redeemer' => $redemption->redeemer?->getAttribute('name'),
                    'amount_discounted' => $redemption->amount_discounted->minor(),
                    'currency' => $redemption->currency,
                ];
            }
        }

        $summer->refresh();

        couponsContract('wire.json', couponsContractJson([
            'results' => $results,
            'coupons' => array_map(static fn (Coupon $coupon): array => couponsRow($coupon->refresh()), [$summer, $tenOff, $ship, $quiet]),
            'redemptions' => $redemptions,
            'reads' => [
                'usage_by_ada' => $summer->usageBy($ada),
                'remaining_for_ada' => $summer->remainingUsageFor($ada),
                'remaining_for_lin' => $summer->remainingUsageFor($lin),
                'ada_has_redeemed_summer' => $ada->hasRedeemed(' summer'),
                'lin_has_redeemed_tenoff' => $lin->hasRedeemed('TENOFF'),
                'remaining_usage' => $summer->remainingUsage(),
                'usage_percentage' => $summer->usagePercentage(),
                'revoked' => $revoked->code,
                'expired_all' => $expiredAll,
                'check_unknown' => Coupons::check('missing')?->value,
                'check_blank' => Coupons::check('  ')?->value,
                'check_revoked' => Coupons::check('TENOFF')?->value,
                'preview_mismatch' => couponsMoney(Coupons::preview($summer, Money::ofMinor(1000, 'USD'))),
            ],
            'events' => $events,
            'errors' => [
                'not_found' => CouponNotFound::forCode('MISSING')->getMessage(),
                'code_taken' => CouponCodeTaken::forCode('SUMMER')->getMessage(),
                'expired' => CouponExpired::forCode('SUMMER')->getMessage(),
                'at_max_usage' => CouponAtMaxUsage::forCode('SUMMER')->getMessage(),
                'already_redeemed' => CouponAlreadyRedeemed::forCode('SUMMER')->getMessage(),
                'currency_mismatch' => CurrencyMismatch::forCode('SUMMER', 'EUR', 'USD')->getMessage(),
                'minimum_spend_not_met' => MinimumSpendNotMet::forCode('TENOFF', Money::ofMinor(5000, 'EUR'))->getMessage(),
                'blank_code' => InvalidCouponDefinition::blankCode()->getMessage(),
                'fixed_without_currency' => InvalidCouponDefinition::fixedWithoutCurrency('TENOFF')->getMessage(),
                'percent_out_of_range' => InvalidCouponDefinition::percentOutOfRange(10001)->getMessage(),
                'negative_value' => InvalidCouponDefinition::negativeValue(-5)->getMessage(),
                'negative_max_discount' => InvalidCouponDefinition::negativeMaxDiscount('-5.00 EUR')->getMessage(),
                'invalid_charset' => InvalidCouponConfiguration::invalidCharset('must contain at least 2 symbols')->getMessage(),
                'code_space_exhausted' => InvalidCouponConfiguration::codeSpaceExhausted(10)->getMessage(),
            ],
            'reasons' => array_map(static fn (RedemptionFailureReason $reason): array => [
                'value' => $reason->value,
                'key' => $reason->translationKey(),
                'en' => trans($reason->translationKey(), ['code' => 'SUMMER']),
            ], RedemptionFailureReason::cases()),
            'types' => array_map(static fn (DiscountType $type): array => [
                'value' => $type->value,
                'label' => $type->label(),
                'description' => $type->description(),
                'requires_value' => $type->requiresValue(),
            ], DiscountType::cases()),
        ]));
    } finally {
        Relation::morphMap([], false);
    }
});
