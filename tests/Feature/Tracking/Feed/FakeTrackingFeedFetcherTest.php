<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Testing\FakeTrackingFeedFetcher;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\TrackingFeedFixtures as Feed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\DownloadedFeedFile;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedCallbackFailed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedDownloadFailed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedThrottled;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\SftpConnection;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedFetcher;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedParser;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\AssertionFailedError;

beforeEach(function (): void {
    // A connection would throw: the fake must not build one.
    app()->bind(SftpConnection::class, static fn () => throw new LogicException('The fake opened a connection.'));
});

it('replaces the fetcher in the container and hands over the queued files once, in queue order', function (): void {
    $fake = TrackingFeedFetcher::fake([Feed::name('20260303090000') => 'second', Feed::name('20260303080000') => 'first']);
    $received = [];

    $result = app(TrackingFeedFetcher::class)->run(static function (DownloadedFeedFile $file) use (&$received): void {
        $received[$file->name()] = $file->contents();
    });

    expect(app(TrackingFeedFetcher::class))->toBe($fake)
        ->and($received)->toBe([Feed::name('20260303090000') => 'second', Feed::name('20260303080000') => 'first'])
        ->and($result->downloaded)->toBe([Feed::name('20260303090000'), Feed::name('20260303080000')])
        ->and($fake->run(static fn () => throw new LogicException('No file expected.'))->downloaded)->toBe([]);

    $fake->assertRan(2);
    $fake->assertHandedOver(Feed::name('20260303080000'));
});

it('needs no configuration and applies none of the rules', function (): void {
    config()->set('post-plc.tracking_feed.username', null);
    $fake = TrackingFeedFetcher::fake();
    $this->travelTo(CarbonImmutable::parse('2026-03-01 15:30:00', 'Europe/Vienna'));

    expect($fake->isConfigured())->toBeTrue()
        ->and($fake->run(static fn (): null => null)->downloaded)->toBe([])
        ->and($fake->run(static fn (): null => null)->downloaded)->toBe([]);
});

it('throws a queued exception when it reaches it, and keeps what follows for the next run', function (): void {
    $throttled = new TrackingFeedThrottled(30, 60);
    $fake = TrackingFeedFetcher::fake()
        ->queueException($throttled)
        ->queueFile(Feed::name('20260303080000'), 'first')
        ->queueException(new TrackingFeedDownloadFailed(Feed::name('20260303090000'), [Feed::name('20260303080000')], new RuntimeException('Timed out')))
        ->queueFile(Feed::name('20260303090000'), 'second');
    $received = [];
    $callback = static function (DownloadedFeedFile $file) use (&$received): void {
        $received[] = $file->name();
    };

    expect(expectThrown(TrackingFeedThrottled::class, static fn () => $fake->run($callback)))->toBe($throttled)
        ->and(expectThrown(TrackingFeedDownloadFailed::class, static fn () => $fake->run($callback))->remoteName)->toBe(Feed::name('20260303090000'))
        ->and($fake->run($callback)->downloaded)->toBe([Feed::name('20260303090000')])
        ->and($received)->toBe([Feed::name('20260303080000'), Feed::name('20260303090000')]);

    $fake->assertRan(3);
    $fake->assertHandedOver(Feed::name('20260303080000'));
});

it('wraps an exception of the callback as the fetcher does, with the file', function (): void {
    $fake = TrackingFeedFetcher::fake([Feed::name() => Feed::contents()]);
    $failure = new RuntimeException('The disk is full.');

    $exception = expectThrown(TrackingFeedCallbackFailed::class, static fn () => $fake->run(static fn () => throw $failure));

    expect($exception->feedFile->contents())->toBe(Feed::contents())
        ->and($exception->getPrevious())->toBe($failure)
        ->and($exception->downloaded)->toBe([])
        ->and((new TrackingFeedParser)->parse($exception->feedFile->contents())->events())->toHaveCount(3);

    $fake->assertHandedOver(Feed::name());
});

it('lists ignored names and reports the configured key expiry', function (): void {
    $fake = TrackingFeedFetcher::fake()->ignore('README.txt', 'POSTAG_0000000000_20260303080000_TE.csv', 'README.txt')->keyExpiresIn(14);

    expect($fake->run(static fn (): null => null)->ignored)->toBe(['POSTAG_0000000000_20260303080000_TE.csv', 'README.txt'])
        ->and($fake->keyExpiresInDays())->toBe(14)
        ->and((new FakeTrackingFeedFetcher)->keyExpiresInDays())->toBeNull();
});

it('queues files with either prefix', function (): void {
    $fake = TrackingFeedFetcher::fake([Feed::LIVE_EMPTY_FILE => Feed::contents(Feed::LIVE_EMPTY_FILE)])->queueFile(Feed::name(), 'contents');

    expect($fake->run(static fn (): null => null)->downloaded)->toBe([Feed::LIVE_EMPTY_FILE, Feed::name()]);
});

it('refuses to queue a name that is not a feed file', function (): void {
    expect(static fn () => TrackingFeedFetcher::fake(['README.txt' => 'readme']))
        ->toThrow(InvalidArgumentException::class, 'README.txt is not a tracking feed file name, such as POSTTRACK_0000000000_20261215104009_TE.xml or POSTAG_0000000000_20260302110801_TE.xml. Use ignore() for other names.');
});

it('fails its assertions when the runs do not match', function (): void {
    $fake = TrackingFeedFetcher::fake();

    expect(static fn () => $fake->assertRan())->toThrow(AssertionFailedError::class, 'The tracking feed fetcher did not run.');
    $fake->assertNotRan();

    $fake->run(static fn (): null => null);

    expect(static fn () => $fake->assertNotRan())->toThrow(AssertionFailedError::class, 'Expected no run of the tracking feed fetcher, 1 were made.')
        ->and(static fn () => $fake->assertRan(2))->toThrow(AssertionFailedError::class, 'The tracking feed fetcher ran 1 times, not 2.')
        ->and(static fn () => $fake->assertHandedOver(Feed::name()))->toThrow(AssertionFailedError::class, Feed::name().' was not handed to the callback.');
});
