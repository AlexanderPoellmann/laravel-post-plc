<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\ShipmentFixtures;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\CapturingSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\ContractData;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\PlcSoapFake;

/**
 * A response to $method that SoapClient cannot decode: the PLC sample (for
 * CompleteGroupageShipment, its fixture) with an invalid NumberTypeID, cut off,
 * or replaced by an HTML page.
 */
function undecodableResponse(string $kind, ServiceMethods $method): string
{
    if ($method === ServiceMethods::CompleteGroupageShipment) {
        $response = (string) file_get_contents(CapturingSoapClient::fixtures().'/responses/CompleteGroupageShipment.single.xml');
    } else {
        $response = (string) file_get_contents(CapturingSoapClient::fixtures().'/samples/result.txt');
        $response = str_replace(['ImportShipmentResponse', 'ImportShipmentResult'], [$method->value.'Response', $method->value.'Result'], $response);
    }

    return match ($kind) {
        // A type the PLC schema does not allow in one ColloCodeRow.
        'int-violation' => (string) preg_replace('#<NumberTypeID>213</NumberTypeID>#', '<NumberTypeID>X13</NumberTypeID>', $response, 1),
        // What a proxy or firewall returns instead of PLC.
        'html' => '<html><head><title>Service Unavailable</title></head><body><h1>Service Unavailable</h1></body></html>',
        // The connection ended after 80 % of the response.
        'truncated' => substr($response, 0, (int) (strlen($response) * 0.8)),
    };
}

/** @return list<string> */
function undecodableTrackingCodes(string $kind, ServiceMethods $method): array
{
    return match (true) {
        $kind === 'html' => [],
        $method === ServiceMethods::CompleteGroupageShipment => ['1000000000000000000031'],
        default => ['1000000500113230110301', '1000000500113240110308'],
    };
}

it('keeps a response SoapClient cannot decode', function (string $entry, ServiceMethods $method, string $kind): void {
    $body = undecodableResponse($kind, $method);
    $soap = PlcSoapFake::install()->respondWith($body);

    $exception = expectPlcResponseException(ShipmentFixtures::entryPointCall($entry));

    expect($soap->requests)->toHaveCount(1)
        ->and($exception->method)->toBe($method)
        ->and($exception->trackingCodes)->toBe(undecodableTrackingCodes($kind, $method))
        ->and($exception->response->result)->toBeNull()
        ->and($exception->response->responseXml)->toBe($body)
        ->and($exception->response->requestXml)->toBeNull()
        ->and($exception->response->location)->toBe('https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure')
        ->and($exception->getPrevious())->toBeInstanceOf(SoapFault::class)
        ->and($exception->getMessage())->not->toContain('JVBERi0xLjQK')
        ->and($exception->getMessage())->toContain("PLC responded to {$method->value}, but the response could not be decoded (SoapFault). The shipment may exist: look it up in PLC before resending it.")
        ->and($exception->getMessage())->not->toContain('The shipment exists');
})->with([
    'shipping adapter' => ['adapter', ServiceMethods::ImportShipment],
    'request()' => ['request()', ServiceMethods::ImportShipment],
    'createLabel()' => ['createLabel()', ServiceMethods::ImportShipment],
    'createQr()' => ['createQr()', ServiceMethods::ImportShipmentAndGenerateBarcode],
    'request() for CompleteGroupageShipment' => ['request() for CompleteGroupageShipment', ServiceMethods::CompleteGroupageShipment],
])->with(['int-violation', 'html', 'truncated']);

it('throws from request() before toObject() is reached and keeps no response', function (): void {
    PlcSoapFake::install()->respondWith(undecodableResponse('int-violation', ServiceMethods::ImportShipment));
    $client = app(LaravelPostPlc::class);

    expectPlcResponseException(function () use ($client): void {
        $client->request(ServiceMethods::ImportShipment, ContractData::minimalShipment(), asRow: true);
        $client->toObject();
    });

    expect($client->getResponse())->toBeNull();
});

it('carries the request XML of an undecodable response only when tracing is enabled', function (): void {
    config()->set('post-plc.soap.trace', true);
    $body = undecodableResponse('int-violation', ServiceMethods::ImportShipment);
    $soap = PlcSoapFake::install()->respondWith($body);

    $exception = expectPlcResponseException(fn () => app(LaravelPostPlc::class)->request(ServiceMethods::ImportShipment, ContractData::minimalShipment(), asRow: true));

    expect($exception->response->requestXml)->toBe($soap->lastRequest()['xml'])
        ->and($exception->response->responseXml)->toBe($body);
});
