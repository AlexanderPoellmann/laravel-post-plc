<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Exceptions;

use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use RuntimeException;
use Throwable;

/**
 * Post answered a shipment-creating request, but its answer could not be
 * decoded or turned into DTOs or labels. The shipment exists: retrying
 * creates a duplicate. Recover the label and tracking codes from $response
 * instead. When SoapClient could not decode the answer at all,
 * $response->result is null and $response->responseXml holds the raw answer.
 */
final class PlcResponseException extends RuntimeException
{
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
        // Never include the previous message or any response value here: both
        // can contain label data.
        parent::__construct(sprintf(
            'Post accepted %s, but the response could not be read%s. The shipment exists; do not retry. Tracking codes: %s. Use $exception->response to recover the label (%s).',
            $method->value,
            $previous === null ? '' : ' ('.$previous::class.')',
            $trackingCodes === [] ? 'none found' : implode(', ', $trackingCodes),
            $response->result === null && $response->responseXml !== null
                ? '$exception->response->responseXml holds the raw response, which could not be decoded'
                : '$exception->response->result holds the raw response',
        ), 0, $previous);
    }

    public static function unreadable(PlcResponse $response, Throwable $previous): self
    {
        return new self($response->method, $response, $response->trackingCodes(), $previous);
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
