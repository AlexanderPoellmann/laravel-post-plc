<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Exceptions;

use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use RuntimeException;
use SoapFault;
use Throwable;

/**
 * Post did not carry out the request: it answered with an errorCode, or the
 * SOAP call failed (a SoapFault, with the fault as the previous exception).
 */
final class PlcRequestException extends RuntimeException
{
    /**
     * @param  PlcResponse|null  $response  Post's answer, when it answered with an errorCode
     * @param  string|null  $requestXml  the SOAP request of a failed call, when tracing is enabled
     * @param  string|null  $responseXml  the SOAP response of a failed call, when tracing is enabled
     */
    public function __construct(
        public readonly ServiceMethods $method,
        public readonly string $errorCode,
        public readonly ?string $errorMessage,
        public readonly ?PlcResponse $response = null,
        ?Throwable $previous = null,
        public readonly ?string $requestXml = null,
        public readonly ?string $responseXml = null,
    ) {
        parent::__construct(
            sprintf('%s failed [%s]: %s', $method->value, $errorCode, $errorMessage ?? 'Unknown PLC error'),
            0,
            $previous,
        );
    }

    public static function fromSoapFault(
        ServiceMethods $method,
        SoapFault $fault,
        ?string $requestXml = null,
        ?string $responseXml = null,
    ): self {
        return new self(
            method: $method,
            errorCode: $fault->faultcode ?? 'SoapFault',
            errorMessage: $fault->faultstring,
            previous: $fault,
            requestXml: $requestXml,
            responseXml: $responseXml,
        );
    }
}
