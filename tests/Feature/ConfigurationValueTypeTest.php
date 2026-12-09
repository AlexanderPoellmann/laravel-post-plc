<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Policies\ServicePolicy;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServicesResolver;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\EuCustomsRequirementResolver;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Transport\DefaultSoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Transport\SoapPlcTransport;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;

/** A value that must not appear in any message. */
const SECRET_CONFIG_VALUE = 'secret-223456';

/** @return array<string, mixed> */
function nonScalarConfigValues(): array
{
    return [
        'an array' => [[SECRET_CONFIG_VALUE]],
        'an object' => [(object) ['value' => SECRET_CONFIG_VALUE]],
    ];
}

/**
 * Builds what reads $key. A PHP warning would fail the test: the test case
 * turns it into an ErrorException, which is not an InvalidPlcConfiguration.
 *
 * @return array<string, array{string, Closure(): mixed}>
 */
function configurationReaders(): array
{
    $configuration = static fn (): PlcConfiguration => PlcConfiguration::fromConfig();
    $profile = static fn (): PlcConfiguration => PlcConfiguration::fromConfig('store-b');
    $resolver = static fn (): mixed => (new AllowedServicesResolver(
        new LaravelPostPlc(transport: new FakePlcTransport(['CarrierServiceRow' => ['ThirdPartyID' => '45']])),
        new Repository(new ArrayStore),
    ))->forCountries('DE');

    return [
        'client_id' => ['post-plc.client_id', $configuration],
        'org_unit_id' => ['post-plc.org_unit_id', $configuration],
        'org_unit_guid' => ['post-plc.org_unit_guid', $configuration],
        'identifier' => ['post-plc.identifier', $configuration],
        'sandbox' => ['post-plc.sandbox', $configuration],
        'endpoints.production' => ['post-plc.endpoints.production', $configuration],
        'endpoints.sandbox' => ['post-plc.endpoints.sandbox', $configuration],
        'legacy client-id' => ['services.post-plc.client-id', $configuration],
        'legacy sandbox' => ['services.post-plc.sandbox', $configuration],
        'profile client_id' => ['post-plc.profiles.store-b.client_id', $profile],
        'profile org_unit_id' => ['post-plc.profiles.store-b.org_unit_id', $profile],
        'profile org_unit_guid' => ['post-plc.profiles.store-b.org_unit_guid', $profile],
        'profile identifier' => ['post-plc.profiles.store-b.identifier', $profile],
        'profile sandbox' => ['post-plc.profiles.store-b.sandbox', $profile],
        'profile endpoints.production' => ['post-plc.profiles.store-b.endpoints.production', $profile],
        'profile endpoints.sandbox' => ['post-plc.profiles.store-b.endpoints.sandbox', $profile],
        'soap.wsdl' => ['post-plc.soap.wsdl', static fn (): SoapPlcTransport => SoapPlcTransport::fromConfig(app(SoapClientFactory::class))],
        'soap.timeout' => ['post-plc.soap.timeout', static fn (): SoapPlcTransport => SoapPlcTransport::fromConfig(app(SoapClientFactory::class))],
        'soap.trace' => ['post-plc.soap.trace', static fn (): SoapPlcTransport => SoapPlcTransport::fromConfig(app(SoapClientFactory::class))],
        'soap.connect_timeout' => ['post-plc.soap.connect_timeout', static fn (): DefaultSoapClientFactory => DefaultSoapClientFactory::fromConfig()],
        'capabilities.cache.enabled' => ['post-plc.capabilities.cache.enabled', $resolver],
        'capabilities.cache.ttl' => ['post-plc.capabilities.cache.ttl', $resolver],
        'policy fallback_product' => ['post-plc.capabilities.policy.fallback_product', static fn (): ServicePolicy => ServicePolicy::fromConfig()],
        'policy enabled_products item' => ['post-plc.capabilities.policy.enabled_products.0', static fn (): ServicePolicy => ServicePolicy::fromConfig()],
        'policy disabled_features item' => ['post-plc.capabilities.policy.disabled_features.45.0', static fn (): ServicePolicy => ServicePolicy::fromConfig()],
        'policy preferred_products item' => ['post-plc.capabilities.policy.preferred_products.DE', static fn (): ServicePolicy => ServicePolicy::fromConfig()],
        'customs eu_country_codes item' => ['post-plc.customs.eu_country_codes.0', static fn (): EuCustomsRequirementResolver => new EuCustomsRequirementResolver],
    ];
}

it('rejects an array or object in a configuration value, naming the key but not the value', function (string $key, Closure $read, mixed $value): void {
    config()->set('post-plc.profiles.store-b', [
        'client_id' => '223456',
        'org_unit_id' => '754321',
        'org_unit_guid' => '00000000-0000-0000-0000-000000000002',
    ]);

    if (str_starts_with($key, 'services.')) {
        // The legacy keys are read only when the top-level keys are unset.
        config()->set('post-plc.client_id', null);
        config()->set('post-plc.sandbox', null);
    }

    config()->set($key, $value);

    try {
        $read();
        test()->fail("Expected an InvalidPlcConfiguration for {$key}.");
    } catch (InvalidPlcConfiguration $exception) {
        expect($exception->getMessage())->toStartWith("The PLC configuration value {$key} must be ")
            ->and($exception->getMessage())->toEndWith(sprintf(', but it is of type %s.', get_debug_type($value)))
            ->and($exception->getMessage())->not->toContain(SECRET_CONFIG_VALUE);
    }
})->with(configurationReaders())->with(nonScalarConfigValues());

it('rejects a profile whose endpoints are not an array', function (): void {
    config()->set('post-plc.profiles.store-b', [
        'client_id' => '223456',
        'org_unit_id' => '754321',
        'org_unit_guid' => '00000000-0000-0000-0000-000000000002',
        'endpoints' => 'https://store-b.example.test/plc',
    ]);

    expect(fn () => PlcConfiguration::fromConfig('store-b'))->toThrow(
        InvalidPlcConfiguration::class,
        'The PLC configuration value post-plc.profiles.store-b.endpoints must be an array, but it is of type string.',
    );
});

/**
 * The readers of the whole-number and boolean values.
 *
 * @return array<string, array{string, string, Closure(): mixed}>
 */
function strictConfigurationReaders(): array
{
    $readers = configurationReaders();

    return [
        'sandbox' => ['post-plc.sandbox', 'true or false', $readers['sandbox'][1]],
        'legacy sandbox' => ['services.post-plc.sandbox', 'true or false', $readers['legacy sandbox'][1]],
        'profile sandbox' => ['post-plc.profiles.store-b.sandbox', 'true or false', $readers['profile sandbox'][1]],
        'soap.trace' => ['post-plc.soap.trace', 'true or false', $readers['soap.trace'][1]],
        'soap.timeout' => ['post-plc.soap.timeout', 'a whole number of at least 1', $readers['soap.timeout'][1]],
        'soap.connect_timeout' => ['post-plc.soap.connect_timeout', 'a whole number of at least 1', $readers['soap.connect_timeout'][1]],
        'capabilities.cache.enabled' => ['post-plc.capabilities.cache.enabled', 'true or false', $readers['capabilities.cache.enabled'][1]],
        'capabilities.cache.ttl' => ['post-plc.capabilities.cache.ttl', 'a whole number', $readers['capabilities.cache.ttl'][1]],
    ];
}

it('rejects a value that does not parse as its kind, naming the key and the kind but not the value', function (string $key, string $expected, Closure $read, mixed $value): void {
    config()->set('post-plc.profiles.store-b', [
        'client_id' => '223456',
        'org_unit_id' => '754321',
        'org_unit_guid' => '00000000-0000-0000-0000-000000000002',
    ]);

    if (str_starts_with($key, 'services.')) {
        config()->set('post-plc.sandbox', null);
    }

    if ($value === 'the other kind') {
        $value = $expected === 'true or false' ? 2 : true;
    }

    config()->set($key, $value);

    try {
        $read();
        test()->fail("Expected an InvalidPlcConfiguration for {$key}.");
    } catch (InvalidPlcConfiguration $exception) {
        expect($exception->getMessage())->toStartWith("The PLC configuration value {$key} must be {$expected}, but its value cannot be read as such.")
            ->and($exception->getMessage())->not->toContain('secret');
    }
})->with(strictConfigurationReaders())->with([
    'a word' => ['secret-value'],
    'a number with a unit' => ['30secret'],
    'a fraction' => [2.5],
    'a 2 where a boolean belongs, true where a number belongs' => ['the other kind'],
]);

it('reads true and false from the usual words', function (mixed $value, bool $expected): void {
    config()->set('post-plc.sandbox', $value);
    config()->set('post-plc.soap.trace', $value);

    expect(PlcConfiguration::fromConfig()->sandbox)->toBe($expected)
        ->and((fn (): bool => $this->trace)->call(SoapPlcTransport::fromConfig(app(SoapClientFactory::class))))->toBe($expected);
})->with([
    'true' => [true, true],
    '1' => [1, true],
    '"1"' => ['1', true],
    '"true"' => ['true', true],
    '"on"' => ['on', true],
    '"yes"' => ['YES', true],
    'false' => [false, false],
    '0' => [0, false],
    '"0"' => ['0', false],
    '"false"' => ['false', false],
    '"off"' => ['off', false],
    '"no"' => ['no', false],
    '" true "' => [' true ', true],
]);

it('uses the default for a blank number or boolean, as for an unset one', function (string $blank): void {
    config()->set('post-plc.soap.timeout', $blank);
    config()->set('post-plc.soap.connect_timeout', $blank);
    config()->set('post-plc.soap.trace', $blank);
    config()->set('post-plc.capabilities.cache.enabled', $blank);
    config()->set('post-plc.capabilities.cache.ttl', $blank);

    $transport = SoapPlcTransport::fromConfig(app(SoapClientFactory::class));
    $resolver = new AllowedServicesResolver(new LaravelPostPlc(transport: new FakePlcTransport), new Repository(new ArrayStore));

    expect((fn (): int => $this->timeout)->call($transport))->toBe(60)
        ->and((fn (): bool => $this->trace)->call($transport))->toBeFalse()
        ->and((fn (): int => $this->connectTimeout)->call(DefaultSoapClientFactory::fromConfig()))->toBe(10)
        ->and((fn (): bool => $this->cacheEnabled())->call($resolver))->toBeTrue()
        ->and((fn (): int => $this->cacheTtl())->call($resolver))->toBe(21600);
})->with(['empty' => [''], 'spaces' => ['   '], 'tab and newline' => ["\t\n"]]);

it('does not treat "0" and "false" as blank', function (): void {
    config()->set('post-plc.capabilities.cache.enabled', 'false');
    config()->set('post-plc.capabilities.cache.ttl', '0');

    $resolver = new AllowedServicesResolver(new LaravelPostPlc(transport: new FakePlcTransport), new Repository(new ArrayStore));

    expect((fn (): bool => $this->cacheEnabled())->call($resolver))->toBeFalse()
        ->and((fn (): int => $this->cacheTtl())->call($resolver))->toBe(0);

    config()->set('post-plc.soap.trace', '0');

    expect((fn (): bool => $this->trace)->call(SoapPlcTransport::fromConfig(app(SoapClientFactory::class))))->toBeFalse();
});

it('reads only plain whole numbers', function (mixed $value, ?int $expected): void {
    config()->set('post-plc.soap.timeout', $value);
    $read = static fn (): int => (fn (): int => $this->timeout)->call(SoapPlcTransport::fromConfig(app(SoapClientFactory::class)));

    if ($expected === null) {
        expect($read)->toThrow(InvalidPlcConfiguration::class, 'The PLC configuration value post-plc.soap.timeout must be a whole number of at least 1');
    } else {
        expect($read())->toBe($expected);
    }
})->with([
    '"60"' => ['60', 60],
    '" 60"' => [' 60', 60],
    '"60 "' => ['60 ', 60],
    '"+60"' => ['+60', 60],
    '60.0 as a float' => [60.0, 60],
    '"060"' => ['060', null],
    '"60.0"' => ['60.0', null],
    '"6e1"' => ['6e1', null],
]);

it('refuses a timeout below one second', function (string $key, Closure $read, mixed $value): void {
    config()->set($key, $value);

    expect($read)->toThrow(InvalidPlcConfiguration::class, "The PLC configuration value {$key} must be a whole number of at least 1, but its value cannot be read as such.");
})->with([
    'soap.timeout' => ['post-plc.soap.timeout', static fn (): SoapPlcTransport => SoapPlcTransport::fromConfig(app(SoapClientFactory::class))],
    'soap.connect_timeout' => ['post-plc.soap.connect_timeout', static fn (): DefaultSoapClientFactory => DefaultSoapClientFactory::fromConfig()],
])->with(['zero' => [0], 'zero as a string' => ['0'], 'negative' => [-5]]);

it('uses the default for a null value', function (): void {
    config()->set('post-plc.soap.timeout', null);
    config()->set('post-plc.soap.connect_timeout', null);
    config()->set('post-plc.soap.trace', null);
    config()->set('post-plc.capabilities.cache.ttl', null);

    $transport = SoapPlcTransport::fromConfig(app(SoapClientFactory::class));

    expect((fn (): int => $this->timeout)->call($transport))->toBe(60)
        ->and((fn (): bool => $this->trace)->call($transport))->toBeFalse()
        ->and((fn (): int => $this->connectTimeout)->call(DefaultSoapClientFactory::fromConfig()))->toBe(10);
});

it('still casts scalar configuration values as before', function (): void {
    config()->set('post-plc.client_id', 223456);
    config()->set('post-plc.sandbox', 1);
    config()->set('post-plc.soap.timeout', '30');
    config()->set('post-plc.soap.trace', 0);
    config()->set('post-plc.capabilities.policy.preferred_products', ['de' => 45]);
    config()->set('post-plc.customs.eu_country_codes', ['at', 'de']);

    $configuration = PlcConfiguration::fromConfig();
    $transport = SoapPlcTransport::fromConfig(app(SoapClientFactory::class));
    $customs = new EuCustomsRequirementResolver;

    expect($configuration->clientId)->toBe('223456')
        ->and($configuration->sandbox)->toBeTrue()
        ->and((fn (): int => $this->timeout)->call($transport))->toBe(30)
        ->and((fn (): bool => $this->trace)->call($transport))->toBeFalse()
        ->and((fn (): array => $this->preferredProducts)->call(ServicePolicy::fromConfig()))->toBe(['DE' => '45'])
        ->and((fn (): array => $this->euCountryCodes)->call($customs))->toBe(['AT', 'DE']);
});

it('rejects preferred_products that are not keyed by country, naming the key', function (array $value, string $type): void {
    config()->set('post-plc.capabilities.policy.preferred_products', $value);

    expect(fn () => ServicePolicy::fromConfig())->toThrow(
        InvalidPlcConfiguration::class,
        "The PLC configuration value post-plc.capabilities.policy.preferred_products must be a map of country code to product, but it is of type {$type}.",
    );
})->with([
    'a list' => [['10', '45'], 'list'],
    'a country and an integer key' => [['DE' => '45', 3 => '10'], 'array with integer keys'],
]);

it('rejects a default_profile that is not a string', function (mixed $value): void {
    config()->set('post-plc.default_profile', $value);

    expect(fn () => PlcConfiguration::fromConfig())->toThrow(
        InvalidPlcConfiguration::class,
        sprintf('The PLC configuration value post-plc.default_profile must be a string, but it is of type %s.', get_debug_type($value)),
    );
})->with([
    'an array' => [['store-b']],
    'an integer' => [1],
    'a boolean' => [true],
]);

it('reads the top-level settings when default_profile is null or empty', function (?string $value): void {
    config()->set('post-plc.default_profile', $value);
    config()->set('post-plc.client_id', '223456');

    expect(PlcConfiguration::fromConfig()->clientId)->toBe('223456');
})->with(['null' => [null], 'empty' => ['']]);
