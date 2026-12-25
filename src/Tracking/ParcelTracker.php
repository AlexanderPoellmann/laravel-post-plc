<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking;

use AlexanderPoellmann\LaravelPostPlc\Configuration\TrackingConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PostTrackingException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\TrackingRateLimitExceeded;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakeParcelTracker;
use DateTimeInterface;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/**
 * Looks up parcels in Austrian Post's tracking web service (GetParcelDetail).
 *
 * Austrian Post allows on-demand requests only, at most 50 per hour, and no
 * polling. Results are cached, and the hourly limit is checked before a
 * request is sent.
 */
class ParcelTracker
{
    private const string KEY_PREFIX = 'laravel-post-plc:tracking:';

    private const int RATE_LIMIT_SECONDS = 3600;

    public function __construct(
        private readonly TrackingConfiguration $configuration,
        private readonly CacheRepository $cache,
        private readonly RateLimiter $limiter,
    ) {}

    /**
     * Replace the tracker in the container with a fake that records every
     * lookup; nothing is sent to Austrian Post. A tracker that was resolved
     * before is not replaced.
     *
     * $response is what every lookup returns: a ShipmentTracking, an array in
     * the shape of the JSON response, or null for an unknown parcel. A callable
     * receives the parcel number, $since and $fresh, and returns one of these
     * or throws.
     *
     * @param  array<string, mixed>|ShipmentTracking|(callable(string, ?DateTimeInterface, bool): (array<string, mixed>|ShipmentTracking|null))|null  $response
     */
    public static function fake(array|ShipmentTracking|callable|null $response = null): FakeParcelTracker
    {
        $fake = new FakeParcelTracker($response);

        // A binding instead of an instance: the container drops the instance of a scoped service between scopes.
        app()->bind(self::class, static fn (): FakeParcelTracker => $fake);

        return $fake;
    }

    /** Whether a username and a password are configured. */
    public function isConfigured(): bool
    {
        return $this->configuration->isConfigured();
    }

    /**
     * The shipment of a parcel, with all its parcels and their events.
     *
     * @param  ?DateTimeInterface  $since  only events from this moment on
     * @param  bool  $fresh  do not read the cache; the result is still cached
     * @return ?ShipmentTracking null when Austrian Post knows no such parcel for this account
     *
     * @throws InvalidArgumentException when the parcel number is blank
     * @throws InvalidPlcConfiguration when the username or password is missing, or Austrian Post refuses them
     * @throws TrackingRateLimitExceeded when the hourly limit is reached; nothing is sent
     * @throws PostTrackingException when the request fails or the response cannot be read; the lookup can be repeated later
     */
    public function find(string $parcelNumber, ?DateTimeInterface $since = null, bool $fresh = false): ?ShipmentTracking
    {
        $parcelNumber = self::normalizeParcelNumber($parcelNumber);
        $this->configuration->assertConfigured();

        $cacheKey = $this->cacheKey($parcelNumber, $since);
        $tracking = $fresh ? null : $this->cached($cacheKey);

        if ($tracking !== null) {
            return $tracking;
        }

        $tracking = $this->read($this->send($parcelNumber, $since));

        if ($tracking !== null && $this->configuration->cacheTtl > 0) {
            $this->cache->put($cacheKey, $tracking->toArray(), $this->configuration->cacheTtl);
        }

        return $tracking;
    }

    /** @throws InvalidArgumentException when the parcel number is blank */
    protected static function normalizeParcelNumber(string $parcelNumber): string
    {
        $parcelNumber = trim($parcelNumber);

        if ($parcelNumber === '') {
            throw new InvalidArgumentException('A parcel number is required.');
        }

        return $parcelNumber;
    }

    private function send(string $parcelNumber, ?DateTimeInterface $since): Response
    {
        $body = ['IdentCode' => $parcelNumber, 'WithDescription' => true];

        if ($this->configuration->debitorNumber !== null) {
            $body['DebitorNumber'] = $this->configuration->debitorNumber;
        }

        if ($since !== null) {
            $body['FromInsertDate'] = $since->format(DateTimeInterface::ATOM);
        }

        $this->countRequest();

        try {
            return Http::withBasicAuth((string) $this->configuration->username, (string) $this->configuration->password)
                ->acceptJson()
                ->withoutRedirecting()
                ->connectTimeout($this->configuration->connectTimeout)
                ->timeout($this->configuration->timeout)
                ->post($this->configuration->endpoint, $body);
        } catch (HttpClientException|GuzzleException $exception) {
            throw PostTrackingException::connectionFailed($exception);
        }
    }

    /**
     * The documentation gives 401 and 500 as HTTP statuses, but 200, 400 and
     * 404 only as "Status". A Code sent with HTTP 200 therefore counts like an
     * HTTP status.
     */
    private function read(#[SensitiveParameter] Response $response): ?ShipmentTracking
    {
        $body = $response->json();
        $body = is_array($body) ? $body : [];
        $status = $response->status();

        if ($status === 200) {
            $code = filter_var($body['Code'] ?? null, FILTER_VALIDATE_INT);

            if ($code === false) {
                throw PostTrackingException::unreadableResponse('it is not a JSON object with a Code');
            }

            $status = $code;
        }

        return match ($status) {
            200 => $this->hydrate($body),
            401 => throw InvalidPlcConfiguration::trackingCredentialsRefused(),
            404 => null,
            default => throw PostTrackingException::fromErrorResponse($status, $body),
        };
    }

    /** @param  array<array-key, mixed>  $values  a decoded response, or a cached result */
    private function hydrate(#[SensitiveParameter] array $values): ShipmentTracking
    {
        try {
            return ShipmentTracking::from($values);
        } catch (InvalidPlcConfiguration $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Only the class: the message can contain a value of the response.
            throw PostTrackingException::unreadableResponse('it does not have the documented shape ('.$exception::class.')');
        }
    }

    /** The cached result; null when there is none, or when it cannot be read. */
    private function cached(string $key): ?ShipmentTracking
    {
        if ($this->configuration->cacheTtl === 0) {
            return null;
        }

        $values = $this->cache->get($key);

        if (! is_array($values)) {
            return null;
        }

        try {
            return $this->hydrate($values);
        } catch (PostTrackingException) {
            return null;
        }
    }

    /**
     * Counts the request before it is sent, so that parallel requests cannot
     * exceed the limit. A request that fails counts as well.
     *
     * @throws TrackingRateLimitExceeded
     */
    private function countRequest(): void
    {
        $key = self::KEY_PREFIX.'requests:'.$this->configuration->rateLimitIdentity();
        $limit = $this->configuration->maxRequestsPerHour;

        if ($this->limiter->tooManyAttempts($key, $limit) || $this->limiter->increment($key, self::RATE_LIMIT_SECONDS) > $limit) {
            throw new TrackingRateLimitExceeded($this->limiter->availableIn($key), $limit);
        }
    }

    private function cacheKey(string $parcelNumber, ?DateTimeInterface $since): string
    {
        return self::KEY_PREFIX.'result:'.hash('sha256', implode("\n", [
            $this->configuration->cacheIdentity(),
            $parcelNumber,
            $since?->getTimestamp(),
        ]));
    }
}
