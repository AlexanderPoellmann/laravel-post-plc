<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests\Support;

use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\SftpConnection;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * A scripted SFTP server for the fetcher's tests: no socket. Every call is
 * recorded in $calls, which the tests' callbacks also write to, so that the
 * order of downloads and callbacks can be checked.
 */
final class FakeSftpConnection implements SftpConnection
{
    /** @var list<string> */
    public array $calls = [];

    /**
     * @param  array<string, string>  $files  contents by name, in listing order
     * @param  array<string, Throwable>  $downloadFailures  by name
     */
    public function __construct(
        public array $files = [],
        public ?string $fingerprint = TrackingFeedFixtures::FINGERPRINT,
        public bool $acceptsKey = true,
        public ?Throwable $keyFailure = null,
        public ?Throwable $connectFailure = null,
        public ?Throwable $loginFailure = null,
        public ?Throwable $listFailure = null,
        public array $downloadFailures = [],
    ) {}

    public function loadPrivateKey(string $path, #[SensitiveParameter] ?string $passphrase): void
    {
        $this->calls[] = 'loadPrivateKey';

        if ($this->keyFailure !== null) {
            throw $this->keyFailure;
        }
    }

    public function connect(string $host, int $port, int $timeout): void
    {
        $this->calls[] = "connect {$host}:{$port} ({$timeout}s)";

        if ($this->connectFailure !== null) {
            throw $this->connectFailure;
        }
    }

    public function hostKeyFingerprint(): ?string
    {
        return $this->fingerprint;
    }

    public function login(string $username): bool
    {
        $this->calls[] = "login {$username}";

        if ($this->loginFailure !== null) {
            throw $this->loginFailure;
        }

        return $this->acceptsKey;
    }

    public function listFiles(string $directory): array
    {
        $this->calls[] = "list {$directory}";

        if ($this->listFailure !== null) {
            throw $this->listFailure;
        }

        return array_map('strval', array_keys($this->files));
    }

    public function download(string $path): string
    {
        $this->calls[] = "download {$path}";
        $name = basename($path);

        if (isset($this->downloadFailures[$name])) {
            throw $this->downloadFailures[$name];
        }

        $contents = $this->files[$name] ?? throw new RuntimeException("No such file: {$path}");

        // The server removes a file once it is downloaded.
        unset($this->files[$name]);

        return $contents;
    }

    public function disconnect(): void
    {
        $this->calls[] = 'disconnect';
    }

    /** The calls that reached the server. */
    public function serverCalls(): array
    {
        return array_values(array_filter($this->calls, static fn (string $call): bool => ! str_starts_with($call, 'loadPrivateKey') && ! str_starts_with($call, 'callback')));
    }
}
