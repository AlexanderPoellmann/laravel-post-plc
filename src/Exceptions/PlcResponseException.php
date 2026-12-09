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

    /**
     * @param  PlcResponse  $response  Post's complete answer; $response->result (or, if it could not be decoded, $response->responseXml) holds the label data
     * @param  list<string>  $trackingCodes  every tracking code found in the answer, best effort
     */
    public function __construct(
        public readonly ServiceMethods $method,
        public readonly PlcResponse $response,
        public readonly array $trackingCodes,
        ?Throwable $previous = null,
    ) {
        // Never include the previous message or a response value other than a
        // short errorCode here: both can contain label data.
        $cause = $previous === null ? '' : ' ('.$previous::class.')';
        $codes = $trackingCodes === [] ? 'none found' : implode(', ', $trackingCodes);
        $errorCode = self::errorCode($response->result);

        if ($response->result === null) {
            $message = sprintf(
                'Post answered %s, but the answer could not be decoded%s. The shipment may exist: look it up in PLC before sending it again. Tracking codes: %s. %s',
                $method->value,
                $cause,
                $codes,
                match ($response->responseXml) {
                    null => 'The raw answer was not kept.',
                    '' => 'The answer was empty.',
                    default => '$exception->response->responseXml holds the raw answer, including the label if there is one.',
                },
            );
        } elseif ($trackingCodes === [] || $errorCode !== null) {
            // Without a tracking code, or next to an errorCode, the answer does not prove the shipment exists.
            $message = sprintf(
                'Post answered %s, but the response could not be read%s. The shipment may exist: look it up in PLC before sending it again. Tracking codes: %s. $exception->response->result holds the raw response.',
                $method->value,
                $cause,
                $codes,
            );
        } else {
            $message = sprintf(
                'Post accepted %s, but the response could not be read%s. The shipment exists; do not retry. Tracking codes: %s. Use $exception->response to recover the label ($exception->response->result holds the raw response).',
                $method->value,
                $cause,
                $codes,
            );
        }

        if ($errorCode !== null) {
            $message .= sprintf(
                ' Post answered errorCode %s; check it before using pdfData.',
                preg_match(self::QUOTABLE_ERROR_CODE, $errorCode) === 1 ? $errorCode : '(not shown)',
            );
        }

        parent::__construct($message, 0, $previous);
    }

    public static function unreadable(PlcResponse $response, Throwable $previous): self
    {
        return new self($response->method, $response, $response->trackingCodes(), $previous);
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
}
