<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Facades;

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Contracts\PlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServicesResolver;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnLabelService;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnShipmentFactory;
use AlexanderPoellmann\LaravelPostPlc\Shipping\PostPlcShippingAdapter;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Facade;
use RuntimeException;
use Spatie\LaravelData\Data;

/**
 * @see \AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc
 *
 * @method static string endpoint()
 * @method static PlcConfiguration configuration()
 * @method static \AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc forProfile(string|PlcConfiguration $profile)
 * @method static null|string getIdentifier()
 * @method static string getClientId()
 * @method static string getOrgUnitId()
 * @method static string getOrgUnitGuid()
 * @method static bool isConfigured()
 * @method static void assertConfigured()
 * @method static PlcResponse request(ServiceMethods $method, Data|array<string, mixed> $data, bool $asRow = false)
 * @method static void call(ServiceMethods $method, Data|array<string, mixed> $data, bool $as_row = false)
 * @method static null|PlcResponse getResponse()
 * @method static null|ServiceMethods lastMethod()
 * @method static array<string, mixed> toArray()
 * @method static Collection<string, mixed> toCollection()
 * @method static Data toData(string $dataClass)
 * @method static Data toObject()
 */
class LaravelPostPlc extends Facade
{
    protected static $cached = false;

    /**
     * Replace the PLC transport with a fake that records every call, in the
     * spirit of Http::fake(). $response is what every call returns (an array
     * or object), or a callable that receives the method and payload.
     *
     * Clients the container built before resolve the transport for every
     * call, so they use the fake as well. A transport passed explicitly to
     * new LaravelPostPlc(transport: ...) is not replaced.
     *
     * @param  array<array-key, mixed>|object|callable|null  $response
     */
    public static function fake(array|object|callable|null $response = null): FakePlcTransport
    {
        $fake = new FakePlcTransport;

        if (is_callable($response) && ! is_array($response)) {
            $fake->using($response);
        } elseif ($response !== null) {
            $fake->responding($response);
        }

        $app = static::getFacadeApplication();

        if ($app === null) {
            throw new RuntimeException('LaravelPostPlc::fake() needs a Laravel application: the facade has none.');
        }

        $app->instance(PlcTransport::class, $fake);

        foreach ([
            \AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc::class,
            AllowedServicesResolver::class,
            ReturnShipmentFactory::class,
            ReturnLabelService::class,
            PostPlcShippingAdapter::class,
        ] as $abstract) {
            $app->forgetInstance($abstract);
        }

        static::clearResolvedInstance(static::getFacadeAccessor());

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return \AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc::class;
    }
}
