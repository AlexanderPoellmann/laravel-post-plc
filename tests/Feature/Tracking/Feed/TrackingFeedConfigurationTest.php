<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Configuration\TrackingFeedConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\TrackingFeedFixtures as Feed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\MaintenanceWindow;

const FEED_KEYS = [
    'host', 'port', 'username', 'private_key', 'private_key_passphrase', 'host_key_fingerprint', 'key_expires_at',
    'directory', 'timeout', 'connection_interval', 'cache_store',
];

function feedConfiguration(array $settings): TrackingFeedConfiguration
{
    foreach ($settings as $key => $value) {
        config()->set("post-plc.tracking_feed.{$key}", $value);
    }

    return TrackingFeedConfiguration::fromConfig();
}

it('uses the defaults for unset and blank values', function (?string $value): void {
    $configuration = feedConfiguration(array_fill_keys(FEED_KEYS, $value));

    expect(get_object_vars($configuration))->toEqual([
        'host' => 'mft.post.at',
        'port' => 22,
        'username' => null,
        'privateKey' => null,
        'privateKeyPassphrase' => null,
        'hostKeyFingerprint' => null,
        'keyExpiresAt' => null,
        'directory' => '.',
        'timeout' => 30,
        'connectionInterval' => 60,
        'cacheStore' => null,
        'maintenanceWindows' => [new MaintenanceWindow(7, '15:00', '17:00')],
    ])->and($configuration->isConfigured())->toBeFalse()
        ->and($configuration->missing())->toBe(['username', 'private_key', 'host_key_fingerprint']);
})->with(['unset' => [null], 'blank' => ['  ']]);

it('reads the package defaults from the configuration file', function (): void {
    expect(config('post-plc.tracking_feed'))->toBe([
        'host' => 'mft.post.at',
        'port' => 22,
        'username' => null,
        'private_key' => null,
        'private_key_passphrase' => null,
        'host_key_fingerprint' => null,
        'key_expires_at' => null,
        'directory' => '.',
        'timeout' => 30,
        'connection_interval' => 60,
        'cache_store' => null,
        'maintenance_windows' => [['day' => 'sunday', 'from' => '15:00', 'until' => '17:00']],
    ]);
});

it('reads every value', function (): void {
    $configuration = feedConfiguration([
        'host' => ' SFTP.Example.com ',
        'port' => '2222',
        'username' => Feed::USERNAME,
        'private_key' => Feed::PRIVATE_KEY,
        'private_key_passphrase' => ' '.Feed::PASSPHRASE.' ',
        'host_key_fingerprint' => Feed::FINGERPRINT,
        'key_expires_at' => '2027-06-30',
        'directory' => 'outbox',
        'timeout' => '10',
        'connection_interval' => '300',
        'cache_store' => 'file',
    ]);

    expect($configuration->host)->toBe('sftp.example.com')
        ->and($configuration->port)->toBe(2222)
        ->and($configuration->privateKeyPassphrase)->toBe(' '.Feed::PASSPHRASE.' ')
        ->and($configuration->keyExpiresAt)->toBe('2027-06-30')
        ->and($configuration->directory)->toBe('outbox')
        ->and($configuration->timeout)->toBe(10)
        ->and($configuration->connectionInterval)->toBe(300)
        ->and($configuration->cacheStore)->toBe('file')
        ->and($configuration->isConfigured())->toBeTrue();
});

it('writes the host key fingerprint as ssh-keygen prints it', function (string $value): void {
    expect(feedConfiguration(['host_key_fingerprint' => $value])->hostKeyFingerprint)->toBe('SHA256:+wSHq5eYvvcuwhEP1yHmNdBx2pfvoRey4sx6zy1Gf68');
})->with([
    'as printed' => ['SHA256:+wSHq5eYvvcuwhEP1yHmNdBx2pfvoRey4sx6zy1Gf68'],
    'with padding' => ['SHA256:+wSHq5eYvvcuwhEP1yHmNdBx2pfvoRey4sx6zy1Gf68='],
    'without the prefix' => ['+wSHq5eYvvcuwhEP1yHmNdBx2pfvoRey4sx6zy1Gf68'],
    'with a lowercase prefix and spaces' => [' sha256:+wSHq5eYvvcuwhEP1yHmNdBx2pfvoRey4sx6zy1Gf68 '],
]);

it('rejects a fingerprint that is not a SHA256 fingerprint', function (string $value): void {
    expectInvalidConfiguration(
        static fn () => feedConfiguration(['host_key_fingerprint' => $value]),
        "The PLC configuration value post-plc.tracking_feed.host_key_fingerprint (PLC_TRACKING_FEED_HOST_KEY_FINGERPRINT) must be the SHA256 fingerprint of the server's host key, as ssh-keygen -lf prints it: SHA256: followed by 43 characters.",
    );
})->with([
    'MD5' => ['MD5:16:27:ac:a5:76:28:2d:36:63:1b:56:4d:eb:df:a6:48'],
    'too short' => ['SHA256:+wSHq5eYvvcuwhEP1yHmNdBx2pfvoRey4sx6zy1Gf6'],
    'a whole known_hosts line' => ['mft.post.at ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIKJYUwYDTEr9h+BiP9b83HBbOopLI5uVZJEOIsfp+Cgf'],
]);

it('rejects an IP address as host, because Austrian Post requires the DNS name', function (string $host): void {
    expectInvalidConfiguration(
        static fn () => feedConfiguration(['host' => $host]),
        'The PLC configuration value post-plc.tracking_feed.host (PLC_TRACKING_FEED_HOST) must be a host name, such as mft.post.at, not an IP address. Austrian Post requires the DNS name.',
    );
})->with(['IPv4' => ['10.0.0.1'], 'IPv6' => ['2001:db8::1'], 'bracketed IPv6' => ['[::1]'], 'numbers and dots' => ['10.0.1']]);

it('rejects a host that is not a host name', function (string $host): void {
    expectInvalidConfiguration(
        static fn () => feedConfiguration(['host' => $host]),
        'The PLC configuration value post-plc.tracking_feed.host must be a host name, such as mft.post.at, but its value cannot be read as such.',
    );
})->with(['a URL' => ['sftp://mft.post.at'], 'with a port' => ['mft.post.at:22'], 'with a space' => ['mft post.at']]);

it('rejects numbers out of range', function (string $key, string $value, string $expected): void {
    expectInvalidConfiguration(
        static fn () => feedConfiguration([$key => $value]),
        "The PLC configuration value post-plc.tracking_feed.{$key} must be {$expected}, but its value cannot be read as such.",
    );
})->with([
    'port 0' => ['port', '0', 'a whole number of at least 1'],
    'port 65536' => ['port', '65536', 'a port number from 1 to 65535'],
    'timeout 0' => ['timeout', '0', 'a whole number of at least 1'],
    'interval 59' => ['connection_interval', '59', 'a whole number of at least 60'],
    'interval in minutes' => ['connection_interval', '1m', 'a whole number of at least 60'],
]);

it('rejects a key expiry that is not a date', function (string $value): void {
    expectInvalidConfiguration(
        static fn () => feedConfiguration(['key_expires_at' => $value]),
        'The PLC configuration value post-plc.tracking_feed.key_expires_at must be a date such as 2027-06-30 (Y-m-d), but its value cannot be read as such.',
    );
})->with(['30.06.2027', '2027-02-30', '2027-06-30T00:00:00']);

it('rejects a maintenance window it cannot read', function (mixed $windows, string $message): void {
    expectInvalidConfiguration(static fn () => feedConfiguration(['maintenance_windows' => $windows]), $message);
})->with([
    'not a list' => [['day' => 'sunday'], 'The PLC configuration value post-plc.tracking_feed.maintenance_windows must be a list of windows, but it is of type array.'],
    'a string' => ['sunday 15-17', 'The PLC configuration value post-plc.tracking_feed.maintenance_windows must be a list of windows, but it is of type string.'],
    'an unknown day' => [[['day' => 'sonntag', 'from' => '15:00', 'until' => '17:00']], "The PLC configuration value post-plc.tracking_feed.maintenance_windows.0 must be a window such as ['day' => 'sunday', 'from' => '15:00', 'until' => '17:00'], with from before until, but its value cannot be read as such."],
    'over midnight' => [[['day' => 'sunday', 'from' => '23:00', 'until' => '01:00']], "The PLC configuration value post-plc.tracking_feed.maintenance_windows.0 must be a window such as ['day' => 'sunday', 'from' => '15:00', 'until' => '17:00'], with from before until, but its value cannot be read as such."],
    'without minutes' => [[['day' => 'sunday', 'from' => '15', 'until' => '17']], "The PLC configuration value post-plc.tracking_feed.maintenance_windows.0 must be a window such as ['day' => 'sunday', 'from' => '15:00', 'until' => '17:00'], with from before until, but its value cannot be read as such."],
]);

it('rejects an array where a string belongs, without showing it', function (): void {
    expectInvalidConfiguration(
        static fn () => feedConfiguration(['private_key_passphrase' => [Feed::PASSPHRASE]]),
        'The PLC configuration value post-plc.tracking_feed.private_key_passphrase must be a string, but it is of type array.',
        Feed::PASSPHRASE,
    );
});

it('identifies the account for the state by host, port and username', function (): void {
    $identity = feedConfiguration(['username' => Feed::USERNAME])->stateIdentity();

    expect(feedConfiguration(['private_key' => '/keys/other'])->stateIdentity())->toBe($identity)
        ->and(feedConfiguration(['username' => 'other-user'])->stateIdentity())->not->toBe($identity);
});
