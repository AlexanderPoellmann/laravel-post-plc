<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions;

/** phpseclib, which the SFTP connection needs, is not installed. Nothing was sent to Austrian Post. */
final class TrackingFeedDependencyMissing extends TrackingFeedException
{
    public static function phpseclib(): self
    {
        return new self('The tracking feed needs phpseclib/phpseclib ^3: composer require phpseclib/phpseclib');
    }
}
