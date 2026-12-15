<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use LogicException;
use RuntimeException;

/**
 * The state of the tracking feed in a cache store: post-plc.tracking_feed.cache_store,
 * or the default store. The keys are per host, port and username.
 *
 * The blocked state is stored without expiry, but a cache flush (php artisan
 * cache:clear) removes it, and with it the time of the last attempt. Use a
 * store that is not flushed, or bind another TrackingFeedState.
 */
final readonly class CacheTrackingFeedState implements TrackingFeedState
{
    private const string KEY_PREFIX = 'laravel-post-plc:tracking-feed:';

    /** @param  string  $identity  identifies the account; see TrackingFeedConfiguration::stateIdentity() */
    public function __construct(
        private Repository $cache,
        private string $identity,
    ) {}

    public function lastAttemptAt(): ?CarbonImmutable
    {
        return $this->read('last-attempt');
    }

    public function recordAttempt(CarbonImmutable $at): void
    {
        $this->write('last-attempt', $at);
    }

    public function blockedSince(): ?CarbonImmutable
    {
        return $this->read('blocked');
    }

    public function block(CarbonImmutable $at): void
    {
        $this->write('blocked', $at);
    }

    public function unblock(): void
    {
        $this->cache->forget($this->key('blocked'));
    }

    /** @throws LogicException when the cache store has no locks */
    public function lock(int $seconds): Lock
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new LogicException(sprintf('The cache store of the tracking feed (%s) has no locks. Set post-plc.tracking_feed.cache_store to a store with locks, such as redis, database or file.', $store::class));
        }

        return $store->lock($this->key('lock'), $seconds);
    }

    private function read(string $name): ?CarbonImmutable
    {
        $value = $this->cache->get($this->key($name));
        $at = is_string($value) ? CarbonImmutable::createFromFormat('U.u', $value) : null;

        return $at instanceof CarbonImmutable ? $at : null;
    }

    private function write(string $name, CarbonImmutable $at): void
    {
        // forever(): the blocked state must not expire, and the throttle reads the time itself.
        if (! $this->cache->forever($this->key($name), $at->format('U.u'))) {
            throw new RuntimeException(sprintf('The tracking feed state could not be saved in the cache store %s.', $this->cache->getStore()::class));
        }
    }

    private function key(string $name): string
    {
        return self::KEY_PREFIX.$name.':'.$this->identity;
    }
}
