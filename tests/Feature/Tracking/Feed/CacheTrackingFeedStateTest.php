<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Configuration\TrackingFeedConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\FakeSftpConnection;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\TrackingFeedFixtures as Feed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\CacheTrackingFeedState;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedAuthenticationRefused;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Cache;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-03-03 10:17:00.250000', 'Europe/Vienna'));
});

it('keeps the times with microseconds, and the blocked state until it is cleared', function (): void {
    $state = Feed::state();

    expect($state)->toBeInstanceOf(CacheTrackingFeedState::class)
        ->and($state->lastAttemptAt())->toBeNull()
        ->and($state->blockedSince())->toBeNull();

    $state->recordAttempt(CarbonImmutable::now());
    $state->block(CarbonImmutable::now());
    $this->travel(5)->years();

    expect($state->lastAttemptAt()?->format('Y-m-d H:i:s.u'))->toBe('2026-03-03 09:17:00.250000')
        ->and($state->blockedSince()?->format('Y-m-d H:i:s.u'))->toBe('2026-03-03 09:17:00.250000');

    $state->unblock();

    expect($state->blockedSince())->toBeNull()
        ->and($state->lastAttemptAt())->not->toBeNull();
});

it('uses the configured cache store, with keys per account', function (): void {
    config()->set('cache.stores.feed', ['driver' => 'array']);
    Feed::fetcher(settings: ['cache_store' => 'feed']);
    Feed::state()->block(CarbonImmutable::now());
    $key = 'laravel-post-plc:tracking-feed:blocked:'.app(TrackingFeedConfiguration::class)->stateIdentity();

    expect(Cache::store('feed')->get($key))->toBe(CarbonImmutable::now()->format('U.u'))
        ->and(Cache::store()->get($key))->toBeNull();

    Feed::fetcher(settings: ['cache_store' => 'feed', 'username' => 'other-user']);

    expect(Feed::state()->blockedSince())->toBeNull();
});

it('loses the blocked state when the cache store is flushed', function (): void {
    expectThrown(TrackingFeedAuthenticationRefused::class, static fn () => Feed::fetcher(new FakeSftpConnection(acceptsKey: false))->run(static fn (): null => null));

    Cache::flush();

    expect(Feed::state()->blockedSince())->toBeNull()
        ->and(Feed::state()->lastAttemptAt())->toBeNull();
});

it('refuses a cache store without locks', function (): void {
    $store = Mockery::mock(Store::class);
    $state = new CacheTrackingFeedState(new Repository($store), 'identity');

    expect(static fn () => $state->lock(60))->toThrow(LogicException::class, 'has no locks');
});

it('fails when the state cannot be saved', function (): void {
    $store = Mockery::mock(Store::class);
    $store->shouldReceive('forever')->andReturnFalse();
    $state = new CacheTrackingFeedState(new Repository($store), 'identity');

    expect(static fn () => $state->recordAttempt(CarbonImmutable::now()))->toThrow(RuntimeException::class, 'The tracking feed state could not be saved');
});
