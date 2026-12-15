<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions;

use Carbon\CarbonImmutable;

/** The run falls into Austrian Post's maintenance window. Nothing was sent to Austrian Post. */
final class TrackingFeedInMaintenanceWindow extends TrackingFeedException
{
    /** @param  CarbonImmutable  $until  the end of the window, in Vienna time */
    public function __construct(public readonly CarbonImmutable $until)
    {
        parent::__construct(sprintf(
            "Austrian Post's SFTP server is in its maintenance window until %s, so nothing was sent.",
            $until->toIso8601String(),
        ));
    }
}
