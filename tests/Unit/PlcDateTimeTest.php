<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Support\PlcDateTime;

it('accepts every supported local string form without converting it', function (string $input, string $expected): void {
    expect(PlcDateTime::format($input))->toBe($expected)
        ->and(PlcDateTime::isValid($input))->toBeTrue();
})->with([
    'Y-m-d' => ['2025-01-31', '2025-01-31T00:00:00'],
    'Y-m-d H:i' => ['2025-01-31 13:05', '2025-01-31T13:05:00'],
    'Y-m-d H:i:s' => ['2025-01-31 13:05:42', '2025-01-31T13:05:42'],
    'Y-m-d\TH:i' => ['2025-01-31T13:05', '2025-01-31T13:05:00'],
    'Y-m-d\TH:i:s' => ['2025-01-31T13:05:42', '2025-01-31T13:05:42'],
    'Y-m-d H:i:s with fraction' => ['2025-01-31 13:05:42.5', '2025-01-31T13:05:42'],
    'Y-m-d\TH:i:s with fraction' => ['2025-01-31T13:05:42.999999', '2025-01-31T13:05:42'],
    'summer time' => ['2026-07-01T13:05:42', '2026-07-01T13:05:42'],
]);

it('converts strings with Z or an offset to Austrian local time', function (string $input, string $expected): void {
    expect(PlcDateTime::format($input))->toBe($expected);
})->with([
    'Y-m-dZ' => ['2025-01-31Z', '2025-01-31T01:00:00'],
    'Y-m-d H:iZ' => ['2025-01-31 12:05Z', '2025-01-31T13:05:00'],
    'Y-m-d\TH:i:sZ, winter' => ['2025-01-31T12:05:42Z', '2025-01-31T13:05:42'],
    'Y-m-d\TH:i:sZ, summer' => ['2026-07-01T11:05:42Z', '2026-07-01T13:05:42'],
    'Y-m-d\TH:i:s+01:00' => ['2025-01-31T13:05:42+01:00', '2025-01-31T13:05:42'],
    'Y-m-d\TH:i:s-05:00' => ['2025-01-31T07:05:42-05:00', '2025-01-31T13:05:42'],
    'Y-m-d\TH:i:s.u+05:30 with fraction' => ['2025-01-31T17:35:42.123+05:30', '2025-01-31T13:05:42'],
    'Y-m-d H:i:s-00:00' => ['2025-01-31 12:05:42-00:00', '2025-01-31T13:05:42'],
]);

it('converts DateTimeInterface values to Austrian local time', function (DateTimeInterface $input, string $expected): void {
    expect(PlcDateTime::format($input))->toBe($expected)
        ->and(PlcDateTime::isValid($input))->toBeTrue();
})->with([
    'UTC, winter' => [new DateTimeImmutable('2025-01-31 12:05:42', new DateTimeZone('UTC')), '2025-01-31T13:05:42'],
    'UTC, summer' => [new DateTimeImmutable('2026-07-01 11:05:42', new DateTimeZone('UTC')), '2026-07-01T13:05:42'],
    'Europe/Vienna' => [new DateTimeImmutable('2025-01-31 13:05:42', new DateTimeZone('Europe/Vienna')), '2025-01-31T13:05:42'],
    'America/New_York' => [new DateTime('2025-01-31 07:05:42', new DateTimeZone('America/New_York')), '2025-01-31T13:05:42'],
    'fraction dropped' => [new DateTimeImmutable('2025-01-31 12:05:42.987654', new DateTimeZone('UTC')), '2025-01-31T13:05:42'],
    'before start of summer time, 29 March' => [new DateTimeImmutable('2026-03-29 00:59:59', new DateTimeZone('UTC')), '2026-03-29T01:59:59'],
    'after start of summer time, 29 March' => [new DateTimeImmutable('2026-03-29 01:00:00', new DateTimeZone('UTC')), '2026-03-29T03:00:00'],
    'before end of summer time, 25 October' => [new DateTimeImmutable('2026-10-25 00:30:00', new DateTimeZone('UTC')), '2026-10-25T02:30:00'],
    'after end of summer time, 25 October' => [new DateTimeImmutable('2026-10-25 01:30:00', new DateTimeZone('UTC')), '2026-10-25T02:30:00'],
]);

it('does not change the DateTimeInterface value it formats', function (): void {
    $date = new DateTime('2025-01-31 12:05:42', new DateTimeZone('UTC'));

    PlcDateTime::format($date);

    expect($date->getTimezone()->getName())->toBe('UTC')
        ->and($date->format('H:i:s'))->toBe('12:05:42');
});

it('rejects invalid input and names the value', function (string $input): void {
    expect(PlcDateTime::isValid($input))->toBeFalse()
        ->and(fn () => PlcDateTime::format($input))->toThrow(InvalidArgumentException::class, "[{$input}]");
})->with([
    'impossible date' => ['2025-02-30'],
    'impossible date with time' => ['2025-02-30T00:00:00'],
    'impossible time' => ['2025-01-31T24:00:00'],
    'relative date' => ['tomorrow'],
    'Austrian notation' => ['31.01.2025'],
    'empty' => [''],
    'trailing newline' => ["2025-01-31\n"],
    'offset without colon' => ['2025-01-31T13:05:42+0100'],
    'impossible offset' => ['2025-01-31T13:05:42+01:99'],
    'fraction without seconds' => ['2025-01-31T13:05.5'],
]);

it('treats null as invalid', function (): void {
    expect(PlcDateTime::isValid(null))->toBeFalse();
});

it('uses the configured time zone', function (): void {
    config()->set('post-plc.timezone', 'America/New_York');

    expect(PlcDateTime::format(new DateTimeImmutable('2025-01-31 12:05:42', new DateTimeZone('UTC'))))->toBe('2025-01-31T07:05:42')
        ->and(PlcDateTime::format('2025-01-31T12:05:42Z'))->toBe('2025-01-31T07:05:42')
        ->and(PlcDateTime::format('2025-01-31T12:05:42'))->toBe('2025-01-31T12:05:42');
});

it('prefers an explicit time zone over the configured one', function (): void {
    expect(PlcDateTime::format('2025-01-31T12:05:42Z', 'UTC'))->toBe('2025-01-31T12:05:42');
});

it('rejects an unknown time zone when the formatter is used', function (string $timezone): void {
    config()->set('post-plc.timezone', $timezone);

    expect(fn () => PlcDateTime::format('2025-01-31'))->toThrow(InvalidPlcConfiguration::class, "[{$timezone}]");
})->with(['Europe/Atlantis', '+01:00']);

it('uses Europe/Vienna when the configured time zone is unset or blank', function (?string $timezone): void {
    config()->set('post-plc.timezone', $timezone);

    expect(PlcDateTime::format('2025-01-31T12:05:42Z'))->toBe('2025-01-31T13:05:42')
        ->and(PlcDateTime::format('2025-07-31T12:05:42Z'))->toBe('2025-07-31T14:05:42');
})->with(['null' => [null], 'empty' => [''], 'blank' => ['   ']]);

it('validates strings without needing a valid time zone', function (): void {
    config()->set('post-plc.timezone', 'Europe/Atlantis');

    expect(PlcDateTime::isValid('2025-01-31T13:05:42+01:00'))->toBeTrue()
        ->and(PlcDateTime::isValid('2025-02-30'))->toBeFalse();
});

it('recognizes the PLC wire format only for a valid local date and time', function (?string $value, bool $expected): void {
    expect(PlcDateTime::isWireFormat($value))->toBe($expected);
})->with([
    'wire format' => ['2025-01-31T13:00:00', true],
    'midnight' => ['2025-01-31T00:00:00', true],
    'null' => [null, false],
    'date only' => ['2025-01-31', false],
    'space-separated' => ['2025-01-31 13:00:00', false],
    'with an offset' => ['2025-01-31T13:00:00+01:00', false],
    'with fractions' => ['2025-01-31T13:00:00.5', false],
    'impossible date' => ['2025-02-30T13:00:00', false],
]);

it('reads a date as local time, or with the offset it has', function (string $input, string $expected, string $timezone): void {
    $date = PlcDateTime::read($input);

    expect($date->format('Y-m-d\TH:i:s.uP'))->toBe($expected)
        ->and($date->getTimezone()->getName())->toBe($timezone);
})->with([
    'no offset, winter' => ['2026-12-10T10:56:40', '2026-12-10T10:56:40.000000+01:00', 'Europe/Vienna'],
    'no offset, summer' => ['2026-07-01T10:56:40', '2026-07-01T10:56:40.000000+02:00', 'Europe/Vienna'],
    'date only' => ['2026-12-14', '2026-12-14T00:00:00.000000+01:00', 'Europe/Vienna'],
    'seven fraction digits' => ['2026-12-10T10:56:40.1234567', '2026-12-10T10:56:40.123456+01:00', 'Europe/Vienna'],
    'the local offset' => ['2026-12-10T10:56:40.5+01:00', '2026-12-10T10:56:40.500000+01:00', 'Europe/Vienna'],
    'another offset' => ['2026-12-10T10:56:40-05:00', '2026-12-10T10:56:40.000000-05:00', '-05:00'],
    'Z' => ['2026-12-10T10:56:40Z', '2026-12-10T10:56:40.000000+00:00', '+00:00'],
]);

it('rejects a value it cannot read as a date, without showing it', function (): void {
    $exception = expectThrown(InvalidArgumentException::class, static fn () => PlcDateTime::read('10.12.2026'));

    expect($exception->getMessage())->toBe('The value is not a date in a supported format.');
});
