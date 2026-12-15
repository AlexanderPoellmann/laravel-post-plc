<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions;

/**
 * The server's host key does not have the configured fingerprint, or it could
 * not be verified. The run disconnected before logging in.
 */
final class TrackingFeedHostKeyMismatch extends TrackingFeedException
{
    /**
     * @param  string  $expected  the configured fingerprint
     * @param  ?string  $presented  the fingerprint of the key the server presented; null when it could not be verified
     */
    public function __construct(public readonly string $expected, public readonly ?string $presented)
    {
        parent::__construct($presented === null
            ? 'The host key of the tracking feed server could not be verified, so the run disconnected without logging in.'
            : sprintf(
                'The tracking feed server presented a host key with the fingerprint %s, but %s is configured (PLC_TRACKING_FEED_HOST_KEY_FINGERPRINT), so the run disconnected without logging in.',
                $presented,
                $expected,
            ));
    }
}
