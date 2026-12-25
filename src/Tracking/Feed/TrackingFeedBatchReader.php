<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed;

use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\InvalidTrackingFeedFile;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Collects one batch while TrackingFeedParser reads it.
 *
 * @internal
 */
final class TrackingFeedBatchReader
{
    /** @var ?array{DebitorPayer: ?string, Customer: ?string, CreationDate: CarbonImmutable, EventCount: int, TrackingVersion: string, extra: array<string, ?string>} */
    private ?array $header = null;

    /** @var list<TrackingFeedEvent> */
    private array $events = [];

    /** @param  int  $number  the position of the batch in the file, from 1 */
    public function __construct(public readonly int $number) {}

    /**
     * @param  array{DebitorPayer: ?string, Customer: ?string, CreationDate: CarbonImmutable, EventCount: int, TrackingVersion: string, extra: array<string, ?string>}  $header
     *
     * @throws InvalidTrackingFeedFile when the batch has a Header already
     */
    public function header(array $header): void
    {
        if ($this->header !== null) {
            throw InvalidTrackingFeedFile::forBatch($this->number, 'it has more than one Header');
        }

        $this->header = $header;
    }

    /** @param  Closure(int): TrackingFeedEvent  $read  receives the position of the event in the batch, from 1 */
    public function event(Closure $read): void
    {
        $this->events[] = $read(count($this->events) + 1);
    }

    /** The number of events read so far. */
    public function count(): int
    {
        return count($this->events);
    }

    /** @throws InvalidTrackingFeedFile when the Header is missing, or EventCount does not match the events */
    public function finish(): TrackingFeedBatch
    {
        if ($this->header === null) {
            throw InvalidTrackingFeedFile::forBatch($this->number, 'missing Header');
        }

        if ($this->header['EventCount'] !== count($this->events)) {
            throw InvalidTrackingFeedFile::forBatch($this->number, sprintf(
                'the Header gives EventCount %d, but the batch has %d events; the file may be incomplete',
                $this->header['EventCount'],
                count($this->events),
            ));
        }

        return new TrackingFeedBatch(
            DebitorPayer: $this->header['DebitorPayer'],
            Customer: $this->header['Customer'],
            CreationDate: $this->header['CreationDate'],
            EventCount: $this->header['EventCount'],
            TrackingVersion: $this->header['TrackingVersion'],
            events: $this->events,
            extra: $this->header['extra'],
        );
    }
}
