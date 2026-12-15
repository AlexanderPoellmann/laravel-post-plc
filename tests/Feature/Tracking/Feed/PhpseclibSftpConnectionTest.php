<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedDependencyMissing;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedNotConfigured;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\PhpseclibSftpConnection;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\SftpConnection;
use phpseclib3\Crypt\EC;
use phpseclib3\Net\SFTP;

/** A throwaway Ed25519 public key, and its fingerprint as ssh-keygen -lf printed it. */
const THROWAWAY_PUBLIC_KEY = 'AAAAC3NzaC1lZDI1NTE5AAAAIKJYUwYDTEr9h+BiP9b83HBbOopLI5uVZJEOIsfp+Cgf';

const THROWAWAY_FINGERPRINT = 'SHA256:+wSHq5eYvvcuwhEP1yHmNdBx2pfvoRey4sx6zy1Gf68';

/** Write a key to a temporary file and return its path. */
function keyFile(string $contents): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'feed-key');
    file_put_contents($path, $contents);
    test()->beforeApplicationDestroyed(static fn () => @unlink($path));

    return $path;
}

it('computes the fingerprint of a host key as ssh-keygen does', function (): void {
    expect(PhpseclibSftpConnection::fingerprint((string) base64_decode(THROWAWAY_PUBLIC_KEY, true)))->toBe(THROWAWAY_FINGERPRINT);
});

it('is the connection the container builds for the feed', function (): void {
    expect(app(SftpConnection::class))->toBeInstanceOf(PhpseclibSftpConnection::class)
        ->and(app(SftpConnection::class))->not->toBe(app(SftpConnection::class));
});

it('loads private keys, with and without a passphrase', function (string $key, ?string $passphrase): void {
    $connection = new PhpseclibSftpConnection;
    $connection->loadPrivateKey(keyFile($key), $passphrase);

    expect($connection->hostKeyFingerprint())->toBeNull();
})->with([
    'Ed25519' => [fn () => EC::createKey('Ed25519')->toString('OpenSSH'), null],
    // Encrypted keys in PKCS#8: decrypting an encrypted OpenSSH key takes seconds in plain PHP.
    'Ed25519 with a passphrase' => [fn () => EC::createKey('Ed25519')->withPassword('feed-passphrase')->toString('PKCS8'), 'feed-passphrase'],
    'ECDSA' => [fn () => EC::createKey('nistp256')->toString('OpenSSH'), null],
]);

it('refuses a key it cannot use, without its contents or the passphrase in the message', function (Closure $path, ?string $passphrase, string $reason): void {
    $exception = expectThrown(TrackingFeedNotConfigured::class, static function () use ($path, $passphrase): void {
        (new PhpseclibSftpConnection)->loadPrivateKey($path(), $passphrase);
    });

    expect($exception->getMessage())->toBe("The private key of the tracking feed (PLC_TRACKING_FEED_PRIVATE_KEY) cannot be used: {$reason}. Nothing was sent to Austrian Post.")
        ->and($exception->getPrevious())->toBeNull();

    if ($passphrase !== null) {
        expect($exception->getMessage())->not->toContain($passphrase);
    }
})->with([
    'a missing file' => [fn () => sys_get_temp_dir().'/no-such-feed-key', null, 'the file cannot be read'],
    'an empty file' => [fn () => keyFile(''), null, 'the file cannot be read'],
    'a public key' => [fn () => keyFile('ssh-ed25519 '.THROWAWAY_PUBLIC_KEY), null, 'it is not a private key, or the passphrase is wrong or missing'],
    'a wrong passphrase' => [fn () => keyFile(EC::createKey('Ed25519')->withPassword('right-passphrase')->toString('PKCS8')), 'wrong-passphrase', 'it is not a private key, or the passphrase is wrong or missing'],
    'a missing passphrase' => [fn () => keyFile(EC::createKey('Ed25519')->withPassword('right-passphrase')->toString('PKCS8')), null, 'it is not a private key, or the passphrase is wrong or missing'],
]);

it('refuses to work without phpseclib', function (): void {
    $exception = expectThrown(TrackingFeedDependencyMissing::class, static fn () => new class extends PhpseclibSftpConnection
    {
        protected static function dependencyAvailable(): bool
        {
            return false;
        }
    });

    expect($exception->getMessage())->toBe('The tracking feed needs phpseclib/phpseclib ^3: composer require phpseclib/phpseclib');
});

it('does not offer the ciphers for which phpseclib would open a second connection', function (): void {
    $ciphers = (new ReflectionMethod(PhpseclibSftpConnection::class, 'ciphers'))->invoke(new PhpseclibSftpConnection);

    expect($ciphers)->not->toContain('aes256-ctr')
        ->and($ciphers)->not->toContain('aes192-ctr')
        ->and($ciphers)->not->toContain('arcfour256')
        ->and($ciphers)->toContain('aes128-ctr')
        ->and($ciphers)->toContain('aes256-gcm@openssh.com')
        ->and($ciphers)->toContain('chacha20-poly1305@openssh.com');
});

it('refuses to log in on a closed connection, which phpseclib would open again', function (): void {
    $connection = new PhpseclibSftpConnection;
    $connection->loadPrivateKey(keyFile(EC::createKey('Ed25519')->toString('OpenSSH')), null);
    // An SFTP object that never connected, as after a dropped connection: phpseclib connects lazily.
    (new ReflectionProperty(PhpseclibSftpConnection::class, 'sftp'))->setValue($connection, new SFTP('127.0.0.1', 1, 1));

    expect(static fn () => $connection->login('feed-user'))->toThrow(RuntimeException::class, 'The connection was closed before the login.');
});

it('refuses to log in before the key is loaded, and to list before connecting', function (): void {
    expect(static fn () => (new PhpseclibSftpConnection)->login('feed-user'))->toThrow(LogicException::class, 'Load the private key first.')
        ->and(static fn () => (new PhpseclibSftpConnection)->listFiles('.'))->toThrow(LogicException::class, 'Connect first.');

    (new PhpseclibSftpConnection)->disconnect();
});
