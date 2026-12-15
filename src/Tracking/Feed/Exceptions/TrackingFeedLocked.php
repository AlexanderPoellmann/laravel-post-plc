<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions;

/** Another run holds the lock: Austrian Post allows one connection at a time. Nothing was sent to Austrian Post. */
final class TrackingFeedLocked extends TrackingFeedException
{
    public function __construct()
    {
        parent::__construct('Another run of the tracking feed is in progress, so nothing was sent to Austrian Post.');
    }
}
