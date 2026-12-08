<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Transport;

use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Support\PayloadNormalizer;

/**
 * Post's answer to one PLC operation, as SoapClient returned it.
 */
final readonly class PlcResponse
{
    /**
     * @param  string  $location  the service address the request was sent to
     * @param  mixed  $result  what SoapClient returned, usually a stdClass tree
     * @param  string|null  $requestXml  the SOAP request, when tracing is enabled
     * @param  string|null  $responseXml  the SOAP response, when tracing is enabled
     */
    public function __construct(
        public ServiceMethods $method,
        public string $location,
        public mixed $result,
        public ?string $requestXml = null,
        public ?string $responseXml = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return PayloadNormalizer::response($this->result);
    }
}
