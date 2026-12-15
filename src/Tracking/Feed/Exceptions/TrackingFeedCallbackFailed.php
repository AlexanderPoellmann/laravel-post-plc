<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions;

use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\DownloadedFeedFile;
use Throwable;

/**
 * The callback threw for a downloaded file, and the run stopped. Austrian Post
 * removes a file once it is downloaded, so $feedFile is the only copy: save it.
 * The callback's exception is the previous one.
 */
final class TrackingFeedCallbackFailed extends TrackingFeedException
{
    /** @param  list<string>  $downloaded  the files handed to the callback before this one */
    public function __construct(public readonly DownloadedFeedFile $feedFile, array $downloaded, Throwable $previous)
    {
        parent::__construct(sprintf(
            'The callback failed for %s, so the run stopped. Austrian Post removes downloaded files: the exception\'s $feedFile holds the only copy.',
            $feedFile->name(),
        ), $downloaded, $previous);
    }
}
