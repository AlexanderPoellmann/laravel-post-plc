<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed;

use Carbon\CarbonImmutable;

/** What a run of the tracking feed fetcher did. */
final readonly class TrackingFeedRunResult
{
    /**
     * @param  list<string>  $downloaded  the files handed to the callback, by remote name, in order
     * @param  list<string>  $ignored  the other names in the directory, which do not match the file pattern
     */
    public function __construct(
        public array $downloaded,
        public array $ignored,
        public CarbonImmutable $startedAt,
        public CarbonImmutable $finishedAt,
    ) {}

    /** The duration of the run, in whole milliseconds. */
    public function milliseconds(): int
    {
        return (int) round($this->startedAt->diffInMilliseconds($this->finishedAt, true));
    }
}
