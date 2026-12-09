<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Exceptions;

use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use RuntimeException;
use Throwable;

/**
 * Post answered a shipment-creating request, but its answer could not be
 * decoded, was empty, or could not be turned into DTOs or labels. Recover the
 * label and tracking codes from $response; do not simply retry.
 *
 * - The answer was decoded and carries tracking codes ($response->result is
 *   set, $trackingCodes is not empty): Post accepted the request and the
 *   shipment exists. Retrying creates a duplicate.
 * - The answer carries no tracking code, or SoapClient could not decode it
 *   ($response->result is null, $response->responseXml holds the raw answer):
 *   the shipment may exist. Look it up in PLC before sending it again.
 * - The decoded answer carries an errorCode: the shipment may exist, and the
 *   label in pdfData may be Post's error label. Check the errorCode first.
 */
final class PlcResponseException extends RuntimeException
{
    /** Longer values, or other characters, are not quoted in the message. */
    private const string QUOTABLE_ERROR_CODE = '/^[A-Za-z0-9#._-]{1,32}$/';

    /** The operation, the same as $response->method. */
    public readonly ServiceMethods $method;

    /**
     * @param  PlcResponse  $response  Post's complete answer; $response->result (or, if it could not be decoded, $response->responseXml) holds the label data
     * @param  list<string>  $trackingCodes  every tracking code found in the answer, best effort
     */
    public function __construct(
        public readonly PlcResponse $response,
        public readonly array $trackingCodes,
        ?Throwable $previous = null,
    ) {
        $this->method = $response->method;

        // Never include the previous message or a response value other than a
        // short errorCode here: both can contain label data.
        $cause = $previous === null ? '' : ' ('.$previous::class.')';
        $codes = $trackingCodes === [] ? 'none found' : implode(', ', $trackingCodes);
        $errorCode = self::errorCode($response->result);

        if ($response->result === null) {
            $message = sprintf(
                'PLC responded to %s, but the response could not be decoded%s. The shipment may exist: look it up in PLC before resending it. Tracking codes: %s. %s',
                $response->method->value,
                $cause,
                $codes,
                match ($response->responseXml) {
                    null => 'The raw response was not kept.',
                    '' => 'The response was empty.',
                    default => '$exception->response->responseXml holds the raw response, including the label if there is one.',
                },
            );
        } elseif ($trackingCodes === [] || $errorCode !== null) {
            // Without a tracking code, or next to an errorCode, the answer does not prove the shipment exists.
            $message = sprintf(
                'PLC responded to %s, but the response could not be read%s. The shipment may exist: look it up in PLC before resending it. Tracking codes: %s. $exception->response->result holds the decoded response.',
                $response->method->value,
                $cause,
                $codes,
            );
        } else {
            $message = sprintf(
                'PLC accepted %s, but the response could not be read%s. The shipment exists: do not resend it. Tracking codes: %s. Use $exception->response to recover the label ($exception->response->result holds the decoded response).',
                $response->method->value,
                $cause,
                $codes,
            );
        }

        parent::__construct($message.self::errorCodeNote($errorCode), 0, $previous);
    }

    public static function unreadable(PlcResponse $response, Throwable $previous): self
    {
        return new self($response, $response->trackingCodes(), $previous);
    }

    /**
     * A decoded response to a shipment-creating call without an errorCode and
     * without a tracking code: it is not a created shipment, but it may stand
     * for one.
     */
    public static function withoutTrackingCode(PlcResponse $response): self
    {
        $exception = new self($response, $response->trackingCodes());

        $exception->message = sprintf(
            'PLC responded to %s without a tracking code. The shipment may exist: look it up in PLC before resending it. $exception->response->result holds the decoded response.',
            $response->method->value,
        ).self::errorCodeNote(self::errorCode($response->result));

        return $exception;
    }

    /**
     * Run $read on a response. When the operation creates a shipment, anything
     * $read throws becomes a PlcResponseException that carries the response.
     * Other operations are not wrapped.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     *
     * @throws self
     */
    public static function guard(PlcResponse $response, callable $read): mixed
    {
        if (! $response->method->createsShipment()) {
            return $read();
        }

        try {
            return $read();
        } catch (PlcResponseException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw self::unreadable($response, $exception);
        }
    }

    /** The non-empty errorCode at the top of a decoded answer, or null. Never throws. */
    private static function errorCode(mixed $result): ?string
    {
        $errorCode = match (true) {
            is_array($result) => $result['errorCode'] ?? null,
            is_object($result) => get_object_vars($result)['errorCode'] ?? null,
            default => null,
        };

        return is_string($errorCode) && trim($errorCode) !== '' ? trim($errorCode) : null;
    }

    private static function errorCodeNote(?string $errorCode): string
    {
        if ($errorCode === null) {
            return '';
        }

        return preg_match(self::QUOTABLE_ERROR_CODE, $errorCode) === 1
            ? sprintf(' The response carries errorCode [%s]: check it before using pdfData.', $errorCode)
            : ' The response carries an errorCode that is not shown here: check it before using pdfData.';
    }
}
