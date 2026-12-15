<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions;

use Carbon\CarbonImmutable;

/**
 * Austrian Post refused the key in an earlier run, so no run connects until
 * the blocked state is cleared with php artisan post-plc:tracking-feed:unblock.
 */
final class TrackingFeedBlocked extends TrackingFeedException
{
    public function __construct(public readonly CarbonImmutable $blockedSince)
    {
        parent::__construct(sprintf(
            'The tracking feed has been blocked since %s, when Austrian Post refused the key, so nothing was sent. Check the username and the key, then run php artisan post-plc:tracking-feed:unblock.',
            $blockedSince->toIso8601String(),
        ));
    }
}
