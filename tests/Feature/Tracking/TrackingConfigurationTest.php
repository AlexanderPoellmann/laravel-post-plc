<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Configuration\TrackingConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\TrackingFixtures;
use AlexanderPoellmann\LaravelPostPlc\Tracking\ParcelTracker;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
});

const TRACKING_KEYS = ['username', 'password', 'endpoint', 'debitor_number', 'timeout', 'connect_timeout', 'max_requests_per_hour', 'cache_ttl'];

it('is not configured without a username or password, and names the missing keys', function (array $settings, string $message): void {
    Http::fake();
    $tracker = TrackingFixtures::tracker($settings);

    expect($tracker->isConfigured())->toBeFalse();
    expectInvalidConfiguration(static fn () => $tracker->find(TrackingFixtures::PARCEL), $message);
    Http::assertNothingSent();
})->with([
    'neither' => [
        ['username' => null, 'password' => null],
        'Tracking is not configured. Set post-plc.tracking.username (PLC_TRACKING_USERNAME) and post-plc.tracking.password (PLC_TRACKING_PASSWORD).',
    ],
    'no username' => [['username' => ''], 'Tracking is not configured. Set post-plc.tracking.username (PLC_TRACKING_USERNAME).'],
    'a blank password' => [['password' => '  '], 'Tracking is not configured. Set post-plc.tracking.password (PLC_TRACKING_PASSWORD).'],
]);

it('is configured with a username and a password', function (): void {
    expect(TrackingFixtures::tracker()->isConfigured())->toBeTrue()
        ->and(app(ParcelTracker::class)->isConfigured())->toBeTrue();
});

it('uses the defaults for unset and blank values', function (?string $value): void {
    foreach (TRACKING_KEYS as $key) {
        config()->set("post-plc.tracking.{$key}", $value);
    }

    expect(get_object_vars(TrackingConfiguration::fromConfig()))->toBe([
        'username' => null,
        'password' => null,
        'endpoint' => TrackingFixtures::ENDPOINT,
        'debitorNumber' => null,
        'timeout' => 10,
        'connectTimeout' => 5,
        'maxRequestsPerHour' => 50,
        'cacheTtl' => 600,
    ]);
})->with(['null' => [null], 'empty' => [''], 'blank' => ['   ']]);

it('has the same defaults in the published configuration', function (): void {
    expect(config('post-plc.tracking'))->toBe([
        'username' => null,
        'password' => null,
        'endpoint' => TrackingFixtures::ENDPOINT,
        'debitor_number' => null,
        'timeout' => 10,
        'connect_timeout' => 5,
        'max_requests_per_hour' => 50,
        'cache_ttl' => 600,
    ]);
});

it('rejects an array or object, naming the key but not the value', function (string $key, mixed $value): void {
    config()->set("post-plc.tracking.{$key}", $value);

    $exception = expectThrown(InvalidPlcConfiguration::class, static fn () => app(ParcelTracker::class));

    expect($exception->getMessage())->toStartWith("The PLC configuration value post-plc.tracking.{$key} must be ")
        ->and($exception->getMessage())->toEndWith(sprintf(', but it is of type %s.', get_debug_type($value)))
        ->and($exception->getMessage())->not->toContain('tracking-secret');
})->with(TRACKING_KEYS)->with([
    'an array' => [['tracking-secret']],
    'an object' => [(object) ['value' => 'tracking-secret']],
]);

it('rejects a number that is not a whole number or is too low', function (string $key, int $minimum, mixed $value): void {
    config()->set("post-plc.tracking.{$key}", $value === 'below' ? $minimum - 1 : $value);

    expect(fn () => TrackingConfiguration::fromConfig())->toThrow(
        InvalidPlcConfiguration::class,
        "The PLC configuration value post-plc.tracking.{$key} must be a whole number of at least {$minimum}, but its value cannot be read as such.",
    );
})->with([
    'timeout' => ['timeout', 1],
    'connect_timeout' => ['connect_timeout', 1],
    'max_requests_per_hour' => ['max_requests_per_hour', 1],
    'cache_ttl' => ['cache_ttl', 0],
])->with(['below the minimum' => ['below'], 'a word' => ['ten'], 'a fraction' => ['1.5'], 'true' => [true]]);

it('rejects an endpoint that is not an https URL with a host', function (string $endpoint, string $message): void {
    config()->set('post-plc.tracking.endpoint', $endpoint);

    $exception = expectThrown(InvalidPlcConfiguration::class, static fn () => TrackingConfiguration::fromConfig());

    expect($exception->getMessage())->toStartWith($message)
        ->and($exception->getMessage())->not->toContain('secret');
})->with([
    'no scheme' => ['secret.post.at/api', 'The PLC configuration value post-plc.tracking.endpoint (PLC_TRACKING_ENDPOINT) must be an https URL with a host, such as https://customerservices.post.at/'],
    'another scheme' => ['ftp://secret.post.at/api', 'The PLC configuration value post-plc.tracking.endpoint (PLC_TRACKING_ENDPOINT) must be an https URL with a host'],
    'plain http' => ['http://user:secret@customerservices.post.at/api', 'The PLC configuration value post-plc.tracking.endpoint must be an https URL.'],
]);

it('accepts plain http for a loopback host', function (string $endpoint): void {
    config()->set('post-plc.tracking.endpoint', $endpoint);

    expect(TrackingConfiguration::fromConfig()->endpoint)->toBe($endpoint);
})->with(['http://localhost:8080/', 'http://127.0.0.1/', 'http://[::1]/']);
