<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap;

use AlexanderPoellmann\LaravelPostPlc\Contracts\PlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Transport\DefaultSoapClientFactory;
use SoapClient;

/**
 * The one place that wires the capturing client into the package's SOAP transport.
 * When the transport changes, only this class has to follow.
 */
final class PlcSoapFake
{
    /**
     * Bind a SoapClientFactory that hands the package's native transport a
     * CapturingSoapClient. The client is built with the options of the
     * package's default factory, and records the WSDL, location and options
     * the transport asked for.
     */
    public static function install(): CapturingSoapClient
    {
        $default = DefaultSoapClientFactory::fromConfig();
        $client = new CapturingSoapClient($default->options(CapturingSoapClient::UNREACHABLE_LOCATION));

        app()->instance(SoapClientFactory::class, new readonly class($default, $client) implements SoapClientFactory
        {
            public function __construct(
                private DefaultSoapClientFactory $default,
                private CapturingSoapClient $client,
            ) {}

            public function make(string $wsdl, string $location): SoapClient
            {
                $this->client->requestedWsdl = $wsdl;
                $this->client->requestedLocation = $location;
                $this->client->requestedOptions = $this->default->options($location, $wsdl);

                return $this->client;
            }
        });

        // The transport and the clients that hold it are resolved again with the new factory.
        app()->forgetInstance(PlcTransport::class);
        app()->forgetScopedInstances();

        return $client;
    }
}
