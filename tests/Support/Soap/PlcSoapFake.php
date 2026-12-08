<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap;

use SoapClient;

/**
 * The one place that wires the capturing client into the package's SOAP transport.
 * When the transport changes, only this class has to follow.
 */
final class PlcSoapFake
{
    public static function install(): CapturingSoapClient
    {
        $client = new CapturingSoapClient;

        app()->bind(SoapClient::class, static function ($app, array $parameters) use ($client): CapturingSoapClient {
            $client->requestedWsdl = isset($parameters['wsdl']) && is_string($parameters['wsdl']) ? $parameters['wsdl'] : null;

            return $client;
        });

        return $client;
    }
}
