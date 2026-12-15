<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions;

use UnexpectedValueException;

/**
 * A tracking feed file cannot be read: it is not well-formed XML, it has a
 * DOCTYPE, its structure or a value does not match the schema, or a batch has
 * another number of events than its header says.
 *
 * The message names the batch and the event by position, never a value of the
 * file: events contain recipient names.
 */
final class InvalidTrackingFeedFile extends UnexpectedValueException
{
    /**
     * @param  ?int  $batch  the position of the TrackingEvents block, from 1; null for the whole file
     * @param  ?int  $event  the position of the Event in its batch, from 1; null for the batch or the file
     */
    public function __construct(
        string $message,
        public readonly ?int $batch = null,
        public readonly ?int $event = null,
    ) {
        parent::__construct($message);
    }

    public static function forFile(string $problem): self
    {
        return new self("The tracking feed file cannot be read: {$problem}.");
    }

    public static function forBatch(int $batch, string $problem): self
    {
        return new self("The tracking feed file cannot be read: batch {$batch}: {$problem}.", $batch);
    }

    public static function forEvent(int $batch, int $event, string $problem): self
    {
        return new self("The tracking feed file cannot be read: batch {$batch}, event {$event}: {$problem}.", $batch, $event);
    }
}
