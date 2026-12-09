<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\FeatureRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\Features;

it('builds a PO box feature with the correct PLC feature code', function (): void {
    $feature = FeatureRow::postBox('00123', '42');

    expect($feature->ThirdPartyID)->toBe(Features::POBox)
        ->and($feature->Value1)->toBe('00123')
        ->and($feature->Value2)->toBe('42');
});

it('normalizes cash on delivery helper values', function (): void {
    $feature = FeatureRow::cashOnDelivery(19.9, 'eur', 'AT001', 'BIC', 'Acme GmbH', 'Order 42');

    expect($feature->ThirdPartyID)->toBe(Features::CashOnDelivery)
        ->and($feature->Value1)->toBe('19.90')
        ->and($feature->Value2)->toBe('EUR')
        ->and($feature->Value3)->toBe('AT001|BIC|Acme GmbH')
        ->and($feature->Value4)->toBe('Order 42');
});

it('carries Value5', function (): void {
    $feature = FeatureRow::make(Features::PostPay, 49.9, 'EUR', 'Muster GmbH', 'Order123456', '2025-01-31');

    expect($feature->ThirdPartyID)->toBe(Features::PostPay)
        ->and($feature->Value4)->toBe('Order123456')
        ->and($feature->Value5)->toBe('2025-01-31');
});

it('builds dangerous goods in limited quantity without a value', function (): void {
    $feature = FeatureRow::limitedQuantityDangerousGoods();

    expect($feature->ThirdPartyID)->toBe(Features::LimitedQuantityDangerousGoods)
        ->and([$feature->Value1, $feature->Value2, $feature->Value3, $feature->Value4, $feature->Value5])->toBe([null, null, null, null, null]);
});

/** @return array<string, Closure(int|float|string): FeatureRow> */
function amountFactories(): array
{
    return [
        'cashOnDelivery()' => static fn (int|float|string $amount): FeatureRow => FeatureRow::cashOnDelivery($amount, 'EUR', 'AT001', 'BIC', 'Acme GmbH', 'Order 42'),
        'cashOnDeliveryInternational()' => static fn (int|float|string $amount): FeatureRow => FeatureRow::cashOnDeliveryInternational($amount, 'EUR', 'AT001', 'BIC', 'Acme GmbH', 'Order 42'),
        'valueShipment()' => static fn (int|float|string $amount): FeatureRow => FeatureRow::valueShipment($amount, 'EUR'),
        'additionalInsurance()' => static fn (int|float|string $amount): FeatureRow => FeatureRow::additionalInsurance($amount, 'EUR'),
    ];
}

it('formats a float amount with two fraction digits and keeps an int or string as written', function (Closure $factory, int|float|string $amount, string $expected): void {
    expect($factory($amount)->Value1)->toBe($expected);
})->with(amountFactories())->with([
    '0.1 + 0.2' => [0.1 + 0.2, '0.30'],
    '199.99' => [199.99, '199.99'],
    '10.0' => [10.0, '10.00'],
    'a float rounded to cents' => [12.345678, '12.35'],
    'the int 10' => [10, '10'],
    'the string "10.5"' => ['10.5', '10.5'],
    'the string "10.555"' => ['10.555', '10.555'],
]);

it('refuses an amount that is not a finite number', function (Closure $factory, float $amount): void {
    expect(fn () => $factory($amount))->toThrow(InvalidArgumentException::class, 'A feature amount must be a finite number.');
})->with(amountFactories())->with(['NAN' => [NAN], 'INF' => [INF], '-INF' => [-INF]]);

it('formats a float amount the same whatever PHP\'s precision setting', function (Closure $factory): void {
    $precision = ini_get('precision');
    ini_set('precision', '17');

    try {
        // PHP's own conversion now gives "0.30000000000000004".
        expect((string) (0.1 + 0.2))->toBe('0.30000000000000004')
            ->and($factory(0.1 + 0.2)->Value1)->toBe('0.30');
    } finally {
        ini_set('precision', (string) $precision);
    }
})->with(amountFactories());

it('does not format amounts in make()', function (): void {
    expect(FeatureRow::make(Features::CashOnDelivery, 10.0)->Value1)->toBe('10')
        ->and(FeatureRow::make(Features::CashOnDelivery, 19.9)->Value1)->toBe('19.9');
});
