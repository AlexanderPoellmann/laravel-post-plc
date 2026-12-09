<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Transport;

use AlexanderPoellmann\LaravelPostPlc\Configuration\ConfigValue;
use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;

final readonly class DefaultSoapClientFactory implements SoapClientFactory
{
    public function __construct(
        private int $connectTimeout = 10,
    ) {}

    /** @throws InvalidPlcConfiguration when post-plc.soap.connect_timeout is not a whole number of at least 1 */
    public static function fromConfig(): self
    {
        return new self(
            connectTimeout: ConfigValue::int('post-plc.soap.connect_timeout', config('post-plc.soap.connect_timeout'), 10, minimum: 1),
        );
    }

    public function make(string $wsdl, string $location): PlcSoapClient
    {
        return new PlcSoapClient($wsdl, $this->options($wsdl, $location));
    }

    /**
     * The SoapClient options for a service address, with the parameters in
     * the order of make().
     *
     * @param  ?string  $wsdl  the WSDL the client loads; null is the bundled one
     * @return array<string, mixed>
     */
    public function options(?string $wsdl, string $location): array
    {
        return [
            'location' => $location,
            'soap_version' => SOAP_1_1,
            'exceptions' => true,
            'encoding' => 'UTF-8',
            // A list with one item is returned as a one-element array, not as the item itself.
            'features' => SOAP_SINGLE_ELEMENT_ARRAYS,
            // The bundled WSDL keeps its path across package versions, so a disk cache would
            // outlive an upgrade. Parsing it locally is cheap; the memory cache ends with the worker.
            'cache_wsdl' => $wsdl === null || $wsdl === SoapPlcTransport::bundledWsdl() ? WSDL_CACHE_MEMORY : WSDL_CACHE_BOTH,
            'connection_timeout' => $this->connectTimeout,
            'keep_alive' => true,
            // Always on: the HTTP status of a failed call is only readable from the traced
            // response headers. The transport exposes the XML only when post-plc.soap.trace is set.
            'trace' => true,
        ];
    }
}
