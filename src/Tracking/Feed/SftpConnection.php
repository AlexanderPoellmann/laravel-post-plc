<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed;

use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedNotConfigured;
use SensitiveParameter;
use Throwable;

/**
 * One SFTP connection for one run of the tracking feed fetcher, which calls
 * the methods in this order: loadPrivateKey(), connect(),
 * hostKeyFingerprint(), login(), listFiles(), download() for each file, and
 * disconnect() at the end, even after a failure. The fetcher calls connect()
 * and login() at most once.
 *
 * An implementation must not reconnect, retry or delete anything by itself.
 * The package's implementation is PhpseclibSftpConnection.
 */
interface SftpConnection
{
    /**
     * Read the private key before connecting, so that a missing file or a
     * wrong passphrase costs no connection attempt.
     *
     * @throws TrackingFeedNotConfigured when the key cannot be read or decrypted
     */
    public function loadPrivateKey(string $path, #[SensitiveParameter] ?string $passphrase): void;

    /**
     * Open the connection and exchange keys, without authenticating.
     *
     * @param  int  $timeout  seconds for the connection, and later for each request
     *
     * @throws Throwable when the connection fails
     */
    public function connect(string $host, int $port, int $timeout): void;

    /**
     * The SHA256 fingerprint of the host key the server presented and proved
     * to hold, as ssh-keygen -lf prints it: "SHA256:" and 43 base64 characters.
     *
     * @return ?string null when the server's host key could not be verified
     */
    public function hostKeyFingerprint(): ?string;

    /**
     * Log in with the loaded key, once.
     *
     * @return bool false when the server refused the key
     *
     * @throws Throwable when the connection fails while logging in
     */
    public function login(string $username): bool;

    /**
     * The names of the regular files in the directory.
     *
     * @return list<string>
     *
     * @throws Throwable when the directory cannot be listed
     */
    public function listFiles(string $directory): array;

    /**
     * The complete contents of a file.
     *
     * @throws Throwable when the download fails or is incomplete
     */
    public function download(string $path): string;

    /** Close the connection; never throws. */
    public function disconnect(): void;
}
