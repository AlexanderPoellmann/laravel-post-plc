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
 * A PLC call did not return a usable answer: Post answered with an
 * errorCode, or the SOAP call failed (a SoapFault, with the fault as the
 * previous exception). $outcome says whether Post may still have carried
 * out the request; see isSafeToResend(), mayHaveChangedState() and
 * mayHaveCreatedShipment().
 */
final class PlcRequestException extends RuntimeException
{
    /**
     * The errorCode of an empty answer to an operation that creates no
     * shipment. It is set by the package, not by Post: see emptyResponse().
     */
    public const string EMPTY_RESPONSE = 'EmptyResponse';

    /** The advice of an Unknown message for an operation that only reads from Post. */
    private const string READ_ONLY_ADVICE = 'The request only reads from PLC and can be resent.';

    /** The advice of an Unknown message for an operation that changes state at Post. */
    private const string LOOK_UP_ADVICE = 'look it up in PLC before resending it.';

    private const string UNKNOWN_ERROR = 'Unknown PLC error';

    /**
     * @param  PlcResponse|null  $response  Post's answer, when it answered with an errorCode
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
     * Post answered with an errorCode. When the answer also carries tracking
     * codes or shipment documents, the shipment may exist, so the outcome is
     * Unknown; otherwise Post rejected the request.
     *
     * Without $errorCode and $errorMessage, they are read from the answer's
     * errorCode and errorMessage.
     *
     * @throws InvalidArgumentException when no $errorCode is given and the answer carries none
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
     * Post answered an operation that creates no shipment with an empty body.
     * The answer says nothing about what Post did, so the outcome is Unknown.
     * $response carries a null result and the raw answer, even without tracing.
     *
     * @param  ?string  $responseXml  the raw answer, when tracing is enabled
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
     * Whether the same request can be sent again as it is, without being
     * carried out twice: Post never received it (NotSent), or the operation
     * only reads from Post and its outcome is Unknown. False after Rejected,
     * because Post refused the request and needs a corrected one.
     */
    public function isSafeToResend(): bool
    {
        return $this->outcome === PlcCallOutcome::NotSent
            || ($this->outcome === PlcCallOutcome::Unknown && $this->method->isReadOnly());
    }

    /**
     * Whether Post may have carried out a request that changes state there:
     * a shipment, a pickup order, an end-of-day closing, a cancellation. Look
     * it up in PLC before sending it again.
     */
    public function mayHaveChangedState(): bool
    {
        return $this->outcome === PlcCallOutcome::Unknown && ! $this->method->isReadOnly();
    }

    /** Whether the call creates shipments and Post may have carried it out; implies mayHaveChangedState(). */
    public function mayHaveCreatedShipment(): bool
    {
        return $this->method->createsShipment() && $this->outcome === PlcCallOutcome::Unknown;
    }

    /** A non-empty scalar of the answer's top level, as a string; null when it is missing or cannot be read. */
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
