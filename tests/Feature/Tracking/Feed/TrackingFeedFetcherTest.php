<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\FakeSftpConnection;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\TrackingFeedFixtures as Feed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\DownloadedFeedFile;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedAuthenticationRefused;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedBlocked;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedCallbackFailed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedConnectionFailed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedDependencyMissing;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedDownloadFailed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedException;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedHostKeyMismatch;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedInMaintenanceWindow;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedLocked;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedNotConfigured;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedThrottled;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\PhpseclibSftpConnection;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\SftpConnection;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedFetcher;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedParser;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedState;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Lock;

/** A Tuesday morning, outside the maintenance window. */
const FEED_NOW = '2026-03-03 10:17:00';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(FEED_NOW, 'Europe/Vienna'));
});

/**
 * A callback that records each file in the connection's call log and in $saved.
 *
 * @param  array<string, DownloadedFeedFile>  $saved
 */
function savingCallback(FakeSftpConnection $connection, array &$saved = []): Closure
{
    return static function (DownloadedFeedFile $file) use ($connection, &$saved): void {
        $connection->calls[] = 'callback '.$file->name();
        $saved[$file->name()] = $file;
    };
}

/** Run the fetcher and return what it threw. */
function expectRunFails(string $class, TrackingFeedFetcher $fetcher, ?Closure $callback = null): TrackingFeedException
{
    $exception = expectThrown($class, static fn () => $fetcher->run($callback ?? static fn (): null => null));

    expect($exception)->toBeInstanceOf(TrackingFeedException::class);

    return $exception;
}

it('downloads each file and hands it over before downloading the next, oldest first', function (): void {
    $connection = new FakeSftpConnection([
        Feed::name('20260303090000') => 'second',
        'README.txt' => 'readme',
        Feed::name('20260303080000') => 'first',
        'POSTAG_0000000000_20260303100000_TE.XML' => 'third',
        'POSTAG_0000000000_20260303100000_TE.csv' => 'csv',
        'postag_0000000000_20260303100000_te.xml' => 'lowercase',
        'POSTAG_0000000000_2026030310_TE.xml' => 'short timestamp',
    ]);
    $saved = [];

    $result = Feed::fetcher($connection)->run(savingCallback($connection, $saved));

    expect($connection->calls)->toBe([
        'loadPrivateKey',
        'connect mft.post.at:22 (30s)',
        'login feed-user',
        'list .',
        'download '.Feed::name('20260303080000'),
        'callback '.Feed::name('20260303080000'),
        'download '.Feed::name('20260303090000'),
        'callback '.Feed::name('20260303090000'),
        'download POSTAG_0000000000_20260303100000_TE.XML',
        'callback POSTAG_0000000000_20260303100000_TE.XML',
        'disconnect',
    ])->and($result->downloaded)->toBe([Feed::name('20260303080000'), Feed::name('20260303090000'), 'POSTAG_0000000000_20260303100000_TE.XML'])
        ->and($result->ignored)->toBe(['POSTAG_0000000000_20260303100000_TE.csv', 'POSTAG_0000000000_2026030310_TE.xml', 'README.txt', 'postag_0000000000_20260303100000_te.xml'])
        ->and($result->startedAt->equalTo(CarbonImmutable::now()))->toBeTrue()
        ->and($result->milliseconds())->toBe(0);

    $file = $saved[Feed::name('20260303080000')];

    expect($file->name())->toBe(Feed::name('20260303080000'))
        ->and($file->contents())->toBe('first')
        ->and($file->size())->toBe(5)
        ->and($file->downloadedAt()->equalTo(CarbonImmutable::now()))->toBeTrue();
});

it('downloads the POSTTRACK_ files of the live feed', function (): void {
    $connection = new FakeSftpConnection([Feed::LIVE_EMPTY_FILE => Feed::contents(Feed::LIVE_EMPTY_FILE)]);
    $saved = [];

    $result = Feed::fetcher($connection)->run(savingCallback($connection, $saved));

    expect($connection->calls)->toContain('download '.Feed::LIVE_EMPTY_FILE, 'callback '.Feed::LIVE_EMPTY_FILE)
        ->and($result->downloaded)->toBe([Feed::LIVE_EMPTY_FILE])
        ->and($result->ignored)->toBe([])
        ->and($saved[Feed::LIVE_EMPTY_FILE]->contents())->toBe(Feed::contents(Feed::LIVE_EMPTY_FILE))
        ->and((new TrackingFeedParser)->parse($saved[Feed::LIVE_EMPTY_FILE]->contents())->isEmpty())->toBeTrue();
});

it('orders POSTTRACK_ and POSTAG_ files together by the timestamp in the name, then by name', function (): void {
    $connection = new FakeSftpConnection([
        Feed::name('20261215104009', '0000000001', 'POSTTRACK') => 'fourth',
        Feed::name('20261215090000', '9999999999', 'POSTAG') => 'second',
        Feed::name('20261215090000', '0000000000', 'POSTTRACK') => 'third',
        Feed::name('20261214230000', '9999999999', 'POSTTRACK') => 'first',
        'posttrack_0000000000_20261215080000_te.xml' => 'lowercase',
        'POSTTRACK_0000000000_20261215080000_TE.csv' => 'csv',
    ]);

    $result = Feed::fetcher($connection)->run(savingCallback($connection));

    expect($result->downloaded)->toBe([
        'POSTTRACK_9999999999_20261214230000_TE.xml',
        'POSTAG_9999999999_20261215090000_TE.xml',
        'POSTTRACK_0000000000_20261215090000_TE.xml',
        'POSTTRACK_0000000001_20261215104009_TE.xml',
    ])->and(array_values(array_filter($connection->calls, static fn (string $call): bool => str_starts_with($call, 'download '))))->toBe([
        'download POSTTRACK_9999999999_20261214230000_TE.xml',
        'download POSTAG_9999999999_20261215090000_TE.xml',
        'download POSTTRACK_0000000000_20261215090000_TE.xml',
        'download POSTTRACK_0000000001_20261215104009_TE.xml',
    ])->and($result->ignored)->toBe(['POSTTRACK_0000000000_20261215080000_TE.csv', 'posttrack_0000000000_20261215080000_te.xml']);
});

it('lists and downloads in the configured directory, with the configured host, port and timeout', function (): void {
    $connection = new FakeSftpConnection([Feed::name() => 'contents']);

    Feed::fetcher($connection, ['host' => 'sftp.example.com', 'port' => '2222', 'timeout' => '5', 'directory' => 'outbox/'])->run(savingCallback($connection));

    expect($connection->serverCalls())->toBe(['connect sftp.example.com:2222 (5s)', 'login feed-user', 'list outbox/', 'download outbox/'.Feed::name(), 'disconnect']);
});

it('returns an empty result when there is no file', function (): void {
    $connection = new FakeSftpConnection(['README.txt' => 'readme']);
    $result = Feed::fetcher($connection)->run(static fn () => throw new LogicException('No file expected.'));

    expect($result->downloaded)->toBe([])
        ->and($result->ignored)->toBe(['README.txt'])
        ->and($connection->serverCalls())->toBe(['connect mft.post.at:22 (30s)', 'login feed-user', 'list .', 'disconnect']);
});

it('refuses a second connection attempt within a minute without connecting', function (): void {
    $connection = new FakeSftpConnection;
    $fetcher = Feed::fetcher($connection);
    $fetcher->run(static fn (): null => null);

    $this->travel(59)->seconds();
    $exception = expectRunFails(TrackingFeedThrottled::class, $fetcher);

    expect($exception->retryAfter)->toBe(1)
        ->and($exception->getMessage())->toBe('Austrian Post allows one connection attempt every 60 seconds, and the last one is too recent, so nothing was sent. The next attempt is possible in 1 second.')
        ->and(array_count_values($connection->calls)['connect mft.post.at:22 (30s)'])->toBe(1);

    $this->travel(1)->seconds();
    $fetcher->run(static fn (): null => null);

    expect(array_count_values($connection->calls)['connect mft.post.at:22 (30s)'])->toBe(2);
});

it('counts a failed connection attempt', function (): void {
    $connection = new FakeSftpConnection(connectFailure: new RuntimeException('Cannot connect to mft.post.at:22. Error 110. Connection timed out'));
    $fetcher = Feed::fetcher($connection);

    $exception = expectRunFails(TrackingFeedConnectionFailed::class, $fetcher);

    expect($exception->getMessage())->toBe('The connection to the tracking feed server failed (RuntimeException: Cannot connect to mft.post.at:22. Error 110. Connection timed out).')
        ->and($exception->getPrevious())->toBeNull()
        ->and($connection->calls)->toBe(['loadPrivateKey', 'connect mft.post.at:22 (30s)', 'disconnect']);

    $this->travel(30)->seconds();
    expect(expectRunFails(TrackingFeedThrottled::class, $fetcher)->retryAfter)->toBe(30);
});

it('allows a longer interval between connection attempts, but not a shorter one', function (): void {
    $fetcher = Feed::fetcher(new FakeSftpConnection, ['connection_interval' => '120']);
    $fetcher->run(static fn (): null => null);

    $this->travel(119)->seconds();
    expect(expectRunFails(TrackingFeedThrottled::class, $fetcher)->getMessage())->toContain('one connection attempt every 120 seconds');

    $this->travel(1)->seconds();
    expect($fetcher->run(static fn (): null => null)->downloaded)->toBe([]);

    expectInvalidConfiguration(
        static fn () => Feed::fetcher(settings: ['connection_interval' => '59']),
        'The PLC configuration value post-plc.tracking_feed.connection_interval must be a whole number of at least 60, but its value cannot be read as such.',
    );
});

it('refuses to run while another run holds the lock, without connecting', function (): void {
    $connection = new FakeSftpConnection;
    $fetcher = Feed::fetcher($connection);
    $lock = Feed::state()->lock(TrackingFeedFetcher::LOCK_SECONDS);

    expect($lock->get())->toBeTrue();

    $exception = expectRunFails(TrackingFeedLocked::class, $fetcher);

    expect($exception->getMessage())->toBe('Another run of the tracking feed is in progress, so nothing was sent.')
        ->and($connection->serverCalls())->toBe([])
        ->and(Feed::state()->lastAttemptAt())->toBeNull();

    $lock->release();

    expect($fetcher->run(static fn (): null => null)->downloaded)->toBe([]);
});

it('releases the lock after every run, also a failed one', function (FakeSftpConnection $connection, ?string $exception): void {
    $fetcher = Feed::fetcher($connection);

    if ($exception === null) {
        $fetcher->run(savingCallback($connection));
    } else {
        expectRunFails($exception, $fetcher, static fn () => throw new RuntimeException('The disk is full.'));
    }

    expect(Feed::state()->lock(TrackingFeedFetcher::LOCK_SECONDS)->get())->toBeTrue();
})->with([
    'success' => [fn () => new FakeSftpConnection([Feed::name() => 'contents']), null],
    'a failed connection' => [fn () => new FakeSftpConnection(connectFailure: new RuntimeException('timeout')), TrackingFeedConnectionFailed::class],
    'a failed callback' => [fn () => new FakeSftpConnection([Feed::name() => 'contents']), TrackingFeedCallbackFailed::class],
    'a refused key' => [fn () => new FakeSftpConnection(acceptsKey: false), TrackingFeedAuthenticationRefused::class],
]);

it('blocks every later run when Austrian Post refuses the key, until the state is cleared', function (): void {
    $connection = new FakeSftpConnection([Feed::name() => 'contents'], acceptsKey: false);
    $fetcher = Feed::fetcher($connection);

    $refused = expectRunFails(TrackingFeedAuthenticationRefused::class, $fetcher);

    expect($refused->blockRecorded)->toBeTrue()
        ->and($refused->getMessage())->toBe('Austrian Post refused the tracking feed key. No further run connects until you check the username and the key and run php artisan post-plc:tracking-feed:unblock.')
        ->and($connection->serverCalls())->toBe(['connect mft.post.at:22 (30s)', 'login feed-user', 'disconnect'])
        ->and(Feed::state()->blockedSince()?->equalTo(CarbonImmutable::now()))->toBeTrue();

    $this->travel(400)->days();
    $connection->acceptsKey = true;
    $blocked = expectRunFails(TrackingFeedBlocked::class, $fetcher);

    expect($blocked->blockedSince->equalTo(CarbonImmutable::parse(FEED_NOW, 'Europe/Vienna')))->toBeTrue()
        ->and($blocked->getMessage())->toBe('The tracking feed has been blocked since 2026-03-03T09:17:00+00:00, when Austrian Post refused the key, so nothing was sent. Check the username and the key, then run php artisan post-plc:tracking-feed:unblock.')
        ->and(array_count_values($connection->calls)['login feed-user'])->toBe(1);

    $this->artisan('post-plc:tracking-feed:unblock', ['--force' => true])->assertSuccessful();

    expect($fetcher->run(static fn (): null => null)->downloaded)->toBe([Feed::name()]);
});

it('says so when the blocked state cannot be saved', function (): void {
    $state = new class(Feed::state()) implements TrackingFeedState
    {
        public function __construct(private TrackingFeedState $state) {}

        public function lastAttemptAt(): ?CarbonImmutable
        {
            return $this->state->lastAttemptAt();
        }

        public function recordAttempt(CarbonImmutable $at): void
        {
            $this->state->recordAttempt($at);
        }

        public function blockedSince(): ?CarbonImmutable
        {
            return null;
        }

        public function block(CarbonImmutable $at): void
        {
            throw new RuntimeException('The cache store is unavailable.');
        }

        public function unblock(): void {}

        public function lock(int $seconds): Lock
        {
            return $this->state->lock($seconds);
        }
    };
    $fetcher = Feed::fetcher(new FakeSftpConnection(acceptsKey: false));
    app()->instance(TrackingFeedState::class, $state);
    app()->forgetInstance(TrackingFeedFetcher::class);

    $exception = expectRunFails(TrackingFeedAuthenticationRefused::class, app(TrackingFeedFetcher::class));

    expect($exception->blockRecorded)->toBeFalse()
        ->and($exception->getPrevious()?->getMessage())->toBe('The cache store is unavailable.')
        ->and($exception->getMessage())->toContain('the blocked state could not be saved, so the next run will try again');
});

it('does not block when the connection fails while logging in', function (): void {
    $connection = new FakeSftpConnection(loginFailure: new RuntimeException('Connection closed by server'));

    $exception = expectRunFails(TrackingFeedConnectionFailed::class, Feed::fetcher($connection));

    expect($exception->getMessage())->toBe('The connection to the tracking feed server failed while logging in (RuntimeException). The server did not refuse the key, so the run is not blocked.')
        ->and(Feed::state()->blockedSince())->toBeNull()
        ->and($connection->calls)->toContain('disconnect');
});

it('refuses to connect in the maintenance window, in Vienna time', function (string $moment, string $zone): void {
    $connection = new FakeSftpConnection;
    $fetcher = Feed::fetcher($connection);
    $this->travelTo(CarbonImmutable::parse($moment, $zone));

    $exception = expectRunFails(TrackingFeedInMaintenanceWindow::class, $fetcher);

    expect($exception->until->format('Y-m-d H:i e'))->toBe(CarbonImmutable::parse($moment, $zone)->setTimezone('Europe/Vienna')->format('Y-m-d').' 17:00 Europe/Vienna')
        ->and($connection->serverCalls())->toBe([])
        ->and(Feed::state()->lastAttemptAt())->toBeNull();
})->with([
    'at 15:00' => ['2026-03-01 15:00:00', 'Europe/Vienna'],
    'at 16:59:59' => ['2026-03-01 16:59:59', 'Europe/Vienna'],
    'in winter, by a UTC clock' => ['2026-03-01 14:30:00', 'UTC'],
    'in summer, by a UTC clock' => ['2026-07-05 13:30:00', 'UTC'],
    'on the day the clocks change' => ['2026-03-29 15:30:00', 'Europe/Vienna'],
]);

it('connects outside the maintenance window', function (string $moment): void {
    $fetcher = Feed::fetcher(new FakeSftpConnection);
    $this->travelTo(CarbonImmutable::parse($moment, 'Europe/Vienna'));

    expect($fetcher->run(static fn (): null => null)->downloaded)->toBe([]);
})->with([
    'Sunday at 14:59:59' => ['2026-03-01 14:59:59'],
    'Sunday at 17:00' => ['2026-03-01 17:00:00'],
    'Saturday at 15:30' => ['2026-02-28 15:30:00'],
]);

it('uses the configured maintenance windows', function (): void {
    $windows = [['day' => 'Monday', 'from' => '08:00', 'until' => '09:30'], ['day' => 'friday', 'from' => '22:00', 'until' => '24:00']];
    $fetcher = Feed::fetcher(new FakeSftpConnection, ['maintenance_windows' => $windows]);

    $this->travelTo(CarbonImmutable::parse('2026-03-02 09:29:00', 'Europe/Vienna'));
    expect(expectRunFails(TrackingFeedInMaintenanceWindow::class, $fetcher)->until->format('Y-m-d H:i'))->toBe('2026-03-02 09:30');

    $this->travelTo(CarbonImmutable::parse('2026-03-06 23:59:00', 'Europe/Vienna'));
    expect(expectRunFails(TrackingFeedInMaintenanceWindow::class, $fetcher)->until->format('Y-m-d H:i'))->toBe('2026-03-07 00:00');

    $this->travelTo(CarbonImmutable::parse('2026-03-01 15:30:00', 'Europe/Vienna'));
    expect($fetcher->run(static fn (): null => null)->downloaded)->toBe([]);

    $none = Feed::fetcher(new FakeSftpConnection, ['maintenance_windows' => []]);
    $this->travel(1)->hour();
    expect($none->run(static fn (): null => null)->downloaded)->toBe([]);
});

it('disconnects without logging in when the host key does not match', function (?string $presented, string $message): void {
    $connection = new FakeSftpConnection([Feed::name() => 'contents'], fingerprint: $presented);

    $exception = expectRunFails(TrackingFeedHostKeyMismatch::class, Feed::fetcher($connection));

    expect($exception->getMessage())->toBe($message)
        ->and($exception->expected)->toBe(Feed::FINGERPRINT)
        ->and($exception->presented)->toBe($presented)
        ->and($connection->serverCalls())->toBe(['connect mft.post.at:22 (30s)', 'disconnect'])
        ->and(Feed::state()->blockedSince())->toBeNull();
})->with([
    'another key' => [
        'SHA256:+wSHq5eYvvcuwhEP1yHmNdBx2pfvoRey4sx6zy1Gf68',
        'The tracking feed server presented a host key with the fingerprint SHA256:+wSHq5eYvvcuwhEP1yHmNdBx2pfvoRey4sx6zy1Gf68, but SHA256:0000000000000000000000000000000000000000000 is configured (PLC_TRACKING_FEED_HOST_KEY_FINGERPRINT), so the run disconnected without logging in.',
    ],
    'an unverified key' => [null, 'The host key of the tracking feed server could not be verified, so the run disconnected without logging in.'],
]);

it('refuses to run without a username, a private key or a host key fingerprint, without connecting', function (array $settings, string $message): void {
    $connection = new FakeSftpConnection;
    $fetcher = Feed::fetcher($connection, $settings);

    expect($fetcher->isConfigured())->toBeFalse()
        ->and(expectRunFails(TrackingFeedNotConfigured::class, $fetcher)->getMessage())->toBe($message)
        ->and($connection->calls)->toBe([]);
})->with([
    'no fingerprint' => [['host_key_fingerprint' => null], 'The tracking feed is not configured. Set post-plc.tracking_feed.host_key_fingerprint (PLC_TRACKING_FEED_HOST_KEY_FINGERPRINT).'],
    'none' => [
        ['username' => '', 'private_key' => ' ', 'host_key_fingerprint' => null],
        'The tracking feed is not configured. Set post-plc.tracking_feed.username (PLC_TRACKING_FEED_USERNAME), post-plc.tracking_feed.private_key (PLC_TRACKING_FEED_PRIVATE_KEY) and post-plc.tracking_feed.host_key_fingerprint (PLC_TRACKING_FEED_HOST_KEY_FINGERPRINT).',
    ],
]);

it('refuses to run with a key it cannot use, without a connection attempt', function (): void {
    $connection = new FakeSftpConnection(keyFailure: TrackingFeedNotConfigured::unusableKey('the passphrase is wrong'));
    $fetcher = Feed::fetcher($connection);

    expectRunFails(TrackingFeedNotConfigured::class, $fetcher);
    expectRunFails(TrackingFeedNotConfigured::class, $fetcher);

    expect($connection->serverCalls())->toBe([])
        ->and(Feed::state()->lastAttemptAt())->toBeNull();
});

it('refuses to run without phpseclib, without a connection attempt', function (): void {
    app()->bind(SftpConnection::class, static fn (): SftpConnection => new class extends PhpseclibSftpConnection
    {
        protected static function dependencyAvailable(): bool
        {
            return false;
        }
    });

    $exception = expectRunFails(TrackingFeedDependencyMissing::class, Feed::fetcher());

    expect($exception->getMessage())->toBe('The tracking feed needs phpseclib/phpseclib ^3: composer require phpseclib/phpseclib')
        ->and(Feed::state()->lastAttemptAt())->toBeNull();
});

it('stops at a failed download, after handing over the files before it', function (): void {
    $connection = new FakeSftpConnection(
        [Feed::name('20260303080000') => 'first', Feed::name('20260303090000') => 'second', Feed::name('20260303100000') => 'third'],
        downloadFailures: [Feed::name('20260303090000') => new RuntimeException('Timed out waiting for SFTP packet response')],
    );

    $exception = expectRunFails(TrackingFeedDownloadFailed::class, Feed::fetcher($connection), savingCallback($connection));

    expect($exception->remoteName)->toBe(Feed::name('20260303090000'))
        ->and($exception->downloaded)->toBe([Feed::name('20260303080000')])
        ->and($exception->getMessage())->toBe('The download of POSTAG_0000000000_20260303090000_TE.xml from the tracking feed server failed (RuntimeException), so the run stopped. Check on the server whether the file is still there.')
        ->and($exception->getPrevious())->toBeNull()
        ->and($connection->serverCalls())->toBe([
            'connect mft.post.at:22 (30s)',
            'login feed-user',
            'list .',
            'download '.Feed::name('20260303080000'),
            'download '.Feed::name('20260303090000'),
            'disconnect',
        ]);
});

it('stops when the callback throws, and hands over the file with the exception', function (): void {
    $connection = new FakeSftpConnection([Feed::name('20260303080000') => 'first', Feed::name('20260303090000') => 'Test Recipient', Feed::name('20260303100000') => 'third']);
    $failure = new RuntimeException('The disk is full.');
    $callback = static function (DownloadedFeedFile $file) use ($connection, $failure): void {
        $connection->calls[] = 'callback '.$file->name();

        if ($file->contents() === 'Test Recipient') {
            throw $failure;
        }
    };

    $exception = expectRunFails(TrackingFeedCallbackFailed::class, Feed::fetcher($connection), $callback);

    expect($exception->feedFile->name())->toBe(Feed::name('20260303090000'))
        ->and($exception->feedFile->contents())->toBe('Test Recipient')
        ->and($exception->downloaded)->toBe([Feed::name('20260303080000')])
        ->and($exception->getPrevious())->toBe($failure)
        ->and($exception->getMessage())->toBe('The callback failed for POSTAG_0000000000_20260303090000_TE.xml, so the run stopped. Austrian Post removes downloaded files: the exception\'s $feedFile holds the only copy.')
        ->and($connection->calls)->toBe([
            'loadPrivateKey',
            'connect mft.post.at:22 (30s)',
            'login feed-user',
            'list .',
            'download '.Feed::name('20260303080000'),
            'callback '.Feed::name('20260303080000'),
            'download '.Feed::name('20260303090000'),
            'callback '.Feed::name('20260303090000'),
            'disconnect',
        ])->and(array_keys($connection->files))->toBe([Feed::name('20260303100000')]);
});

it('stops when the directory cannot be listed', function (): void {
    $connection = new FakeSftpConnection(listFailure: new RuntimeException('The directory cannot be listed.'));

    $exception = expectRunFails(TrackingFeedConnectionFailed::class, Feed::fetcher($connection));

    expect($exception->getMessage())->toBe('The directory on the tracking feed server could not be listed (RuntimeException). No file was downloaded.')
        ->and($connection->serverCalls())->toBe(['connect mft.post.at:22 (30s)', 'login feed-user', 'list .', 'disconnect']);
});

it('puts no secret and no file contents into its messages', function (): void {
    $connection = new FakeSftpConnection(acceptsKey: false);
    $messages = [expectRunFails(TrackingFeedAuthenticationRefused::class, Feed::fetcher($connection))->getMessage()];
    $this->travel(1)->minute();
    $messages[] = expectRunFails(TrackingFeedBlocked::class, Feed::fetcher($connection))->getMessage();

    foreach ($messages as $message) {
        expect($message)->not->toContain(Feed::PASSPHRASE)
            ->and($message)->not->toContain(Feed::PRIVATE_KEY);
    }
});

it('offers no way to delete files on the server', function (): void {
    $methods = array_map(static fn (ReflectionMethod $method): string => $method->getName(), (new ReflectionClass(SftpConnection::class))->getMethods());

    expect($methods)->toBe(['loadPrivateKey', 'connect', 'hostKeyFingerprint', 'login', 'listFiles', 'download', 'disconnect']);
});

it('counts the days until the key expires, by the date in Vienna', function (?string $expiresAt, string $now, ?int $days): void {
    $fetcher = Feed::fetcher(settings: ['key_expires_at' => $expiresAt]);
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));

    expect($fetcher->keyExpiresInDays())->toBe($days);
})->with([
    'not set' => [null, '2026-03-03 09:00:00', null],
    'in 30 days' => ['2026-04-02', '2026-03-03 09:00:00', 30],
    'today' => ['2026-03-03', '2026-03-03 09:00:00', 0],
    'expired' => ['2026-03-01', '2026-03-03 09:00:00', -2],
    'past midnight in Vienna' => ['2026-03-04', '2026-03-03 23:30:00', 0],
    'across the clock change' => ['2026-04-01', '2026-03-03 09:00:00', 29],
]);

it('is configured with a username, a private key and a host key fingerprint', function (): void {
    expect(Feed::fetcher()->isConfigured())->toBeTrue()
        ->and(app(TrackingFeedFetcher::class))->toBeInstanceOf(TrackingFeedFetcher::class);
});

it('rejects a value of the wrong format when the fetcher is resolved', function (): void {
    expect(static fn () => Feed::fetcher(settings: ['host' => '10.0.0.1']))->toThrow(InvalidPlcConfiguration::class);
});

it('recognizes the file names of the feed', function (string $name, bool $matches): void {
    expect(TrackingFeedFetcher::matchesFileName($name))->toBe($matches);
})->with([
    ['POSTAG_0000000000_20260302110801_TE.xml', true],
    ['POSTTRACK_0000000000_20261215104009_TE.xml', true],
    ['POSTTRACK_0000000000_20261215104009_TE.XML', true],
    ['posttrack_0000000000_20261215104009_TE.xml', false],
    ['POSTTRACKS_0000000000_20261215104009_TE.xml', false],
    ['POSTTRACK__20261215104009_TE.xml', false],
    ['POSTTRACK_0000000000_20261215104009.xml', false],
    ['POST_0000000000_20261215104009_TE.xml', false],
    ['POSTAG_0000000000_20260302110801_TE.Xml', true],
    ['POSTAG_0000000000_20260302110801_TE.csv', false],
    ['POSTAG_0000000000_20260302110801_TE.xml.tmp', false],
    ['POSTAG__20251217110854_TE.xml', false],
    ['POSTAG_0000000000_202603021108_TE.xml', false],
    ['TE_0000000000_20260302110801_TE.xml', false],
    ["POSTAG_0000000000_20260302110801_TE.xml\n", false],
]);
