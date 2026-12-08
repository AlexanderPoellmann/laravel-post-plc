<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Transport;

use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use SoapClient;

final readonly class DefaultSoapClientFactory implements SoapClientFactory
{
    public function __construct(
        private int $connectTimeout = 10,
        private bool $trace = false,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            connectTimeout: (int) config('post-plc.soap.connect_timeout', 10),
            trace: (bool) config('post-plc.soap.trace', false),
        );
    }

    public function make(string $wsdl, string $location): SoapClient
    {
        return new SoapClient($wsdl, $this->options($location));
    }

    /**
     * The SoapClient options for a service address.
     *
     * @return array<string, mixed>
     */
    public function options(string $location): array
    {
        return [
            'location' => $location,
            'soap_version' => SOAP_1_1,
            'exceptions' => true,
            'encoding' => 'UTF-8',
            // A list with one item is returned as a one-element array, not as the item itself.
            'features' => SOAP_SINGLE_ELEMENT_ARRAYS,
            'cache_wsdl' => WSDL_CACHE_BOTH,
            'connection_timeout' => $this->connectTimeout,
            'keep_alive' => true,
            'trace' => $this->trace,
        ];
    }
}
