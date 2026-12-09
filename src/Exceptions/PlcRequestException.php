<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Exceptions;

use AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use InvalidArgumentException;
use RuntimeException;
use SoapFault;
use Throwable;

/**
 * A PLC call failed: PLC responded with an errorCode or an empty body, or the
 * SOAP call failed (a SoapFault, with the fault as the previous exception).
 * $outcome says whether PLC may have carried out the request; see
 * isSafeToResend(), mayHaveChangedState() and mayHaveCreatedShipment().
 */
final class PlcRequestException extends RuntimeException
{
    /**
     * The errorCode of an empty response to an operation that creates no
     * shipment. The package sets it, not PLC: see emptyResponse().
     */
    public const string EMPTY_RESPONSE = 'EmptyResponse';

    /** Advice appended to an Unknown message for a read-only operation. */
    private const string READ_ONLY_ADVICE = 'The request only reads from PLC and can be resent.';

    /** Advice appended to an Unknown message for an operation that changes state in PLC. */
    private const string LOOK_UP_ADVICE = 'look it up in PLC before resending it.';

    private const string UNKNOWN_ERROR = 'Unknown PLC error';

    /**
     * @param  PlcResponse|null  $response  the response, when PLC responded with an errorCode or an empty body
     * @param  ?string  $requestXml  the SOAP request of a failed call, when tracing is enabled
     * @param  ?string  $responseXml  the SOAP response of a failed call, when tracing is enabled
     * @param  PlcCallOutcome  $outcome  NotSent: safe to resend; Rejected: fix and resend; Unknown: look it up in PLC first, unless the operation is read-only
     */
    public function __construct(
        public readonly ServiceMethods $method,
        public readonly string $errorCode,
        public readonly ?string $errorMessage,
        public readonly ?PlcResponse $response = null,
        ?Throwable $previous = null,
        public readonly ?string $requestXml = null,
        public readonly ?string $responseXml = null,
        public readonly PlcCallOutcome $outcome = PlcCallOutcome::Unknown,
    ) {
        parent::__construct(
            sprintf('%s failed [%s]: %s', $method->value, $errorCode, $errorMessage ?? self::UNKNOWN_ERROR),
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
     * PLC responded with an errorCode. The outcome is Rejected, or Unknown when
     * the response also carries tracking codes or shipment documents, because
     * the shipment may then exist.
     *
     * A null $errorCode or $errorMessage is read from the response.
     *
     * @throws InvalidArgumentException when no $errorCode is given and the response carries none
     */
    public static function fromErrorResponse(PlcResponse $response, ?string $errorCode = null, ?string $errorMessage = null): self
    {
        $errorCode ??= self::responseValue($response, 'errorCode');
        $errorMessage ??= self::responseValue($response, 'errorMessage');

        if ($errorCode === null) {
            throw new InvalidArgumentException(sprintf('The response to %s carries no errorCode.', $response->method->value));
        }

        $trackingCodes = $response->trackingCodes();
        $hasDocuments = self::hasShipmentDocuments($response);

        if ($trackingCodes === [] && ! $hasDocuments) {
            return new self($response->method, $errorCode, $errorMessage, $response, outcome: PlcCallOutcome::Rejected);
        }

        $exception = new self($response->method, $errorCode, $errorMessage, $response, outcome: PlcCallOutcome::Unknown);

        $evidence = array_filter([
            $trackingCodes === [] ? null : 'tracking codes '.implode(', ', $trackingCodes),
            $hasDocuments ? 'shipment documents' : null,
        ]);

        // Never include label data here: the message is meant to be logged.
        $exception->message = sprintf(
            '%s failed [%s]: %s. The response also carries %s. %s $exception->response holds the complete response.',
            $response->method->value,
            $errorCode,
            rtrim($errorMessage ?? self::UNKNOWN_ERROR, '.'),
            implode(' and ', $evidence),
            $response->method->isReadOnly()
                ? self::READ_ONLY_ADVICE
                : 'The shipment may exist: '.self::LOOK_UP_ADVICE,
        );

        return $exception;
    }

    /**
     * PLC responded to an operation that creates no shipment with an empty
     * body, which says nothing about what PLC did, so the outcome is Unknown.
     * $response carries a null result and the raw response, also without
     * tracing.
     *
     * @param  ?string  $responseXml  the raw response, when tracing is enabled
     */
    public static function emptyResponse(PlcResponse $response, ?string $responseXml = null, ?Throwable $previous = null): self
    {
        $exception = new self(
            method: $response->method,
            errorCode: self::EMPTY_RESPONSE,
            errorMessage: 'PLC responded with an empty body.',
            response: $response,
            previous: $previous,
            requestXml: $response->requestXml,
            responseXml: $responseXml,
            outcome: PlcCallOutcome::Unknown,
        );

        $exception->message = sprintf(
            '%s failed [%s]: PLC responded with an empty body. %s',
            $response->method->value,
            self::EMPTY_RESPONSE,
            $response->method->isReadOnly()
                ? self::READ_ONLY_ADVICE
                : 'PLC may have carried out the request: '.self::LOOK_UP_ADVICE,
        );

        return $exception;
    }

    /**
     * Whether the same request can be resent as it is without being carried
     * out twice: NotSent, or Unknown on a read-only operation. False after
     * Rejected: correct the request first.
     */
    public function isSafeToResend(): bool
    {
        return $this->outcome === PlcCallOutcome::NotSent
            || ($this->outcome === PlcCallOutcome::Unknown && $this->method->isReadOnly());
    }

    /**
     * Whether PLC may have carried out a request that changes state there,
     * such as a shipment, a pickup order, an end-of-day closing or a
     * cancellation: Unknown on an operation that is not read-only. Look it up
     * in PLC before resending.
     */
    public function mayHaveChangedState(): bool
    {
        return $this->outcome === PlcCallOutcome::Unknown && ! $this->method->isReadOnly();
    }

    /** mayHaveChangedState() for an operation that creates shipments. */
    public function mayHaveCreatedShipment(): bool
    {
        return $this->method->createsShipment() && $this->outcome === PlcCallOutcome::Unknown;
    }

    /** A non-empty scalar at the top of the response, as a string; null when it is missing or cannot be read. */
    private static function responseValue(PlcResponse $response, string $key): ?string
    {
        try {
            $value = $response->toArray()[$key] ?? null;
        } catch (Throwable) {
            return null;
        }

        return is_scalar($value) && trim((string) $value) !== '' ? (string) $value : null;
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
