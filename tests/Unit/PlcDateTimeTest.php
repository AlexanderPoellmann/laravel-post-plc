<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Support\PlcDateTime;
use AlexanderPoellmann\LaravelPostPlc\Tests\TestCase;

uses(TestCase::class);

it('accepts every supported local string form without converting it', function (string $input, string $expected): void {
    expect(PlcDateTime::format($input))->toBe($expected)
        ->and(PlcDateTime::isValid($input))->toBeTrue();
})->with([
    'Y-m-d' => ['2026-12-09', '2026-12-09T00:00:00'],
    'Y-m-d H:i' => ['2026-12-09 13:05', '2026-12-09T13:05:00'],
    'Y-m-d H:i:s' => ['2026-12-09 13:05:42', '2026-12-09T13:05:42'],
    'Y-m-d\TH:i' => ['2026-12-09T13:05', '2026-12-09T13:05:00'],
    'Y-m-d\TH:i:s' => ['2026-12-09T13:05:42', '2026-12-09T13:05:42'],
    'Y-m-d H:i:s with fraction' => ['2026-12-09 13:05:42.5', '2026-12-09T13:05:42'],
    'Y-m-d\TH:i:s with fraction' => ['2026-12-09T13:05:42.999999', '2026-12-09T13:05:42'],
    'summer time' => ['2026-07-01T13:05:42', '2026-07-01T13:05:42'],
]);

it('converts strings with Z or an offset to Austrian local time', function (string $input, string $expected): void {
    expect(PlcDateTime::format($input))->toBe($expected);
})->with([
    'Y-m-dZ' => ['2026-12-09Z', '2026-12-09T01:00:00'],
    'Y-m-d H:iZ' => ['2026-12-09 12:05Z', '2026-12-09T13:05:00'],
    'Y-m-d\TH:i:sZ, winter' => ['2026-12-09T12:05:42Z', '2026-12-09T13:05:42'],
    'Y-m-d\TH:i:sZ, summer' => ['2026-07-01T11:05:42Z', '2026-07-01T13:05:42'],
    'Y-m-d\TH:i:s+01:00' => ['2026-12-09T13:05:42+01:00', '2026-12-09T13:05:42'],
    'Y-m-d\TH:i:s-05:00' => ['2026-12-09T07:05:42-05:00', '2026-12-09T13:05:42'],
    'Y-m-d\TH:i:s.u+05:30 with fraction' => ['2026-12-09T17:35:42.123+05:30', '2026-12-09T13:05:42'],
    'Y-m-d H:i:s-00:00' => ['2026-12-09 12:05:42-00:00', '2026-12-09T13:05:42'],
]);

it('converts DateTimeInterface values to Austrian local time', function (DateTimeInterface $input, string $expected): void {
    expect(PlcDateTime::format($input))->toBe($expected)
        ->and(PlcDateTime::isValid($input))->toBeTrue();
})->with([
    'UTC, winter' => [new DateTimeImmutable('2026-12-09 12:05:42', new DateTimeZone('UTC')), '2026-12-09T13:05:42'],
    'UTC, summer' => [new DateTimeImmutable('2026-07-01 11:05:42', new DateTimeZone('UTC')), '2026-07-01T13:05:42'],
    'Europe/Vienna' => [new DateTimeImmutable('2026-12-09 13:05:42', new DateTimeZone('Europe/Vienna')), '2026-12-09T13:05:42'],
    'America/New_York' => [new DateTime('2026-12-09 07:05:42', new DateTimeZone('America/New_York')), '2026-12-09T13:05:42'],
    'fraction dropped' => [new DateTimeImmutable('2026-12-09 12:05:42.987654', new DateTimeZone('UTC')), '2026-12-09T13:05:42'],
    'before start of summer time, 29 March' => [new DateTimeImmutable('2026-03-29 00:59:59', new DateTimeZone('UTC')), '2026-03-29T01:59:59'],
    'after start of summer time, 29 March' => [new DateTimeImmutable('2026-03-29 01:00:00', new DateTimeZone('UTC')), '2026-03-29T03:00:00'],
    'before end of summer time, 25 October' => [new DateTimeImmutable('2026-10-25 00:30:00', new DateTimeZone('UTC')), '2026-10-25T02:30:00'],
    'after end of summer time, 25 October' => [new DateTimeImmutable('2026-10-25 01:30:00', new DateTimeZone('UTC')), '2026-10-25T02:30:00'],
]);

it('does not change the DateTimeInterface value it formats', function (): void {
    $date = new DateTime('2026-12-09 12:05:42', new DateTimeZone('UTC'));

    PlcDateTime::format($date);

    expect($date->getTimezone()->getName())->toBe('UTC')
        ->and($date->format('H:i:s'))->toBe('12:05:42');
});

it('rejects invalid input and names the value', function (string $input): void {
    expect(PlcDateTime::isValid($input))->toBeFalse()
        ->and(fn () => PlcDateTime::format($input))->toThrow(InvalidArgumentException::class, "\"{$input}\"");
})->with([
    'impossible date' => ['2026-02-30'],
    'impossible date with time' => ['2026-02-30T00:00:00'],
    'impossible time' => ['2026-12-09T24:00:00'],
    'relative date' => ['tomorrow'],
    'Austrian notation' => ['09.12.2026'],
    'empty' => [''],
    'trailing newline' => ["2026-12-09\n"],
    'offset without colon' => ['2026-12-09T13:05:42+0100'],
    'impossible offset' => ['2026-12-09T13:05:42+01:99'],
    'fraction without seconds' => ['2026-12-09T13:05.5'],
]);

it('treats null as invalid', function (): void {
    expect(PlcDateTime::isValid(null))->toBeFalse();
});

it('uses the configured time zone', function (): void {
    config()->set('post-plc.timezone', 'America/New_York');

    expect(PlcDateTime::format(new DateTimeImmutable('2026-12-09 12:05:42', new DateTimeZone('UTC'))))->toBe('2026-12-09T07:05:42')
        ->and(PlcDateTime::format('2026-12-09T12:05:42Z'))->toBe('2026-12-09T07:05:42')
        ->and(PlcDateTime::format('2026-12-09T12:05:42'))->toBe('2026-12-09T12:05:42');
});

it('prefers an explicit time zone over the configured one', function (): void {
    expect(PlcDateTime::format('2026-12-09T12:05:42Z', 'UTC'))->toBe('2026-12-09T12:05:42');
});

it('rejects an unknown time zone when the formatter is used', function (string $timezone): void {
    config()->set('post-plc.timezone', $timezone);

    expect(fn () => PlcDateTime::format('2026-12-09'))->toThrow(InvalidPlcConfiguration::class, "\"{$timezone}\"");
})->with(['Europe/Atlantis', '+01:00', '']);

it('validates strings without needing a valid time zone', function (): void {
    config()->set('post-plc.timezone', 'Europe/Atlantis');

    expect(PlcDateTime::isValid('2026-12-09T13:05:42+01:00'))->toBeTrue()
        ->and(PlcDateTime::isValid('2026-02-30'))->toBeFalse();
});
