<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Resolvers;

use AlexanderPoellmann\LaravelPostPlc\Configuration\ConfigValue;
use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\GetAllowedServicesForCountryRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ShipmentRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use InvalidArgumentException;

final readonly class AllowedServicesResolver
{
    public function __construct(
        private LaravelPostPlc $client,
        private ?CacheRepository $cache = null,
    ) {}

    /**
     * A resolver that asks Post with this profile's credentials, at its
     * endpoint. Its cache entries are kept apart by the profile's cacheIdentity().
     */
    public function forProfile(string|PlcConfiguration $profile): self
    {
        return new self($this->client->forProfile($profile), $this->cache);
    }

    /** @param  string|list<string>  $countries */
    public function forCountries(string|array $countries, bool $fresh = false): AllowedServices
    {
        $this->client->assertConfigured();
        $countryList = $this->normalizeCountries($countries);

        if (! $this->cacheEnabled()) {
            return $this->resolve($countryList);
        }

        if ($fresh) {
            $services = $this->resolve($countryList);
            $this->cache?->put(
                $this->cacheKey($countryList),
                $services->toArray(),
                $this->cacheTtl(),
            );

            return $services;
        }

        $cached = $this->cache?->remember(
            $this->cacheKey($countryList),
            $this->cacheTtl(),
            fn (): array => $this->resolve($countryList)->toArray(),
        );

        return is_array($cached) ? AllowedServices::fromArray($cached) : $this->resolve($countryList);
    }

    public function forShipment(ShipmentRow $shipment, bool $fresh = false): AllowedServices
    {
        return $this->forCountries($shipment->OURecipientAddress->countryCode(), $fresh);
    }

    /** @param  string|list<string>  $countries */
    public function forget(string|array $countries): bool
    {
        if ($this->cache === null) {
            return false;
        }

        return $this->cache->forget($this->cacheKey($this->normalizeCountries($countries)));
    }

    /** @param  list<string>  $countryList */
    private function resolve(array $countryList): AllowedServices
    {
        $request = new GetAllowedServicesForCountryRequest(
            clientID: $this->client->getClientId(),
            orgUnitID: $this->client->getOrgUnitId(),
            orgUnitGuid: $this->client->getOrgUnitGuid(),
            countryList: $countryList,
        );

        $plcResponse = $this->client->request(ServiceMethods::GetAllowedServicesForCountry, $request);
        $response = $plcResponse->toArray();

        if (isset($response['errorCode']) && trim((string) $response['errorCode']) !== '') {
            throw PlcRequestException::fromErrorResponse($plcResponse);
        }

        return AllowedServices::fromResponse($response);
    }

    /**
     * Validates what the caller passed: a list documented as list<string> can hold anything at runtime.
     *
     * @param  string|array<mixed>  $countries
     * @return list<string>
     *
     * @throws InvalidArgumentException when a country is not a two-letter code given as a string
     */
    private function normalizeCountries(string|array $countries): array
    {
        $countryList = array_values(array_unique(array_map(
            static function (mixed $country): string {
                if (! is_string($country)) {
                    throw new InvalidArgumentException('Destination countries must be two-letter ISO country codes.');
                }

                return strtoupper(trim($country));
            },
            is_array($countries) ? $countries : [$countries],
        )));

        if ($countryList === []) {
            throw new InvalidArgumentException('At least one destination country is required.');
        }

        foreach ($countryList as $country) {
            if (preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
                throw new InvalidArgumentException('Destination countries must be two-letter ISO country codes.');
            }
        }

        if (in_array('AT', $countryList, true) && count($countryList) > 1) {
            throw new InvalidArgumentException('PLC does not allow Austria to be combined with other countries in product discovery.');
        }

        return $countryList;
    }

    private function cacheEnabled(): bool
    {
        return $this->cache !== null && ConfigValue::bool('post-plc.capabilities.cache.enabled', config('post-plc.capabilities.cache.enabled'), true);
    }

    private function cacheTtl(): int
    {
        return ConfigValue::int('post-plc.capabilities.cache.ttl', config('post-plc.capabilities.cache.ttl'), 21600);
    }

    /** @param  list<string>  $countries */
    private function cacheKey(array $countries): string
    {
        sort($countries);

        return 'laravel-post-plc:capabilities:'.hash('sha256', implode('|', [
            $this->client->configuration()->cacheIdentity(),
            implode(',', $countries),
        ]));
    }
}
