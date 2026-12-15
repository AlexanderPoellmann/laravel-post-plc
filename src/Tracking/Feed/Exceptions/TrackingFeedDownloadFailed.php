<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions;

use Throwable;

/**
 * The download of a file failed, and the run stopped. The file may still be
 * on the server, or Austrian Post may have removed it.
 */
final class TrackingFeedDownloadFailed extends TrackingFeedException
{
    /**
     * @param  string  $remoteName  the name of the file on the server
     * @param  list<string>  $downloaded  the files handed to the callback before it
     * @param  Throwable  $cause  named with its class only
     */
    public function __construct(public readonly string $remoteName, array $downloaded, Throwable $cause)
    {
        parent::__construct(sprintf(
            'The download of %s from the tracking feed server failed (%s), so the run stopped. Check on the server whether the file is still there.',
            $remoteName,
            $cause::class,
        ), $downloaded);
    }
}
