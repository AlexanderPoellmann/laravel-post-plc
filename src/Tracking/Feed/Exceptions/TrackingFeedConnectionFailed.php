<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions;

use Throwable;

/**
 * The connection failed or timed out: while connecting, while logging in, or
 * while listing the directory. The run does not retry; the next run may.
 */
final class TrackingFeedConnectionFailed extends TrackingFeedException
{
    /** @param  Throwable  $cause  named with its class and message */
    public static function connecting(Throwable $cause): self
    {
        return new self(sprintf('The connection to the tracking feed server failed (%s: %s).', $cause::class, $cause->getMessage()));
    }

    /** @param  Throwable  $cause  named with its class only */
    public static function loggingIn(Throwable $cause): self
    {
        return new self(sprintf(
            'The connection to the tracking feed server failed while logging in (%s). The server did not refuse the key, so the run is not blocked.',
            $cause::class,
        ));
    }

    /** @param  Throwable  $cause  named with its class only */
    public static function listing(Throwable $cause): self
    {
        return new self(sprintf('The directory on the tracking feed server could not be listed (%s). No file was downloaded.', $cause::class));
    }
}
