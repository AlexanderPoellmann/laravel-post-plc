<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed;

use AlexanderPoellmann\LaravelPostPlc\Configuration\TrackingFeedConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakeTrackingFeedFetcher;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedAuthenticationRefused;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedBlocked;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedCallbackFailed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedConnectionFailed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedDependencyMissing;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedDownloadFailed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedHostKeyMismatch;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedInMaintenanceWindow;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedLocked;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedNotConfigured;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedThrottled;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Downloads the files of Austrian Post's tracking feed from its SFTP server,
 * and follows Austrian Post's rules for that server:
 *
 * - at most one connection attempt per connection_interval seconds (60);
 * - one connection at a time, under a lock;
 * - one login per run, no reconnect and no retry within a run;
 * - no run after a refused key, until the blocked state is cleared;
 * - no connection in a maintenance window;
 * - only files named POSTTRACK_<debtor>_<YYYYMMDDhhmmss>_TE.xml or
 *   POSTAG_<debtor>_<YYYYMMDDhhmmss>_TE.xml are downloaded.
 *
 * The server removes a file once it is downloaded. Each file is therefore
 * handed to the callback right after its download, and the next file is
 * downloaded only after the callback returned. Nothing on the server is
 * deleted by the fetcher.
 */
class TrackingFeedFetcher
{
    /**
     * The names of the files Austrian Post places: POSTTRACK_ (the files of the
     * live feed) or POSTAG_ (the name in Austrian Post's description), the
     * debtor number, the creation time and _TE. Only the extension may be in
     * any case.
     */
    public const string FILE_NAME_PATTERN = '/^(?:POSTTRACK|POSTAG)_\d+_(?<timestamp>\d{14})_TE\.[xX][mM][lL]$/D';

    /** The longest a run holds the lock, in case its process dies without releasing it. */
    public const int LOCK_SECONDS = 1800;

    /** @param  Closure(): SftpConnection  $connections  a new connection for each run */
    public function __construct(
        private readonly TrackingFeedConfiguration $configuration,
        private readonly TrackingFeedState $state,
        private readonly Closure $connections,
    ) {}

    /**
     * Replace the fetcher in the container with a fake that hands over the
     * queued files without any SFTP connection; see FakeTrackingFeedFetcher.
     * A fetcher that was resolved before is not replaced.
     *
     * @param  array<string, string>  $files  file contents by remote name
     */
    public static function fake(array $files = []): FakeTrackingFeedFetcher
    {
        $fake = new FakeTrackingFeedFetcher($files);

        // A binding instead of an instance: the container drops the instance of a scoped service between scopes.
        app()->bind(self::class, static fn (): FakeTrackingFeedFetcher => $fake);

        return $fake;
    }

    /** Whether a name is one of Austrian Post's tracking feed files. */
    public static function matchesFileName(string $name): bool
    {
        return preg_match(self::FILE_NAME_PATTERN, $name) === 1;
    }

    /** Whether the username, the private key and the host key fingerprint are configured. */
    public function isConfigured(): bool
    {
        return $this->configuration->isConfigured();
    }

    /**
     * The days until the key expires at Austrian Post, from today in Vienna:
     * 0 on the day it expires, negative after it. Null when
     * post-plc.tracking_feed.key_expires_at is not set.
     */
    public function keyExpiresInDays(): ?int
    {
        if ($this->configuration->keyExpiresAt === null) {
            return null;
        }

        $utc = new DateTimeZone('UTC');
        $today = new DateTimeImmutable(CarbonImmutable::now(MaintenanceWindow::TIMEZONE)->format('Y-m-d'), $utc);
        $difference = $today->diff(new DateTimeImmutable($this->configuration->keyExpiresAt, $utc));

        return $difference->invert === 1 ? -(int) $difference->days : (int) $difference->days;
    }

    /**
     * Download every new file, one at a time, and hand each to the callback.
     *
     * The callback must store the contents durably before it returns: the
     * server has removed the file by then. Parse the stored copy afterwards.
     * When the callback throws, the run stops, and TrackingFeedCallbackFailed
     * carries the file.
     *
     * The first six exceptions below are thrown before connecting: nothing is
     * sent to Austrian Post.
     *
     * @param  callable(DownloadedFeedFile): mixed  $callback
     *
     * @throws TrackingFeedNotConfigured when a setting is missing or the key cannot be used
     * @throws TrackingFeedDependencyMissing when phpseclib is not installed
     * @throws TrackingFeedBlocked after Austrian Post refused the key, until the state is cleared
     * @throws TrackingFeedInMaintenanceWindow in Austrian Post's maintenance window
     * @throws TrackingFeedLocked when another run is in progress
     * @throws TrackingFeedThrottled when the last connection attempt is too recent
     * @throws TrackingFeedConnectionFailed when the connection fails; not retried
     * @throws TrackingFeedHostKeyMismatch when the server's host key is not the configured one; no login is sent
     * @throws TrackingFeedAuthenticationRefused when Austrian Post refuses the key; the fetcher is blocked from then on
     * @throws TrackingFeedDownloadFailed when a download fails; the files before it were handed over
     * @throws TrackingFeedCallbackFailed when the callback throws; it carries the file
     */
    public function run(callable $callback): TrackingFeedRunResult
    {
        $startedAt = CarbonImmutable::now();
        $missing = $this->configuration->missing();

        if ($missing !== []) {
            throw TrackingFeedNotConfigured::missing($missing);
        }

        $connection = ($this->connections)();
        $connection->loadPrivateKey((string) $this->configuration->privateKey, $this->configuration->privateKeyPassphrase);

        $this->assertNotBlocked();
        $this->assertOutsideMaintenanceWindows($startedAt);

        $lock = $this->state->lock(self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw new TrackingFeedLocked;
        }

        try {
            // Again under the lock: a run that just finished may have been refused.
            $this->assertNotBlocked();
            $this->assertNotThrottled();
            $this->state->recordAttempt(CarbonImmutable::now());

            return $this->transfer($connection, Closure::fromCallable($callback), $startedAt);
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // The lock expires after LOCK_SECONDS; the exception of the run matters more.
            }
        }
    }

    /** @param  Closure(DownloadedFeedFile): mixed  $callback */
    private function transfer(SftpConnection $connection, Closure $callback, CarbonImmutable $startedAt): TrackingFeedRunResult
    {
        $configuration = $this->configuration;
        $downloaded = [];

        try {
            try {
                $connection->connect($configuration->host, $configuration->port, $configuration->timeout);
                $fingerprint = $connection->hostKeyFingerprint();
            } catch (Throwable $exception) {
                throw TrackingFeedConnectionFailed::connecting($exception);
            }

            $expected = (string) $configuration->hostKeyFingerprint;

            if ($fingerprint === null || ! hash_equals($expected, $fingerprint)) {
                throw new TrackingFeedHostKeyMismatch($expected, $fingerprint);
            }

            try {
                $loggedIn = $connection->login((string) $configuration->username);
            } catch (Throwable $exception) {
                throw TrackingFeedConnectionFailed::loggingIn($exception);
            }

            if (! $loggedIn) {
                $this->block();
            }

            try {
                $names = $connection->listFiles($configuration->directory);
            } catch (Throwable $exception) {
                throw TrackingFeedConnectionFailed::listing($exception);
            }

            [$files, $ignored] = $this->select($names);

            foreach ($files as $name) {
                try {
                    $contents = $connection->download($this->path($name));
                } catch (Throwable $exception) {
                    throw new TrackingFeedDownloadFailed($name, $downloaded, $exception);
                }

                $file = new DownloadedFeedFile($name, $contents, CarbonImmutable::now());
                unset($contents);

                try {
                    $callback($file);
                } catch (Throwable $exception) {
                    throw new TrackingFeedCallbackFailed($file, $downloaded, $exception);
                }

                $downloaded[] = $name;
            }
        } finally {
            $connection->disconnect();
        }

        return new TrackingFeedRunResult($downloaded, $ignored, $startedAt, CarbonImmutable::now());
    }

    /**
     * Austrian Post's files in the order they were created, and the other names.
     * The order is that of the timestamp in the name, whatever the prefix; the
     * name decides between equal timestamps.
     *
     * @param  list<string>  $names
     * @return array{list<string>, list<string>}
     */
    private function select(array $names): array
    {
        $files = [];
        $ignored = [];

        foreach ($names as $name) {
            if (preg_match(self::FILE_NAME_PATTERN, $name, $matches) === 1) {
                $files[$name] = $matches['timestamp'];
            } else {
                $ignored[] = $name;
            }
        }

        uksort($files, static fn (string $a, string $b): int => [$files[$a], $a] <=> [$files[$b], $b]);
        sort($ignored);

        return [array_keys($files), $ignored];
    }

    private function path(string $name): string
    {
        $directory = $this->configuration->directory;

        return $directory === '.' ? $name : rtrim($directory, '/').'/'.$name;
    }

    /** @throws TrackingFeedAuthenticationRefused always */
    private function block(): never
    {
        try {
            $this->state->block(CarbonImmutable::now());
        } catch (Throwable $exception) {
            throw new TrackingFeedAuthenticationRefused(false, $exception);
        }

        throw new TrackingFeedAuthenticationRefused;
    }

    /** @throws TrackingFeedBlocked */
    private function assertNotBlocked(): void
    {
        $since = $this->state->blockedSince();

        if ($since !== null) {
            throw new TrackingFeedBlocked($since);
        }
    }

    /** @throws TrackingFeedInMaintenanceWindow */
    private function assertOutsideMaintenanceWindows(CarbonImmutable $now): void
    {
        foreach ($this->configuration->maintenanceWindows as $window) {
            if ($window->contains($now)) {
                throw new TrackingFeedInMaintenanceWindow($window->endOf($now));
            }
        }
    }

    /** @throws TrackingFeedThrottled */
    private function assertNotThrottled(): void
    {
        $last = $this->state->lastAttemptAt();

        if ($last === null) {
            return;
        }

        $interval = $this->configuration->connectionInterval;
        $next = $last->addSeconds($interval);
        $now = CarbonImmutable::now();

        if ($now < $next) {
            throw new TrackingFeedThrottled(max(1, (int) ceil($now->diffInSeconds($next, true))), $interval);
        }
    }
}
