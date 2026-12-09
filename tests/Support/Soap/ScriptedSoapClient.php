<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap;

use Closure;
use SoapClient;

/**
 * A SoapClient in non-WSDL mode that answers __soapCall() from a closure and
 * records every call, for testing the transport without a WSDL or network.
 */
final class ScriptedSoapClient extends SoapClient
{
    /** @var list<array{function: string, arguments: array<mixed>, socketTimeout: string|false}> */
    public array $calls = [];

    public ?string $lastRequest = null;

    public ?string $lastResponse = null;

    /** @param  Closure(string, array<mixed>): mixed  $respond */
    public function __construct(private readonly Closure $respond)
    {
        parent::__construct(null, ['location' => 'http://127.0.0.1:9/', 'uri' => 'http://post.ondot.at']);
    }

    public static function returning(mixed $result): self
    {
        return new self(static fn (): mixed => $result);
    }

    public function __soapCall(string $name, array $args, ?array $options = null, $inputHeaders = null, &$outputHeaders = null): mixed
    {
        $this->calls[] = ['function' => $name, 'arguments' => $args, 'socketTimeout' => ini_get('default_socket_timeout')];
        $this->lastRequest = "<request>{$name}</request>";
        $this->lastResponse = "<response>{$name}</response>";

        return ($this->respond)($name, $args);
    }

    public function __getLastRequest(): ?string
    {
        return $this->lastRequest;
    }

    public function __getLastResponse(): ?string
    {
        return $this->lastResponse;
    }
}
