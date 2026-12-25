<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests\Support;

use AlexanderPoellmann\LaravelPostPlc\Configuration\TrackingFeedConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\SftpConnection;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedFetcher;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedState;

/** Tracking feed files: the fixtures, files built from them, and a fictional SFTP account. */
final class TrackingFeedFixtures
{
    public const string USERNAME = 'feed-user';

    /** A path no test reads: FakeSftpConnection does not load keys. */
    public const string PRIVATE_KEY = '/keys/tracking-feed';

    public const string PASSPHRASE = 'feed-passphrase';

    /** A fictional host key fingerprint. */
    public const string FINGERPRINT = 'SHA256:0000000000000000000000000000000000000000000';

    /**
     * The container's fetcher, with the fictional account, these settings
     * under post-plc.tracking_feed, and $connection for every run.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function fetcher(?FakeSftpConnection $connection = null, array $settings = []): TrackingFeedFetcher
    {
        $settings = [
            'username' => self::USERNAME,
            'private_key' => self::PRIVATE_KEY,
            'private_key_passphrase' => self::PASSPHRASE,
            'host_key_fingerprint' => self::FINGERPRINT,
            ...$settings,
        ];

        foreach ($settings as $key => $value) {
            config()->set("post-plc.tracking_feed.{$key}", $value);
        }

        if ($connection !== null) {
            app()->bind(SftpConnection::class, static fn (): SftpConnection => $connection);
        }

        foreach ([TrackingFeedConfiguration::class, TrackingFeedState::class, TrackingFeedFetcher::class] as $abstract) {
            app()->forgetInstance($abstract);
        }

        return app(TrackingFeedFetcher::class);
    }

    public static function state(): TrackingFeedState
    {
        return app(TrackingFeedState::class);
    }

    /** A file name of the feed for this creation time (YYYYMMDDhhmmss). */
    public static function name(string $created = '20260302110801', string $debtor = '0000000000', string $prefix = 'POSTAG'): string
    {
        return "{$prefix}_{$debtor}_{$created}_TE.xml";
    }

    /** The fixture with three events. */
    public const string FILE = 'POSTAG_0000000000_20260302110801_TE.xml';

    /** The fixture without events. */
    public const string EMPTY_FILE = 'POSTAG_0000000000_20260302120801_TE.xml';

    /** The real file of the live feed: no events, an empty DebitorPayer, a byte order mark. */
    public const string LIVE_EMPTY_FILE = 'POSTTRACK_0000000000_20261215104009_TE.xml';

    public const string NAMESPACE = 'http://Post.at/Pis/TrackingProcessor/Default/TrackingEvent_V2.0.0';

    public static function contents(string $name = self::FILE): string
    {
        return (string) file_get_contents(__DIR__.'/../Fixtures/tracking/feed/'.$name);
    }

    /**
     * A file with these TrackingEvents blocks under the root of the schema.
     *
     * @param  list<string>  $batches
     */
    public static function file(array $batches, string $root = 'ns0:TrackingData', string $declaration = '<?xml version="1.0" encoding="utf-8"?>'): string
    {
        $namespace = str_contains($root, ':') ? sprintf(' xmlns:%s="%s"', strstr($root, ':', true), self::NAMESPACE) : '';

        return $declaration."\n<{$root}{$namespace}>".implode('', $batches)."</{$root}>";
    }

    /**
     * One TrackingEvents block.
     *
     * @param  list<string>  $events
     * @param  array<string, string>  $header  elements that replace or extend the default header; an empty value leaves the element out
     */
    public static function batch(array $events, array $header = [], ?int $eventCount = null): string
    {
        $header = [
            'DebitorPayer' => '0000000000',
            'CreationDate' => '2026-03-02T11:08:01.000',
            'EventCount' => (string) ($eventCount ?? count($events)),
            'TrackingVersion' => '2',
            ...$header,
        ];

        return '<TrackingEvents><Header>'.self::elements($header).'</Header>'.implode('', $events).'</TrackingEvents>';
    }

    /**
     * One Event with the required elements.
     *
     * @param  array<string, string>  $elements  elements that replace or extend the defaults; an empty value leaves the element out
     */
    public static function event(array $elements = []): string
    {
        return '<Event>'.self::elements([
            'IdentCode' => '00000000000001',
            'EventTimestamp' => '2026-02-27T20:50:38.000',
            'ParcelEventTypeCode' => 'ZUS',
            'ParcelEventReasonCode' => 'ZN',
            'ConsigneeName' => 'Test Recipient',
            ...$elements,
        ]).'</Event>';
    }

    /** @param  array<string, string>  $elements */
    private static function elements(array $elements): string
    {
        $xml = '';

        foreach ($elements as $name => $value) {
            if ($value !== '') {
                $xml .= "<{$name}>".htmlspecialchars($value, ENT_XML1)."</{$name}>";
            }
        }

        return $xml;
    }
}
