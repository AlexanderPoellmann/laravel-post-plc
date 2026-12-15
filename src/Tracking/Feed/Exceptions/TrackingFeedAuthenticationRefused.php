<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions;

use Throwable;

/**
 * Austrian Post refused the key. The fetcher records the blocked state, so no
 * later run connects until someone runs php artisan post-plc:tracking-feed:unblock.
 */
final class TrackingFeedAuthenticationRefused extends TrackingFeedException
{
    /**
     * @param  bool  $blockRecorded  false when the blocked state could not be saved; $previous is the reason
     */
    public function __construct(public readonly bool $blockRecorded = true, ?Throwable $previous = null)
    {
        parent::__construct(
            $blockRecorded
                ? 'Austrian Post refused the tracking feed key. No further run connects until you check the username and the key and run php artisan post-plc:tracking-feed:unblock.'
                : 'Austrian Post refused the tracking feed key, and the blocked state could not be saved, so the next run will try again. Stop the schedule before then: five failed logins lock the account at Austrian Post.',
            previous: $previous,
        );
    }
}
