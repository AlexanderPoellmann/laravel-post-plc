<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Configuration;

use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use SensitiveParameter;

/** The settings of Austrian Post's tracking web service, under post-plc.tracking. */
final readonly class TrackingConfiguration
{
    public const string ENDPOINT = 'https://customerservices.post.at/api/v1/GetParcelDetail?format=json';

    public const int TIMEOUT = 10;

    public const int CONNECT_TIMEOUT = 5;

    /** Austrian Post's limit for the service. */
    public const int MAX_REQUESTS_PER_HOUR = 50;

    public const int CACHE_TTL = 600;

    /**
     * @param  ?string  $username  null when not configured
     * @param  ?string  $password  null when not configured
     * @param  ?string  $debitorNumber  sent as DebitorNumber; null sends no DebitorNumber
     * @param  int  $timeout  seconds for the whole request
     * @param  int  $connectTimeout  seconds for the connection
     * @param  int  $cacheTtl  seconds; 0 switches caching off
     */
    private function __construct(
        public ?string $username,
        #[SensitiveParameter]
        public ?string $password,
        public string $endpoint,
        public ?string $debitorNumber,
        public int $timeout,
        public int $connectTimeout,
        public int $maxRequestsPerHour,
        public int $cacheTtl,
    ) {}

    /**
     * Missing credentials are allowed, so that isConfigured() can report them.
     *
     * @throws InvalidPlcConfiguration when a value has the wrong type or format
     */
    public static function fromConfig(): self
    {
        return new self(
            username: self::string('username'),
            password: self::string('password'),
            endpoint: self::endpoint(),
            debitorNumber: self::string('debitor_number'),
            timeout: self::int('timeout', self::TIMEOUT, 1),
            connectTimeout: self::int('connect_timeout', self::CONNECT_TIMEOUT, 1),
            maxRequestsPerHour: self::int('max_requests_per_hour', self::MAX_REQUESTS_PER_HOUR, 1),
            cacheTtl: self::int('cache_ttl', self::CACHE_TTL, 0),
        );
    }

    public function isConfigured(): bool
    {
        return $this->username !== null && $this->password !== null;
    }

    /** @throws InvalidPlcConfiguration when the username or the password is missing, naming the missing keys */
    public function assertConfigured(): void
    {
        $missing = array_keys(array_filter(
            ['username' => $this->username, 'password' => $this->password],
            static fn (?string $value): bool => $value === null,
        ));

        if ($missing !== []) {
            throw InvalidPlcConfiguration::missingTrackingCredentials($missing);
        }
    }

    /** Identifies the account for the rate limit, by endpoint and username. */
    public function rateLimitIdentity(): string
    {
        return hash('sha256', implode("\n", [$this->endpoint, $this->username]));
    }

    /** Identifies the account for cached results, which also depend on the debitor number. */
    public function cacheIdentity(): string
    {
        return hash('sha256', implode("\n", [$this->endpoint, $this->username, $this->debitorNumber]));
    }

    /** The value; null when it is unset or blank. */
    private static function string(string $name): ?string
    {
        $value = ConfigValue::string("post-plc.tracking.{$name}", config("post-plc.tracking.{$name}"));

        return ConfigValue::isBlank($value) ? null : $value;
    }

    private static function int(string $name, int $default, int $minimum): int
    {
        return ConfigValue::int("post-plc.tracking.{$name}", config("post-plc.tracking.{$name}"), $default, $minimum);
    }

    /** An https URL with a host; plain http only for a loopback host. */
    private static function endpoint(): string
    {
        $key = 'post-plc.tracking.endpoint';
        $endpoint = trim(self::string('endpoint') ?? self::ENDPOINT);
        $scheme = parse_url($endpoint, PHP_URL_SCHEME);
        $host = parse_url($endpoint, PHP_URL_HOST);

        if (! is_string($scheme) || ! in_array(strtolower($scheme), ['http', 'https'], true) || ! is_string($host) || $host === '') {
            throw InvalidPlcConfiguration::invalidEndpoint($key, self::ENDPOINT);
        }

        ConfigValue::assertHttps($key, $endpoint);

        return $endpoint;
    }
}
