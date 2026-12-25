<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Testing;

use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\DownloadedFeedFile;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedCallbackFailed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedException;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedFetcher;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedRunResult;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use Throwable;

/**
 * A TrackingFeedFetcher for application tests. run() hands the queued files to
 * the callback in queue order, one at a time, and throws a queued exception
 * when it reaches it. It needs no configuration and opens no connection.
 *
 * Like the server, it hands each file over once: a run removes the files it
 * handed over, and a queued exception it threw, from the queue. What follows
 * a thrown exception stays queued for the next run.
 *
 * It applies none of Austrian Post's rules (interval, lock, blocked state,
 * maintenance window): queue the exception of a rule to test how the
 * application handles it.
 */
final class FakeTrackingFeedFetcher extends TrackingFeedFetcher
{
    /** @var list<TrackingFeedRunResult|Throwable> what each run returned or threw, in order */
    public array $runs = [];

    /** @var list<array{string, string}|Throwable> */
    private array $queue = [];

    /** @var list<string> */
    private array $ignored = [];

    private ?int $keyExpiresInDays = null;

    /** @param  array<string, string>  $files  file contents by remote name, queued in this order */
    public function __construct(array $files = [])
    {
        foreach ($files as $name => $contents) {
            $this->queueFile($name, $contents);
        }
    }

    /** @throws InvalidArgumentException when the name is not one of Austrian Post's file names; use ignore() for those */
    public function queueFile(string $name, string $contents): self
    {
        if (! self::matchesFileName($name)) {
            throw new InvalidArgumentException(sprintf('%s is not a tracking feed file name, such as POSTTRACK_0000000000_20261215104009_TE.xml or POSTAG_0000000000_20260302110801_TE.xml. Use ignore() for other names.', $name));
        }

        $this->queue[] = [$name, $contents];

        return $this;
    }

    /** Queue an exception, such as a TrackingFeedThrottled or a TrackingFeedDownloadFailed. */
    public function queueException(Throwable $exception): self
    {
        $this->queue[] = $exception;

        return $this;
    }

    /** Names that every run lists as ignored. */
    public function ignore(string ...$names): self
    {
        $this->ignored = array_values(array_unique([...$this->ignored, ...$names]));

        return $this;
    }

    /** The value keyExpiresInDays() returns; null by default. */
    public function keyExpiresIn(?int $days): self
    {
        $this->keyExpiresInDays = $days;

        return $this;
    }

    /** Always true, so that code that checks it runs the fetcher. */
    public function isConfigured(): bool
    {
        return true;
    }

    public function keyExpiresInDays(): ?int
    {
        return $this->keyExpiresInDays;
    }

    public function run(callable $callback): TrackingFeedRunResult
    {
        $startedAt = CarbonImmutable::now();
        $downloaded = [];

        try {
            while ($this->queue !== []) {
                $item = array_shift($this->queue);

                if ($item instanceof Throwable) {
                    throw $item;
                }

                $file = new DownloadedFeedFile($item[0], $item[1], CarbonImmutable::now());

                try {
                    $callback($file);
                } catch (Throwable $exception) {
                    throw new TrackingFeedCallbackFailed($file, $downloaded, $exception);
                }

                $downloaded[] = $file->name();
            }
        } catch (Throwable $exception) {
            $this->runs[] = $exception;

            throw $exception;
        }

        $ignored = $this->ignored;
        sort($ignored);

        return $this->runs[] = new TrackingFeedRunResult($downloaded, $ignored, $startedAt, CarbonImmutable::now());
    }

    /** Assert that run() was called, or called this many times. */
    public function assertRan(?int $times = null): void
    {
        if ($times === null) {
            Assert::assertNotEmpty($this->runs, 'The tracking feed fetcher did not run.');

            return;
        }

        Assert::assertCount($times, $this->runs, sprintf('The tracking feed fetcher ran %d times, not %d.', count($this->runs), $times));
    }

    public function assertNotRan(): void
    {
        Assert::assertSame([], $this->runs, sprintf('Expected no run of the tracking feed fetcher, %d were made.', count($this->runs)));
    }

    /** Assert that a run handed this file to the callback, even if the callback threw. */
    public function assertHandedOver(string $name): void
    {
        $names = [];

        foreach ($this->runs as $run) {
            $names = match (true) {
                $run instanceof TrackingFeedRunResult, $run instanceof TrackingFeedException => [...$names, ...$run->downloaded],
                default => $names,
            };

            if ($run instanceof TrackingFeedCallbackFailed) {
                $names[] = $run->feedFile->name();
            }
        }

        Assert::assertContains($name, $names, sprintf('%s was not handed to the callback.', $name));
    }
}
