<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Tests\Support\TrackingFeedFixtures as Feed;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    Feed::fetcher();
});

it('says when the feed is not blocked', function (): void {
    $this->artisan('post-plc:tracking-feed:unblock')
        ->expectsOutputToContain('The tracking feed is not blocked.')
        ->assertSuccessful();
});

it('clears the blocked state after confirmation', function (): void {
    Feed::state()->block(CarbonImmutable::parse('2026-03-03 10:17:00', 'Europe/Vienna'));

    $this->artisan('post-plc:tracking-feed:unblock')
        ->expectsOutputToContain('The tracking feed has been blocked since 2026-03-03T09:17:00+00:00')
        ->expectsConfirmation('Clear the blocked state, so that the next run connects?', 'yes')
        ->expectsOutputToContain('The tracking feed is no longer blocked.')
        ->assertSuccessful();

    expect(Feed::state()->blockedSince())->toBeNull();
});

it('keeps the blocked state without confirmation', function (): void {
    Feed::state()->block(CarbonImmutable::now());

    $this->artisan('post-plc:tracking-feed:unblock')
        ->expectsConfirmation('Clear the blocked state, so that the next run connects?', 'no')
        ->expectsOutputToContain('The tracking feed stays blocked.')
        ->assertFailed();

    expect(Feed::state()->blockedSince())->not->toBeNull();
});

it('clears the blocked state without asking with --force', function (): void {
    Feed::state()->block(CarbonImmutable::now());

    $this->artisan('post-plc:tracking-feed:unblock', ['--force' => true])->assertSuccessful();

    expect(Feed::state()->blockedSince())->toBeNull();
});
