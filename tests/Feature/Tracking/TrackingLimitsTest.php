<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PostTrackingException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\TrackingRateLimitExceeded;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\TrackingFixtures;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->freezeSecond();
});

it('throws without sending when the hourly limit is reached, until the hour is over', function (): void {
    Http::fake(['*' => Http::response(TrackingFixtures::response())]);
    $tracker = TrackingFixtures::tracker(['max_requests_per_hour' => 2, 'cache_ttl' => 0]);

    $tracker->find(TrackingFixtures::PARCEL);
    $this->travel(600)->seconds();
    $tracker->find(TrackingFixtures::PARCEL);

    $exception = expectThrown(TrackingRateLimitExceeded::class, static fn () => $tracker->find(TrackingFixtures::PARCEL));

    expect($exception)->toBeInstanceOf(PostTrackingException::class)
        ->and($exception->retryAfter)->toBe(3000)
        ->and($exception->status)->toBeNull()
        ->and($exception->getMessage())->toBe('The limit of 2 tracking requests per hour is reached, so nothing was sent to Austrian Post. The next request is possible in 3000 seconds.');
    Http::assertSentCount(2);

    $this->travel(3001)->seconds();

    expect($tracker->find(TrackingFixtures::PARCEL))->not->toBeNull();
    Http::assertSentCount(3);
});

it('sends nothing when a parallel request takes the last slot after the check', function (): void {
    Http::fake(['*' => Http::response('', 404)]);

    // Both requests pass tooManyAttempts(), as they do when neither has been counted yet.
    $this->app->instance(RateLimiter::class, new class(Cache::store()) extends RateLimiter
    {
        public function tooManyAttempts($key, $maxAttempts): bool
        {
            return false;
        }
    });
    $tracker = TrackingFixtures::tracker(['max_requests_per_hour' => 1]);
    $tracker->find(TrackingFixtures::PARCEL);

    expect(expectThrown(TrackingRateLimitExceeded::class, static fn () => $tracker->find(TrackingFixtures::PARCEL))->retryAfter)->toBe(3600);
    Http::assertSentCount(1);
});

it('allows 50 requests per hour by default', function (): void {
    Http::fake(['*' => Http::response('', 404)]);
    $tracker = TrackingFixtures::tracker();

    foreach (range(1, 50) as $number) {
        $tracker->find("parcel-{$number}");
    }

    expect(fn () => $tracker->find('parcel-51'))->toThrow(TrackingRateLimitExceeded::class);
    Http::assertSentCount(50);
});

it('does not count cache hits, and serves them when the limit is reached', function (): void {
    Http::fake(['*' => Http::response(TrackingFixtures::response())]);
    $tracker = TrackingFixtures::tracker(['max_requests_per_hour' => 1]);

    foreach (range(1, 3) as $ignored) {
        expect($tracker->find(TrackingFixtures::PARCEL))->not->toBeNull();
    }

    expect(fn () => $tracker->find(TrackingFixtures::PARCEL, fresh: true))->toThrow(TrackingRateLimitExceeded::class)
        ->and($tracker->find(TrackingFixtures::PARCEL))->not->toBeNull();
    Http::assertSentCount(1);
});

it('counts requests that fail', function (): void {
    Http::fakeSequence()->push('', 404)->push('', 500)->pushFailedConnection();
    $tracker = TrackingFixtures::tracker(['max_requests_per_hour' => 3]);

    expect($tracker->find(TrackingFixtures::PARCEL))->toBeNull()
        ->and(expectThrown(PostTrackingException::class, static fn () => $tracker->find(TrackingFixtures::PARCEL))->status)->toBe(500)
        ->and(expectThrown(PostTrackingException::class, static fn () => $tracker->find(TrackingFixtures::PARCEL))->status)->toBeNull()
        ->and(fn () => $tracker->find(TrackingFixtures::PARCEL))->toThrow(TrackingRateLimitExceeded::class);
    Http::assertSentCount(3);
});

it('does not count lookups that are refused before sending', function (): void {
    Http::fake(['*' => Http::response(TrackingFixtures::response())]);

    expect(fn () => TrackingFixtures::tracker(['max_requests_per_hour' => 1, 'password' => null])->find(TrackingFixtures::PARCEL))
        ->toThrow(InvalidPlcConfiguration::class)
        ->and(fn () => TrackingFixtures::tracker()->find(''))->toThrow(InvalidArgumentException::class)
        ->and(TrackingFixtures::tracker()->find(TrackingFixtures::PARCEL))->not->toBeNull();
});

it('counts requests per endpoint and username', function (): void {
    Http::fake(['*' => Http::response('', 404)]);
    $settings = ['max_requests_per_hour' => 1];

    TrackingFixtures::tracker($settings)->find(TrackingFixtures::PARCEL);
    TrackingFixtures::tracker([...$settings, 'username' => 'other-user'])->find(TrackingFixtures::PARCEL);
    TrackingFixtures::tracker([...$settings, 'endpoint' => 'https://tracking.invalid/'])->find(TrackingFixtures::PARCEL);
    Http::assertSentCount(3);

    // The password and the debitor number do not open a new quota.
    expect(fn () => TrackingFixtures::tracker([...$settings, 'endpoint' => null, 'password' => 'new', 'debitor_number' => '1'])->find(TrackingFixtures::PARCEL))
        ->toThrow(TrackingRateLimitExceeded::class);
});

it('returns a cached result for cache_ttl seconds', function (): void {
    Http::fake(['*' => Http::response(TrackingFixtures::multiParcelResponse())]);
    $tracker = TrackingFixtures::tracker();

    $sent = $tracker->find(TrackingFixtures::PARCEL);
    $this->travel(599)->seconds();
    $cached = $tracker->find(TrackingFixtures::PARCEL);

    expect($cached)->not->toBe($sent)
        ->and($cached?->toArray())->toBe($sent?->toArray());
    Http::assertSentCount(1);

    $this->travel(2)->seconds();
    $tracker->find(TrackingFixtures::PARCEL);
    Http::assertSentCount(2);
});

it('skips the cache for a fresh lookup and caches its result', function (): void {
    Http::fakeSequence()
        ->push(TrackingFixtures::response(['ProductName' => 'first']))
        ->push(TrackingFixtures::response(['ProductName' => 'second']));
    $tracker = TrackingFixtures::tracker();

    expect($tracker->find(TrackingFixtures::PARCEL)?->ProductName)->toBe('first')
        ->and($tracker->find(TrackingFixtures::PARCEL, fresh: true)?->ProductName)->toBe('second')
        ->and($tracker->find(TrackingFixtures::PARCEL)?->ProductName)->toBe('second');
});

it('does not cache when cache_ttl is 0', function (int|string $ttl): void {
    Http::fake(['*' => Http::response(TrackingFixtures::response())]);
    $tracker = TrackingFixtures::tracker(['cache_ttl' => $ttl]);

    $tracker->find(TrackingFixtures::PARCEL);
    $tracker->find(TrackingFixtures::PARCEL);

    Http::assertSentCount(2);
})->with([0, '0']);

it('caches neither an unknown parcel nor a failure', function (Closure $first): void {
    Http::fakeSequence()->pushResponse($first())->push(TrackingFixtures::response());
    $tracker = TrackingFixtures::tracker();

    try {
        $tracker->find(TrackingFixtures::PARCEL);
    } catch (PostTrackingException) {
    }

    expect($tracker->find(TrackingFixtures::PARCEL))->not->toBeNull();
    Http::assertSentCount(2);
})->with([
    'unknown parcel' => [fn () => Http::response('', 404)],
    'error status' => [fn () => Http::response('', 500)],
    'unreadable response' => [fn () => Http::response('', 200)],
]);

it('caches results per parcel number, moment and account', function (): void {
    Http::fake(['*' => Http::response(TrackingFixtures::response())]);
    $since = new DateTimeImmutable('2026-12-10T08:00:00+01:00');

    $lookUpAll = static function () use ($since): void {
        TrackingFixtures::tracker()->find(TrackingFixtures::PARCEL);
        TrackingFixtures::tracker()->find(TrackingFixtures::SECOND_PARCEL);
        TrackingFixtures::tracker()->find(TrackingFixtures::PARCEL, $since);
        TrackingFixtures::tracker()->find(TrackingFixtures::PARCEL, $since->modify('+1 second'));
        TrackingFixtures::tracker(['username' => 'other-user'])->find(TrackingFixtures::PARCEL);
        TrackingFixtures::tracker(['debitor_number' => '231254'])->find(TrackingFixtures::PARCEL);
        TrackingFixtures::tracker(['debitor_number' => null, 'endpoint' => 'https://tracking.invalid/'])->find(TrackingFixtures::PARCEL);
        config()->set('post-plc.tracking.endpoint', null);
    };

    $lookUpAll();
    Http::assertSentCount(7);

    $lookUpAll();
    TrackingFixtures::tracker()->find(TrackingFixtures::PARCEL, $since->setTimezone(new DateTimeZone('UTC')));
    Http::assertSentCount(7);
});

it('uses cache keys without the parcel number or the credentials, and stores arrays', function (): void {
    Event::fake([KeyWritten::class]);
    Http::fake(['*' => Http::response(TrackingFixtures::response())]);

    TrackingFixtures::tracker()->find(TrackingFixtures::PARCEL);

    $results = [];

    Event::assertDispatched(KeyWritten::class, static function (KeyWritten $event) use (&$results): bool {
        expect($event->key)->toStartWith('laravel-post-plc:tracking:')
            ->not->toContain(TrackingFixtures::PARCEL)
            ->not->toContain(TrackingFixtures::USERNAME)
            ->not->toContain(TrackingFixtures::PASSWORD);

        if (str_starts_with($event->key, 'laravel-post-plc:tracking:result:')) {
            $results[$event->key] = [$event->value, $event->seconds];
        }

        return true;
    });

    expect($results)->toHaveCount(1);

    [$value, $seconds] = array_values($results)[0];

    expect($seconds)->toBe(600)
        ->and($value)->toBeArray()
        ->and($value['Parcels'][0]['ParcelEvents'][0]['EventTimestamp'])->toBe('2026-12-10T10:56:40+01:00')
        ->and(Cache::get(array_key_first($results)))->toBe($value);
});

it('sends a request when a cached result cannot be read', function (): void {
    Event::fake([KeyWritten::class]);
    Http::fake(['*' => Http::response(TrackingFixtures::response())]);
    $tracker = TrackingFixtures::tracker();
    $tracker->find(TrackingFixtures::PARCEL);

    $key = Event::dispatched(KeyWritten::class)
        ->map(static fn (array $arguments): string => $arguments[0]->key)
        ->first(static fn (string $key): bool => str_starts_with($key, 'laravel-post-plc:tracking:result:'));
    Cache::put($key, ['Parcels' => 'another shape'], 600);

    expect($tracker->find(TrackingFixtures::PARCEL)?->parcel(TrackingFixtures::PARCEL))->not->toBeNull();
    Http::assertSentCount(2);
});
