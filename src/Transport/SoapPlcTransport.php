<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Transport;

use AlexanderPoellmann\LaravelPostPlc\Contracts\PlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use SoapClient;
use SoapFault;

final class SoapPlcTransport implements PlcTransport
{
    /** @var array<string, SoapClient> */
    private array $clients = [];

    /**
     * @param  string|null  $wsdl  a local path or URL; null uses the WSDL bundled with the package
     * @param  int  $timeout  seconds to wait for Post's response; 0 keeps PHP's default_socket_timeout
     * @param  bool  $trace  whether responses and exceptions carry the request and response XML
     */
    public function __construct(
        private readonly SoapClientFactory $factory = new DefaultSoapClientFactory,
        private readonly ?string $wsdl = null,
        private readonly int $timeout = 60,
        private readonly bool $trace = false,
    ) {}

    public static function fromConfig(?SoapClientFactory $factory = null): self
    {
        $wsdl = config('post-plc.soap.wsdl');

        return new self(
            factory: $factory ?? DefaultSoapClientFactory::fromConfig(),
            wsdl: is_string($wsdl) && $wsdl !== '' ? $wsdl : null,
            timeout: (int) config('post-plc.soap.timeout', 60),
            trace: (bool) config('post-plc.soap.trace', false),
        );
    }

    public static function bundledWsdl(): string
    {
        return dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'wsdl'.DIRECTORY_SEPARATOR.'ShippingService.wsdl';
    }

    public function wsdl(): string
    {
        return $this->wsdl !== null && $this->wsdl !== '' ? $this->wsdl : self::bundledWsdl();
    }

    public function call(string $location, ServiceMethods $method, array $payload): PlcResponse
    {
        $previousTimeout = $this->timeout > 0 ? ini_get('default_socket_timeout') : false;

        if ($previousTimeout !== false) {
            ini_set('default_socket_timeout', (string) $this->timeout);
        }

        try {
            // Creating the client loads the WSDL, which can fault as well.
            try {
                $client = $this->client($location);
            } catch (SoapFault $fault) {
                throw PlcRequestException::fromSoapFault($method, $fault);
            }

            try {
                $result = $client->__soapCall($method->value, [$payload]);
            } catch (SoapFault $fault) {
                throw PlcRequestException::fromSoapFault(
                    $method,
                    $fault,
                    $this->trace ? $client->__getLastRequest() : null,
                    $this->trace ? $client->__getLastResponse() : null,
                );
            }
        } finally {
            if ($previousTimeout !== false) {
                ini_set('default_socket_timeout', $previousTimeout);
            }
        }

        return new PlcResponse(
            method: $method,
            location: $location,
            result: $result,
            requestXml: $this->trace ? $client->__getLastRequest() : null,
            responseXml: $this->trace ? $client->__getLastResponse() : null,
        );
    }

    private function client(string $location): SoapClient
    {
        $wsdl = $this->wsdl();

        return $this->clients[$wsdl."\n".$location] ??= $this->factory->make($wsdl, $location);
    }
}
