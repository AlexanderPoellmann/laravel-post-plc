<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport;

/** @return array<string, string> */
function storeBCredentials(): array
{
    return [
        'client_id' => '223456',
        'org_unit_id' => '754321',
        'org_unit_guid' => '00000000-0000-0000-0000-000000000002',
    ];
}

/**
 * Assert that building the configuration throws InvalidPlcConfiguration with
 * this message, and that the message does not contain the rejected value.
 */
function expectInvalidConfiguration(Closure $build, string $message, string $value): void
{
    try {
        $build();
        test()->fail('Expected an InvalidPlcConfiguration.');
    } catch (InvalidPlcConfiguration $exception) {
        expect($exception->getMessage())->toBe($message)
            ->and($exception->getMessage())->not->toContain($value);
    }
}

it('creates independent clients from named PLC profiles', function (): void {
    config()->set('post-plc.profiles.store-b', [
        ...storeBCredentials(),
        'identifier' => 'Store B',
        'sandbox' => true,
    ]);

    $base = new LaravelPostPlc(
        new PlcConfiguration('Base', '100', '101', '00000000-0000-0000-0000-000000000100', false, 'https://plc.invalid', 'https://sandbox.invalid'),
        new FakePlcTransport,
    );
    $profile = $base->forProfile('store-b');

    expect($profile)->not->toBe($base)
        ->and($profile->getClientId())->toBe('223456')
        ->and($profile->getOrgUnitGuid())->toBe('00000000-0000-0000-0000-000000000002')
        ->and($profile->getIdentifier())->toBe('Store B')
        ->and($profile->endpoint())->toBe(config('post-plc.endpoints.sandbox'))
        ->and($base->getClientId())->toBe('100');
});

it('uses the default named profile and rejects unknown profiles', function (): void {
    config()->set('post-plc.default_profile', 'warehouse');
    config()->set('post-plc.profiles.warehouse', [...storeBCredentials(), 'sandbox' => false]);

    $configuration = PlcConfiguration::fromConfig();

    expect($configuration->profile)->toBe('warehouse')
        ->and($configuration->clientId)->toBe('223456')
        ->and($configuration->sandbox)->toBeFalse()
        ->and(fn () => PlcConfiguration::fromConfig('missing'))->toThrow(
            InvalidPlcConfiguration::class,
            'PLC profile [missing] is not configured. Define it under post-plc.profiles.',
        );
});

it('rejects a profile name that contains a dot', function (bool $asDefault): void {
    // Set as a whole array: config()->set('post-plc.profiles.store.b', ...) would nest the keys.
    config()->set('post-plc.profiles', ['store.b' => storeBCredentials()]);

    if ($asDefault) {
        config()->set('post-plc.default_profile', 'store.b');
    }

    expect(fn () => PlcConfiguration::fromConfig($asDefault ? null : 'store.b'))->toThrow(
        InvalidPlcConfiguration::class,
        'PLC profile names cannot contain a dot, but [store.b] does. config() reads a dot as a nested key, so post-plc.profiles.store.b would not find the profile. Rename it, such as [store-b].',
    )->and(fn () => app(LaravelPostPlc::class)->forProfile('store.b'))->toThrow(InvalidPlcConfiguration::class);
})->with([
    'passed' => false,
    'default profile' => true,
]);

it('rejects a profile that lacks a credential, and names the credential', function (string $key, mixed $value): void {
    config()->set('post-plc.profiles.store-b', [...storeBCredentials(), $key => $value]);

    expect(fn () => PlcConfiguration::fromConfig('store-b'))->toThrow(
        InvalidPlcConfiguration::class,
        "PLC profile [store-b] does not define {$key}. A profile must define client_id, org_unit_id and org_unit_guid itself, all three non-empty: credentials are never taken from the top-level configuration.",
    );
})->with([
    'client_id null' => ['client_id', null],
    'client_id empty' => ['client_id', ''],
    'org_unit_id null' => ['org_unit_id', null],
    'org_unit_id blank' => ['org_unit_id', '  '],
    'org_unit_guid null' => ['org_unit_guid', null],
    'org_unit_guid empty' => ['org_unit_guid', ''],
]);

it('names every missing credential of a profile', function (): void {
    config()->set('post-plc.profiles.store-b', ['client_id' => '223456', 'sandbox' => true]);

    expect(fn () => PlcConfiguration::fromConfig('store-b'))->toThrow(
        InvalidPlcConfiguration::class,
        'PLC profile [store-b] does not define org_unit_id and org_unit_guid.',
    );
});

it('does not let a profile inherit the top-level credentials', function (): void {
    // The top level is fully configured (see TestCase), the profile has only its own client ID.
    config()->set('post-plc.profiles.store-b', ['client_id' => '223456']);

    expect(fn () => PlcConfiguration::fromConfig('store-b'))->toThrow(
        InvalidPlcConfiguration::class,
        'PLC profile [store-b] does not define org_unit_id and org_unit_guid.',
    );
});

it('does not let a profile inherit the legacy credentials', function (): void {
    config()->set('services.post-plc.org-unit-id', '854321');
    config()->set('services.post-plc.org-unit-guid', '00000000-0000-0000-0000-000000000004');
    config()->set('post-plc.profiles.store-b', ['client_id' => '223456']);

    expect(fn () => PlcConfiguration::fromConfig('store-b'))->toThrow(
        InvalidPlcConfiguration::class,
        'PLC profile [store-b] does not define org_unit_id and org_unit_guid.',
    );
});

it('lets a profile inherit sandbox, endpoints and identifier from the top level', function (): void {
    config()->set('post-plc.sandbox', true);
    config()->set('post-plc.identifier', 'Shop AT');
    config()->set('post-plc.endpoints.sandbox', 'https://sandbox.example.test/plc');
    config()->set('post-plc.endpoints.production', 'https://production.example.test/plc');
    config()->set('post-plc.profiles.store-b', storeBCredentials());

    $configuration = PlcConfiguration::fromConfig('store-b');

    expect($configuration->sandbox)->toBeTrue()
        ->and($configuration->identifier)->toBe('Shop AT')
        ->and($configuration->sandboxEndpoint)->toBe('https://sandbox.example.test/plc')
        ->and($configuration->productionEndpoint)->toBe('https://production.example.test/plc')
        ->and($configuration->endpoint())->toBe('https://sandbox.example.test/plc')
        ->and($configuration->clientId)->toBe('223456');
});

it('lets a profile inherit the legacy identifier and sandbox setting when the top level has none', function (): void {
    config()->set('post-plc.identifier', null);
    config()->set('post-plc.sandbox', null);
    config()->set('services.post-plc.identifier', 'ERP SYS V3.35');
    config()->set('services.post-plc.sandbox', true);
    config()->set('post-plc.profiles.store-b', storeBCredentials());

    $configuration = PlcConfiguration::fromConfig('store-b');

    expect($configuration->identifier)->toBe('ERP SYS V3.35')
        ->and($configuration->sandbox)->toBeTrue();
});

it('lets a profile inherit sandbox and endpoints from the top level when its own are blank', function (string $blank): void {
    config()->set('post-plc.sandbox', true);
    config()->set('post-plc.endpoints.sandbox', 'https://sandbox.example.test/plc');
    config()->set('post-plc.endpoints.production', 'https://production.example.test/plc');
    config()->set('post-plc.profiles.store-b', [
        ...storeBCredentials(),
        'sandbox' => $blank,
        'endpoints' => ['production' => $blank, 'sandbox' => $blank],
    ]);

    $configuration = PlcConfiguration::fromConfig('store-b');

    expect($configuration->sandbox)->toBeTrue()
        ->and($configuration->sandboxEndpoint)->toBe('https://sandbox.example.test/plc')
        ->and($configuration->productionEndpoint)->toBe('https://production.example.test/plc');
})->with(['empty' => [''], 'spaces' => ['  ']]);

it('does not treat a profile sandbox of "0" or "false" as blank', function (string $value): void {
    config()->set('post-plc.sandbox', true);
    config()->set('post-plc.profiles.store-b', [...storeBCredentials(), 'sandbox' => $value]);

    expect(PlcConfiguration::fromConfig('store-b')->sandbox)->toBeFalse();
})->with(['"0"' => ['0'], '"false"' => ['false']]);

it('reads the legacy sandbox setting when the top-level one is blank, as when it is unset', function (string $blank, ?bool $legacy, bool $expected): void {
    config()->set('post-plc.sandbox', $blank);
    config()->set('services.post-plc.sandbox', $legacy);
    config()->set('post-plc.profiles.store-b', storeBCredentials());

    expect(PlcConfiguration::fromConfig()->sandbox)->toBe($expected)
        ->and(PlcConfiguration::fromConfig('store-b')->sandbox)->toBe($expected);
})->with(['empty' => [''], 'blank' => ['  ']])->with([
    'legacy true' => [true, true],
    'legacy false' => [false, false],
    'no legacy setting' => [null, false],
]);

it('prefers the profile values for sandbox, endpoints and identifier', function (): void {
    config()->set('post-plc.sandbox', true);
    config()->set('post-plc.identifier', 'Shop AT');
    config()->set('post-plc.profiles.store-b', [
        ...storeBCredentials(),
        'identifier' => 'Store B',
        'sandbox' => false,
        'endpoints' => ['production' => 'https://store-b.example.test/plc'],
    ]);

    $configuration = PlcConfiguration::fromConfig('store-b');

    expect($configuration->identifier)->toBe('Store B')
        ->and($configuration->sandbox)->toBeFalse()
        ->and($configuration->endpoint())->toBe('https://store-b.example.test/plc');
});

it('rejects a malformed numeric ID without showing it', function (string $key, string $value): void {
    config()->set('post-plc.profiles.store-b', [...storeBCredentials(), $key => $value]);

    expectInvalidConfiguration(
        static fn () => PlcConfiguration::fromConfig('store-b'),
        "The PLC {$key} of profile [store-b] is not valid. PLC expects a whole number from 1 to 2147483647, written with digits only.",
        $value,
    );
})->with([
    'client_id with letters' => ['client_id', '12ab34'],
    'client_id 0' => ['client_id', '0'],
    'client_id -1' => ['client_id', '-1'],
    'client_id 2147483648' => ['client_id', '2147483648'],
    'client_id with spaces' => ['client_id', ' 223456'],
    'client_id decimal' => ['client_id', '2234.56'],
    'org_unit_id with letters' => ['org_unit_id', 'unit-75'],
    'org_unit_id 0' => ['org_unit_id', '0'],
    'org_unit_id -1' => ['org_unit_id', '-1'],
    'org_unit_id 2147483648' => ['org_unit_id', '2147483648'],
    'org_unit_id 99999999999' => ['org_unit_id', '99999999999'],
]);

it('rejects a malformed top-level numeric ID without showing it', function (string $key, string $value): void {
    config()->set("post-plc.{$key}", $value);

    expectInvalidConfiguration(
        static fn () => PlcConfiguration::fromConfig(),
        "The PLC {$key} of the top-level configuration is not valid. PLC expects a whole number from 1 to 2147483647, written with digits only.",
        $value,
    );
})->with([
    'client_id with letters' => ['client_id', 'abcdef'],
    'client_id 0' => ['client_id', '0'],
    'client_id -1' => ['client_id', '-1'],
    'client_id 2147483648' => ['client_id', '2147483648'],
    'org_unit_id with letters' => ['org_unit_id', 'unit-75'],
    'org_unit_id 0' => ['org_unit_id', '0'],
    'org_unit_id -1' => ['org_unit_id', '-1'],
    'org_unit_id 2147483648' => ['org_unit_id', '2147483648'],
]);

it('accepts the numeric ID limits', function (string $value): void {
    config()->set('post-plc.profiles.store-b', [...storeBCredentials(), 'client_id' => $value, 'org_unit_id' => $value]);

    expect(PlcConfiguration::fromConfig('store-b')->clientId)->toBe($value);
})->with(['1', '2147483647', '007']);

it('accepts integer credentials from the configuration', function (): void {
    config()->set('post-plc.profiles.store-b', [...storeBCredentials(), 'client_id' => 223456, 'org_unit_id' => 754321]);

    $configuration = PlcConfiguration::fromConfig('store-b');

    expect($configuration->clientId)->toBe('223456')
        ->and($configuration->orgUnitId)->toBe('754321');
});

it('rejects a GUID with the wrong shape without showing it', function (?string $profile, string $value): void {
    if ($profile === null) {
        config()->set('post-plc.org_unit_guid', $value);
    } else {
        config()->set("post-plc.profiles.{$profile}", [...storeBCredentials(), 'org_unit_guid' => $value]);
    }

    expectInvalidConfiguration(
        static fn () => PlcConfiguration::fromConfig($profile),
        sprintf(
            'The PLC org_unit_guid of %s is not valid. PLC expects a GUID such as 00000000-0000-0000-0000-000000000000 (hexadecimal digits in groups of 8, 4, 4, 4 and 12).',
            $profile === null ? 'the top-level configuration' : "profile [{$profile}]",
        ),
        $value,
    );
})->with([
    'profile, no dashes' => ['store-b', '1234567890ab1234567890ab12345678'],
    'profile, short group' => ['store-b', '1234567-90ab-cdef-1234-567890abcdef'],
    'profile, not hexadecimal' => ['store-b', 'g2345678-90ab-cdef-1234-567890abcdef'],
    'profile, braces' => ['store-b', '{12345678-90ab-cdef-1234-567890abcdef}'],
    'profile, trailing text' => ['store-b', '12345678-90ab-cdef-1234-567890abcdefx'],
    'top level, words' => [null, 'store-b-guid'],
]);

it('accepts a GUID in either case', function (string $guid): void {
    config()->set('post-plc.profiles.store-b', [...storeBCredentials(), 'org_unit_guid' => $guid]);

    expect(PlcConfiguration::fromConfig('store-b')->orgUnitGuid)->toBe($guid);
})->with(['12345678-90ab-cdef-1234-567890abcdef', '12345678-90AB-CDEF-1234-567890ABCDEF']);

it('rejects an identifier of more than 15 characters without showing it', function (?string $profile): void {
    $identifier = 'ERP SYS XXX V3.3';

    if ($profile === null) {
        config()->set('post-plc.identifier', $identifier);
    } else {
        config()->set("post-plc.profiles.{$profile}", [...storeBCredentials(), 'identifier' => $identifier]);
    }

    expect(mb_strlen($identifier))->toBe(16);
    expectInvalidConfiguration(
        static fn () => PlcConfiguration::fromConfig($profile),
        sprintf(
            'The PLC identifier of %s is longer than 15 characters. Post sends it as CustomerProduct, which allows at most 15 characters. Shorten it, such as "Shop AT", or leave it unset.',
            $profile === null ? 'the top-level configuration' : "profile [{$profile}]",
        ),
        $identifier,
    );
})->with(['profile' => 'store-b', 'top level' => null]);

it('accepts an identifier of 15 characters, counted as characters, not bytes', function (): void {
    config()->set('post-plc.identifier', 'Österreich-Shop');

    expect(PlcConfiguration::fromConfig()->identifier)->toBe('Österreich-Shop');
});

it('validates a configuration built directly', function (): void {
    expect(fn () => new PlcConfiguration(null, '12ab', '1', '00000000-0000-0000-0000-000000000001', false, PlcConfiguration::PRODUCTION_ENDPOINT, PlcConfiguration::SANDBOX_ENDPOINT, 'direct'))
        ->toThrow(InvalidPlcConfiguration::class, 'The PLC client_id of profile [direct] is not valid.');
});

it('allows an empty top level, which is not configured', function (): void {
    config()->set('post-plc.client_id', null);
    config()->set('post-plc.org_unit_id', '');
    config()->set('post-plc.org_unit_guid', null);
    config()->set('post-plc.identifier', null);

    $configuration = PlcConfiguration::fromConfig();

    expect($configuration->isConfigured())->toBeFalse()
        ->and($configuration->clientId)->toBe('')
        ->and($configuration->identifier)->toBeNull()
        ->and(app(LaravelPostPlc::class)->isConfigured())->toBeFalse()
        ->and(fn () => app(LaravelPostPlc::class)->assertConfigured())->toThrow(
            InvalidPlcConfiguration::class,
            'Austrian Post PLC credentials are incomplete. Configure client_id, org_unit_id and org_unit_guid.',
        );
});

it('has no identifier unless one is configured', function (mixed $identifier): void {
    config()->set('app.name', 'A Laravel application name');
    config()->set('post-plc.identifier', $identifier);
    config()->set('services.post-plc.identifier', null);

    expect(PlcConfiguration::fromConfig()->identifier)->toBeNull()
        ->and(app(LaravelPostPlc::class)->getIdentifier())->toBeNull();
})->with(['null' => null, 'empty' => '', 'blank' => '   ']);

it('takes the identifier from the legacy configuration when the top level has none', function (): void {
    config()->set('post-plc.identifier', null);
    config()->set('services.post-plc.identifier', 'Shop AT');

    expect(PlcConfiguration::fromConfig()->identifier)->toBe('Shop AT');
});
