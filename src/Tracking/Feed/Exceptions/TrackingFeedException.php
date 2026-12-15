<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A run of the tracking feed fetcher was refused or failed. Each case has its
 * own subclass.
 *
 * A message never contains the private key, its passphrase or the contents of
 * a file. Failures of the SFTP connection are named in the message, without
 * the connection's exception as the previous one: its stack trace can hold
 * file data.
 */
abstract class TrackingFeedException extends RuntimeException
{
    /**
     * @param  list<string>  $downloaded  the files handed to the callback in this run before the failure, by remote name
     */
    public function __construct(string $message, public readonly array $downloaded = [], ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
