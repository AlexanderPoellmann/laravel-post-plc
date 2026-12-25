<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed;

use Carbon\CarbonImmutable;

/**
 * One TrackingEvents block of a tracking feed file: its Header and its
 * events. The header properties have the names of the XML elements.
 */
final readonly class TrackingFeedBatch
{
    /**
     * @param  list<TrackingFeedEvent>  $events  in file order
     * @param  array<string, ?string>  $extra  header elements the schema does not list, by name
     */
    public function __construct(
        /**
         * The debtor number of the sender, who receives the tracking data. Null
         * when the element is empty, as Austrian Post sends it; the file name
         * carries the debtor number.
         */
        public ?string $DebitorPayer,
        /** The customer's name according to the contract. */
        public ?string $Customer,
        /** When Austrian Post created the file. Without an offset, the time is read in post-plc.timezone. */
        public CarbonImmutable $CreationDate,
        /** The number of events in this batch; the parser checks it against the events. */
        public int $EventCount,
        /** The version of the structure; the parser reads version 2 only. */
        public string $TrackingVersion,
        public array $events,
        private array $extra = [],
    ) {}

    /**
     * Header elements that the schema does not list, by element name, with
     * their text; see TrackingFeedEvent::extra().
     *
     * @return array<string, ?string>
     */
    public function extra(): array
    {
        return $this->extra;
    }
}
