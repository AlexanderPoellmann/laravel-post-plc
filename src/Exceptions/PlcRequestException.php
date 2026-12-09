<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Exceptions;

use AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use RuntimeException;
use SoapFault;
use Throwable;

/**
 * A PLC call did not return a usable answer: Post answered with an
 * errorCode, or the SOAP call failed (a SoapFault, with the fault as the
 * previous exception). $outcome says whether Post may still have carried
 * out the request; see mayHaveCreatedShipment().
 */
final class PlcRequestException extends RuntimeException
{
    /**
     * @param  PlcResponse|null  $response  Post's answer, when it answered with an errorCode
     * @param  string|null  $requestXml  the SOAP request of a failed call, when tracing is enabled
     * @param  string|null  $responseXml  the SOAP response of a failed call, when tracing is enabled
     * @param  PlcCallOutcome  $outcome  NotSent: safe to resend; Rejected: fix and resend; Unknown: look it up in PLC first
     */
    public function __construct(
        public readonly ServiceMethods $method,
        public readonly string $errorCode,
        public readonly ?string $errorMessage,
        public readonly ?PlcResponse $response = null,
        ?Throwable $previous = null,
        public readonly ?string $requestXml = null,
        public readonly ?string $responseXml = null,
        public readonly PlcCallOutcome $outcome = PlcCallOutcome::Rejected,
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
        PlcCallOutcome $outcome = PlcCallOutcome::Unknown,
    ): self {
        return new self(
            method: $method,
            errorCode: $fault->faultcode ?? 'SoapFault',
            errorMessage: $fault->faultstring,
            previous: $fault,
            requestXml: $requestXml,
            responseXml: $responseXml,
            outcome: $outcome,
        );
    }

    /**
     * Post answered with an errorCode. When the answer also carries tracking
     * codes or shipment documents, the shipment may exist, so the outcome is
     * Unknown; otherwise Post rejected the request.
     */
    public static function fromErrorAnswer(PlcResponse $response, string $errorCode, ?string $errorMessage): self
    {
        $trackingCodes = $response->trackingCodes();
        $hasDocuments = self::hasShipmentDocuments($response);

        if ($trackingCodes === [] && ! $hasDocuments) {
            return new self($response->method, $errorCode, $errorMessage, $response);
        }

        $exception = new self($response->method, $errorCode, $errorMessage, $response, outcome: PlcCallOutcome::Unknown);

        $evidence = array_filter([
            $trackingCodes === [] ? null : 'tracking codes '.implode(', ', $trackingCodes),
            $hasDocuments ? 'shipment documents' : null,
        ]);

        // Never include label data here: the message is meant to be logged.
        $exception->message = sprintf(
            '%s returned errorCode %s (%s) together with %s; the shipment may exist. Look it up in PLC before sending it again; $exception->response holds the complete answer.',
            $response->method->value,
            $errorCode,
            $errorMessage ?? 'no error message',
            implode(' and ', $evidence),
        );

        return $exception;
    }

    /** Whether the call creates shipments and Post may have carried it out. */
    public function mayHaveCreatedShipment(): bool
    {
        return $this->method->createsShipment() && $this->outcome === PlcCallOutcome::Unknown;
    }

    private static function hasShipmentDocuments(PlcResponse $response): bool
    {
        try {
            $documents = $response->toArray()['shipmentDocuments'] ?? null;
        } catch (Throwable) {
            return false;
        }

        return $documents !== null && $documents !== '' && $documents !== [];
    }
}
