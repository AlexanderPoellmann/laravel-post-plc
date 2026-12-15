<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions;

/** The last connection attempt is too recent. Nothing was sent to Austrian Post. */
final class TrackingFeedThrottled extends TrackingFeedException
{
    /** @param  int  $retryAfter  the seconds until the next attempt is possible */
    public function __construct(public readonly int $retryAfter, int $interval)
    {
        parent::__construct(sprintf(
            'Austrian Post allows one connection attempt every %d seconds, and the last one is too recent, so nothing was sent. The next attempt is possible in %d seconds.',
            $interval,
            $retryAfter,
        ));
    }
}
