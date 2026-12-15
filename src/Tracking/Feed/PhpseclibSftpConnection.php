<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed;

use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedDependencyMissing;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\TrackingFeedNotConfigured;
use LogicException;
use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use phpseclib3\Net\SSH2;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * The SFTP connection of the tracking feed, with phpseclib 3. phpseclib is an
 * optional dependency: this is the only class of the package that uses it.
 *
 * One login() can send several authentication requests: a "none" request,
 * as OpenSSH does, then a query with the key, and the signed request when the
 * server accepts the key. A refused key costs two requests; a refused RSA key
 * costs three, because phpseclib queries once more with ssh-rsa. Austrian Post
 * may count each request toward its five failed logins, so prefer an Ed25519
 * or ECDSA key.
 */
class PhpseclibSftpConnection implements SftpConnection
{
    /**
     * Ciphers for which phpseclib opens a second connection when the server
     * sends a packet of unexpected length, as a workaround for old OpenSSH
     * versions. Austrian Post allows one connection per run, so they are not
     * offered.
     */
    private const array RECONNECTING_CIPHERS = ['arcfour256', 'aes192-ctr', 'aes256-ctr'];

    /** The SFTP file type of a regular file. */
    private const int REGULAR_FILE = 1;

    private ?PrivateKey $key = null;

    private ?SFTP $sftp = null;

    private ?string $fingerprint = null;

    /** @throws TrackingFeedDependencyMissing when phpseclib 3 is not installed */
    public function __construct()
    {
        if (! static::dependencyAvailable()) {
            throw TrackingFeedDependencyMissing::phpseclib();
        }
    }

    /**
     * The SHA256 fingerprint of a public key blob, as ssh-keygen -lf prints it.
     */
    public static function fingerprint(string $publicKeyBlob): string
    {
        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $publicKeyBlob, true)), '=');
    }

    public function loadPrivateKey(string $path, #[SensitiveParameter] ?string $passphrase): void
    {
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if ($contents === false || $contents === '') {
            throw TrackingFeedNotConfigured::unusableKey('the file cannot be read');
        }

        try {
            // Without a passphrase: '', which phpseclib's loaders treat like their default false.
            $key = PublicKeyLoader::loadPrivateKey($contents, $passphrase ?? '');
        } catch (Throwable) {
            // Not the exception itself: its stack trace holds the key and the passphrase.
            throw TrackingFeedNotConfigured::unusableKey('it is not a private key, or the passphrase is wrong or missing');
        }

        $this->key = $key;
    }

    public function connect(string $host, int $port, int $timeout): void
    {
        if ($this->sftp !== null) {
            throw new LogicException('The connection is open already.');
        }

        $this->sftp = new SFTP($host, $port, $timeout);
        $this->sftp->setPreferredAlgorithms([
            'client_to_server' => ['crypt' => $this->ciphers()],
            'server_to_client' => ['crypt' => $this->ciphers()],
        ]);

        // Connects, exchanges keys and verifies the host key's signature.
        $hostKey = $this->sftp->getServerPublicHostKey();
        $blob = is_string($hostKey) ? base64_decode(explode(' ', $hostKey, 2)[1] ?? '', true) : false;
        $this->fingerprint = is_string($blob) && $blob !== '' ? self::fingerprint($blob) : null;
    }

    public function hostKeyFingerprint(): ?string
    {
        return $this->fingerprint;
    }

    public function login(string $username): bool
    {
        if ($this->key === null) {
            throw new LogicException('Load the private key first.');
        }

        $sftp = $this->open();

        // On a closed connection, phpseclib's login() connects again, to a
        // server whose host key was not checked, and in a second connection.
        if (! $sftp->isConnected()) {
            throw new RuntimeException('The connection was closed before the login.');
        }

        return $sftp->login($username, $this->key);
    }

    public function listFiles(string $directory): array
    {
        $entries = $this->open()->rawlist($directory);

        if (! is_array($entries)) {
            throw new RuntimeException('The directory cannot be listed.');
        }

        $names = [];

        foreach ($entries as $name => $attributes) {
            $type = is_array($attributes) ? ($attributes['type'] ?? null) : null;

            if ($name !== '.' && $name !== '..' && ($type === null || $type === self::REGULAR_FILE)) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    public function download(string $path): string
    {
        $contents = $this->open()->get($path);

        if (! is_string($contents)) {
            throw new RuntimeException('The file cannot be downloaded.');
        }

        return $contents;
    }

    public function disconnect(): void
    {
        try {
            $this->sftp?->disconnect();
        } catch (Throwable) {
            // The connection is gone either way.
        }

        $this->sftp = null;
        $this->key = null;
    }

    /** Whether phpseclib 3 is installed. */
    protected static function dependencyAvailable(): bool
    {
        return class_exists(SFTP::class) && class_exists(PublicKeyLoader::class);
    }

    private function open(): SFTP
    {
        return $this->sftp ?? throw new LogicException('Connect first.');
    }

    /** @return list<string> */
    private function ciphers(): array
    {
        return array_values(array_diff(SSH2::getSupportedEncryptionAlgorithms(), self::RECONNECTING_CIPHERS));
    }
}
