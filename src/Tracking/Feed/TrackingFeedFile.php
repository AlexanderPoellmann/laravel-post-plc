<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed;

/** A parsed tracking feed file: its TrackingEvents blocks in file order. */
final readonly class TrackingFeedFile
{
    /** @param  non-empty-list<TrackingFeedBatch>  $batches */
    public function __construct(
        public array $batches,
    ) {}

    /**
     * The events of all batches, in file order.
     *
     * @return list<TrackingFeedEvent>
     */
    public function events(): array
    {
        return array_merge(...array_map(static fn (TrackingFeedBatch $batch): array => $batch->events, $this->batches));
    }

    /** Whether the file has no events: Austrian Post sends a file with only a header when nothing happened. */
    public function isEmpty(): bool
    {
        foreach ($this->batches as $batch) {
            if ($batch->events !== []) {
                return false;
            }
        }

        return true;
    }
}
