<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap;

use AlexanderPoellmann\LaravelPostPlc\Transport\DefaultSoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Transport\SoapPlcTransport;
use Closure;
use SoapFault;

/**
 * The package's PlcSoapClient on the bundled WSDL, with the default factory's
 * options, whose HTTP layer is a closure: it can throw a SoapFault as PHP's
 * HTTP layer reports one, return null, or return a response body. The response
 * headers stand in for those PHP records when tracing.
 */
final class ScriptedPlcSoapClient extends PlcSoapClient
{
    /** @var list<string> */
    public array $sent = [];

    /** @param  Closure(string): ?string  $respond  receives the request XML */
    public function __construct(
        private readonly Closure $respond,
        private readonly ?string $responseHeaders = null,
    ) {
        parent::__construct(SoapPlcTransport::bundledWsdl(), [
            ...(new DefaultSoapClientFactory)->options(null, CapturingSoapClient::UNREACHABLE_LOCATION),
            'cache_wsdl' => WSDL_CACHE_NONE,
        ]);
    }

    /** PHP's HTTP layer failed with this message (faultcode HTTP). */
    public static function failingWith(string $message, ?string $responseHeaders = null): self
    {
        return new self(static fn (): never => throw new SoapFault('HTTP', $message), $responseHeaders);
    }

    public static function responding(string $body): self
    {
        return new self(static fn (): string => $body);
    }

    public function __getLastResponseHeaders(): ?string
    {
        return $this->responseHeaders ?? parent::__getLastResponseHeaders();
    }

    protected function send(
        string $request,
        string $location,
        string $action,
        int $version,
        bool $oneWay = false,
        ?string $uriParserClass = null,
    ): ?string {
        $this->sent[] = $request;

        return ($this->respond)($request);
    }
}
