<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Exceptions;

/** The hourly limit of tracking requests is reached. Nothing was sent to Austrian Post. */
final class TrackingRateLimitExceeded extends PostTrackingException
{
    /** @param  int  $retryAfter  the seconds until the next request is possible */
    public function __construct(public readonly int $retryAfter, int $maxRequestsPerHour)
    {
        parent::__construct(sprintf(
            'The limit of %d tracking requests per hour is reached, so nothing was sent to Austrian Post. The next request is possible in %d seconds.',
            $maxRequestsPerHour,
            $retryAfter,
        ));
    }
}
