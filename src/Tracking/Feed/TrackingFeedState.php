<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Lock;

/**
 * What the tracking feed fetcher must remember between runs to follow
 * Austrian Post's rules: the last connection attempt, the blocked state and
 * the lock. The default is CacheTrackingFeedState; bind another
 * implementation for a store that a cache flush does not clear.
 *
 * Every method may throw when its store is unavailable; the fetcher then
 * refuses to connect.
 */
interface TrackingFeedState
{
    /** When the last connection attempt started; null when there was none. */
    public function lastAttemptAt(): ?CarbonImmutable;

    public function recordAttempt(CarbonImmutable $at): void;

    /** When Austrian Post refused the key; null when the fetcher is not blocked. */
    public function blockedSince(): ?CarbonImmutable;

    /** Record that Austrian Post refused the key. The state must not expire by itself. */
    public function block(CarbonImmutable $at): void;

    /** Clear the blocked state, after the cause is fixed. */
    public function unblock(): void;

    /**
     * The lock that only one run at a time holds.
     *
     * @param  int  $seconds  after which the lock expires, in case the process that holds it dies
     */
    public function lock(int $seconds): Lock;
}
