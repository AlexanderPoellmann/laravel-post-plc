<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Commands;

use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedState;
use Illuminate\Console\Command;

/**
 * Clears the blocked state of the tracking feed, which the fetcher records
 * when Austrian Post refuses the key. Run it after fixing the cause.
 */
final class UnblockTrackingFeedCommand extends Command
{
    protected $signature = 'post-plc:tracking-feed:unblock {--force : Clear the state without asking}';

    protected $description = 'Allow the tracking feed to connect again after Austrian Post refused the key';

    public function handle(TrackingFeedState $state): int
    {
        $since = $state->blockedSince();

        if ($since === null) {
            $this->components->info('The tracking feed is not blocked.');

            return self::SUCCESS;
        }

        $this->components->warn(sprintf('The tracking feed has been blocked since %s, when Austrian Post refused the key.', $since->toIso8601String()));
        $this->line('  Five failed logins lock the account at Austrian Post, and only their IT support can unlock it. Fix the username or the key first.');

        if (! $this->option('force') && ! $this->confirm('Clear the blocked state, so that the next run connects?')) {
            $this->components->info('The tracking feed stays blocked.');

            return self::FAILURE;
        }

        $state->unblock();
        $this->components->info('The tracking feed is no longer blocked. The next run connects.');

        return self::SUCCESS;
    }
}
