<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Exceptions\PostTrackingException;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakeParcelTracker;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\TrackingFixtures;
use AlexanderPoellmann\LaravelPostPlc\Tracking\ParcelTracker;
use AlexanderPoellmann\LaravelPostPlc\Tracking\ShipmentTracking;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\AssertionFailedError;

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('replaces the tracker in the container, also in later scopes', function (): void {
    $tracker = app(ParcelTracker::class);

    $fake = ParcelTracker::fake();

    expect(app(ParcelTracker::class))->toBe($fake)
        ->and($fake)->toBeInstanceOf(FakeParcelTracker::class)
        ->and($tracker)->not->toBe($fake);

    app()->forgetScopedInstances();

    expect(app(ParcelTracker::class))->toBe($fake);
});

it('needs no credentials and counts as configured', function (): void {
    expect(app(ParcelTracker::class)->isConfigured())->toBeFalse();

    ParcelTracker::fake();

    expect(app(ParcelTracker::class)->isConfigured())->toBeTrue()
        ->and(app(ParcelTracker::class)->find(TrackingFixtures::PARCEL))->toBeNull();
});

it('returns the configured response for every lookup', function (Closure $response): void {
    ParcelTracker::fake($response());
    $tracker = app(ParcelTracker::class);

    expect($tracker->find(TrackingFixtures::PARCEL))->toBeInstanceOf(ShipmentTracking::class)
        ->and($tracker->find(TrackingFixtures::PARCEL)?->parcel(TrackingFixtures::PARCEL)?->IdentCode)->toBe(TrackingFixtures::PARCEL);
})->with([
    'the JSON response as an array' => [fn (): array => TrackingFixtures::response()],
    'a minimal array' => [fn (): array => ['Parcels' => [['IdentCode' => TrackingFixtures::PARCEL]]]],
    'an array with an event that has only a timestamp' => [fn (): array => ['Parcels' => [['IdentCode' => TrackingFixtures::PARCEL, 'ParcelEvents' => [['EventTimestamp' => '2026-12-11T19:56:04']]]]]],
    'a ShipmentTracking' => [fn (): ShipmentTracking => ShipmentTracking::from(TrackingFixtures::response())],
    'a callable' => [fn (): Closure => static fn (string $parcelNumber): array => ['Parcels' => [['IdentCode' => $parcelNumber]]]],
]);

it('passes the arguments to a callable, which can throw', function (): void {
    $since = new DateTimeImmutable('2026-12-10');
    $received = [];
    ParcelTracker::fake(static function (string $parcelNumber, ?DateTimeInterface $since, bool $fresh) use (&$received): never {
        $received = [$parcelNumber, $since, $fresh];

        throw new PostTrackingException('Unavailable', 503);
    });

    expect(fn () => app(ParcelTracker::class)->find(TrackingFixtures::PARCEL, $since, true))->toThrow(PostTrackingException::class, 'Unavailable')
        ->and($received)->toBe([TrackingFixtures::PARCEL, $since, true]);
});

it('records lookups and asserts them', function (): void {
    $since = new DateTimeImmutable('2026-12-10');
    $fake = ParcelTracker::fake();
    $fake->assertNothingLookedUp();

    expect(fn () => $fake->assertLookedUp())->toThrow(AssertionFailedError::class, 'No parcel was looked up.');

    app(ParcelTracker::class)->find(' '.TrackingFixtures::PARCEL, $since, fresh: true);

    $fake->assertLookedUp();
    $fake->assertLookedUp(TrackingFixtures::PARCEL);

    expect($fake->lookups)->toBe([['parcelNumber' => TrackingFixtures::PARCEL, 'since' => $since, 'fresh' => true]])
        ->and(fn () => $fake->assertLookedUp(TrackingFixtures::SECOND_PARCEL))->toThrow(AssertionFailedError::class, 'Parcel '.TrackingFixtures::SECOND_PARCEL.' was not looked up.')
        ->and(fn () => $fake->assertNothingLookedUp())->toThrow(AssertionFailedError::class, 'Expected no parcel lookups, 1 were made.');
});

it('rejects a blank parcel number like the real tracker', function (): void {
    ParcelTracker::fake();

    expect(fn () => app(ParcelTracker::class)->find(' '))->toThrow(InvalidArgumentException::class);
});
