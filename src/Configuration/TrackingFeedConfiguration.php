<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Configuration;

use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\MaintenanceWindow;
use DateTimeImmutable;
use SensitiveParameter;

/** The settings of Austrian Post's tracking feed over SFTP, under post-plc.tracking_feed. */
final readonly class TrackingFeedConfiguration
{
    public const string HOST = 'mft.post.at';

    public const int PORT = 22;

    public const string DIRECTORY = '.';

    public const int TIMEOUT = 30;

    /** Austrian Post allows at most one connection attempt per minute. */
    public const int CONNECTION_INTERVAL = 60;

    /** The keys a run needs, besides the host, which has a default. */
    private const array REQUIRED = ['username', 'private_key', 'host_key_fingerprint'];

    /**
     * @param  ?string  $username  null when not configured
     * @param  ?string  $privateKey  the path of the private key file; null when not configured
     * @param  ?string  $privateKeyPassphrase  null when the key has none
     * @param  ?string  $hostKeyFingerprint  "SHA256:" and 43 base64 characters; null when not configured
     * @param  ?string  $keyExpiresAt  the date the key expires at Austrian Post, as Y-m-d; null when not configured
     * @param  int  $timeout  seconds for the connection, and for each SFTP request
     * @param  int  $connectionInterval  seconds from one connection attempt to the next, at least 60
     * @param  ?string  $cacheStore  the cache store of the state; null for the default store
     * @param  list<MaintenanceWindow>  $maintenanceWindows
     */
    private function __construct(
        public string $host,
        public int $port,
        public ?string $username,
        public ?string $privateKey,
        #[SensitiveParameter]
        public ?string $privateKeyPassphrase,
        public ?string $hostKeyFingerprint,
        public ?string $keyExpiresAt,
        public string $directory,
        public int $timeout,
        public int $connectionInterval,
        public ?string $cacheStore,
        public array $maintenanceWindows,
    ) {}

    /**
     * Missing values are allowed, so that isConfigured() can report them.
     *
     * @throws InvalidPlcConfiguration when a value has the wrong type or format
     */
    public static function fromConfig(): self
    {
        return new self(
            host: self::host(),
            port: self::port(),
            username: self::string('username'),
            privateKey: self::string('private_key'),
            privateKeyPassphrase: self::string('private_key_passphrase'),
            hostKeyFingerprint: self::fingerprint(),
            keyExpiresAt: self::date('key_expires_at'),
            directory: self::string('directory') ?? self::DIRECTORY,
            timeout: self::int('timeout', self::TIMEOUT, 1),
            connectionInterval: self::int('connection_interval', self::CONNECTION_INTERVAL, self::CONNECTION_INTERVAL),
            cacheStore: self::string('cache_store'),
            maintenanceWindows: self::maintenanceWindows(),
        );
    }

    /** Whether the username, the private key and the host key fingerprint are configured. */
    public function isConfigured(): bool
    {
        return $this->missing() === [];
    }

    /**
     * The required keys that are not configured.
     *
     * @return list<string> keys under post-plc.tracking_feed
     */
    public function missing(): array
    {
        $values = ['username' => $this->username, 'private_key' => $this->privateKey, 'host_key_fingerprint' => $this->hostKeyFingerprint];

        return array_values(array_filter(self::REQUIRED, static fn (string $key): bool => $values[$key] === null));
    }

    /** Identifies the account for the state of the rules, by host, port and username. */
    public function stateIdentity(): string
    {
        return hash('sha256', implode("\n", [$this->host, $this->port, $this->username]));
    }

    /** The value; null when it is unset or blank. */
    private static function string(string $name): ?string
    {
        $value = ConfigValue::string(self::key($name), config(self::key($name)));

        return ConfigValue::isBlank($value) ? null : $value;
    }

    private static function int(string $name, int $default, int $minimum): int
    {
        return ConfigValue::int(self::key($name), config(self::key($name)), $default, $minimum);
    }

    private static function key(string $name): string
    {
        return "post-plc.tracking_feed.{$name}";
    }

    /** A host name; Austrian Post requires the DNS name, so an IP address is refused. */
    private static function host(): string
    {
        $key = self::key('host');
        $host = strtolower(trim(self::string('host') ?? self::HOST));
        $bare = trim($host, '[]');

        if (filter_var($bare, FILTER_VALIDATE_IP) !== false || preg_match('/^[\d.]+$/D', $bare) === 1) {
            throw InvalidPlcConfiguration::ipAddressAsHost($key, self::HOST);
        }

        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw InvalidPlcConfiguration::unreadableValue($key, 'a host name, such as '.self::HOST);
        }

        return $host;
    }

    private static function port(): int
    {
        $port = self::int('port', self::PORT, 1);

        if ($port > 65535) {
            throw InvalidPlcConfiguration::unreadableValue(self::key('port'), 'a port number from 1 to 65535');
        }

        return $port;
    }

    /**
     * The SHA256 fingerprint as ssh-keygen -lf prints it. The "SHA256:" prefix
     * and base64 padding are optional; the result always has the prefix and no
     * padding.
     */
    private static function fingerprint(): ?string
    {
        $value = self::string('host_key_fingerprint');

        if ($value === null) {
            return null;
        }

        $value = trim($value);

        $hash = rtrim(preg_replace('/^SHA256:/i', '', $value) ?? $value, '=');

        if (preg_match('#^[A-Za-z0-9+/]{43}$#D', $hash) !== 1) {
            throw InvalidPlcConfiguration::invalidHostKeyFingerprint(self::key('host_key_fingerprint'));
        }

        return 'SHA256:'.$hash;
    }

    /** A date as Y-m-d, such as 2027-06-30. */
    private static function date(string $name): ?string
    {
        $value = self::string($name);

        if ($value === null) {
            return null;
        }

        $value = trim($value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw InvalidPlcConfiguration::unreadableValue(self::key($name), 'a date such as 2027-06-30 (Y-m-d)');
        }

        return $value;
    }

    /** @return list<MaintenanceWindow> */
    private static function maintenanceWindows(): array
    {
        $key = self::key('maintenance_windows');
        $windows = config($key);

        if ($windows === null) {
            return [MaintenanceWindow::default()];
        }

        if (! is_array($windows) || ! array_is_list($windows)) {
            throw InvalidPlcConfiguration::invalidType($key, 'a list of windows', get_debug_type($windows));
        }

        return array_map(
            static fn (mixed $window, int $index): MaintenanceWindow => MaintenanceWindow::fromConfig("{$key}.{$index}", $window),
            $windows,
            array_keys($windows),
        );
    }
}
