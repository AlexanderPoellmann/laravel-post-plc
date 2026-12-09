<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Transport;

use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;

final readonly class DefaultSoapClientFactory implements SoapClientFactory
{
    public function __construct(
        private int $connectTimeout = 10,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            connectTimeout: (int) config('post-plc.soap.connect_timeout', 10),
        );
    }

    public function make(string $wsdl, string $location): PlcSoapClient
    {
        return new PlcSoapClient($wsdl, $this->options($location, $wsdl));
    }

    /**
     * The SoapClient options for a service address.
     *
     * @param  string|null  $wsdl  the WSDL the client loads; null is the bundled one
     * @return array<string, mixed>
     */
    public function options(string $location, ?string $wsdl = null): array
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
