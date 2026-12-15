<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions;

/** A setting the run needs is missing, or the private key cannot be used. Nothing was sent to Austrian Post. */
final class TrackingFeedNotConfigured extends TrackingFeedException
{
    /** @param  non-empty-list<string>  $keys  the missing keys under post-plc.tracking_feed */
    public static function missing(array $keys): self
    {
        $keys = array_map(
            static fn (string $key): string => sprintf('post-plc.tracking_feed.%s (PLC_TRACKING_FEED_%s)', $key, strtoupper($key)),
            $keys,
        );
        $last = array_pop($keys);

        return new self(sprintf('The tracking feed is not configured. Set %s.', $keys === [] ? $last : implode(', ', $keys).' and '.$last));
    }

    /** @param  string  $reason  why, without the key or the passphrase */
    public static function unusableKey(string $reason): self
    {
        return new self("The private key of the tracking feed (PLC_TRACKING_FEED_PRIVATE_KEY) cannot be used: {$reason}. Nothing was sent to Austrian Post.");
    }
}
