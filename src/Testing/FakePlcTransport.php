<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Testing;

use AlexanderPoellmann\LaravelPostPlc\Contracts\PlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use Closure;
use LogicException;
use PHPUnit\Framework\Assert;
use Throwable;

/**
 * A PlcTransport for application tests: it records every call and answers
 * with configured responses instead of contacting Post.
 *
 * A response is what SoapClient would return, as an array or object, for
 * example ['ImportShipmentResult' => [...], 'pdfData' => '...']. Without one,
 * every call is answered with []. The shipping adapter and ReturnLabelService
 * treat an answer without a tracking code as a shipment that may exist, so a
 * faked shipment-creating call needs an answer with one.
 */
final class FakePlcTransport implements PlcTransport
{
    /** @var list<array{location: string, method: ServiceMethods, payload: array<string, mixed>}> */
    public array $calls = [];

    /** @var Closure(ServiceMethods, array<string, mixed>): mixed */
    private Closure $responder;

    /** @param  array<array-key, mixed>|object  $response */
    public function __construct(array|object $response = [])
    {
        $this->responding($response);
    }

    /**
     * Answer every call with the same response.
     *
     * @param  array<array-key, mixed>|object  $response
     */
    public function responding(array|object $response): self
    {
        $this->responder = static fn (): array|object => $response;

        return $this;
    }

    /**
     * Answer the calls in order with these responses. An exception in the
     * sequence is thrown instead. A call after the last response throws a
     * LogicException.
     *
     * @param  array<array-key, mixed>|object  ...$responses
     */
    public function sequence(array|object ...$responses): self
    {
        $responses = array_values($responses);

        $this->responder = static function (ServiceMethods $method) use (&$responses): array|object {
            if ($responses === []) {
                throw new LogicException(sprintf('The fake PLC transport has no response left for %s.', $method->value));
            }

            return array_shift($responses);
        };

        return $this;
    }

    /**
     * Compute each response. The handler receives the method and payload and
     * returns an array, an object or a PlcResponse, or throws.
     *
     * @param  callable(ServiceMethods, array<string, mixed>): mixed  $handler
     */
    public function using(callable $handler): self
    {
        $this->responder = Closure::fromCallable($handler);

        return $this;
    }

    /** Throw this exception on every call, as the real transport does when a call fails. */
    public function failing(PlcRequestException $exception): self
    {
        $this->responder = static fn (): never => throw $exception;

        return $this;
    }

    public function call(string $location, ServiceMethods $method, array $payload): PlcResponse
    {
        $this->calls[] = ['location' => $location, 'method' => $method, 'payload' => $payload];

        $result = ($this->responder)($method, $payload);

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result instanceof PlcResponse
            ? $result
            : new PlcResponse($method, $location, $result);
    }

    /**
     * Assert that at least one call was sent to $method, and, with
     * $payloadCheck, that the check returns true for one of their payloads.
     *
     * @param  (callable(array<string, mixed>): bool)|null  $payloadCheck
     */
    public function assertSent(ServiceMethods $method, ?callable $payloadCheck = null): void
    {
        $matching = array_filter($this->calls, static fn (array $call): bool => $call['method'] === $method);

        Assert::assertNotEmpty($matching, sprintf('No PLC %s call was sent.', $method->value));

        if ($payloadCheck === null) {
            return;
        }

        $matched = false;

        foreach ($matching as $call) {
            if ($payloadCheck($call['payload']) === true) {
                $matched = true;

                break;
            }
        }

        Assert::assertTrue($matched, sprintf('No PLC %s call matched the payload check.', $method->value));
    }

    public function assertSentCount(int $count): void
    {
        Assert::assertCount($count, $this->calls, sprintf('Expected %d PLC calls, %d were sent.', $count, count($this->calls)));
    }

    public function assertNothingSent(): void
    {
        Assert::assertSame([], $this->calls, sprintf('Expected no PLC calls, %d were sent.', count($this->calls)));
    }
}
