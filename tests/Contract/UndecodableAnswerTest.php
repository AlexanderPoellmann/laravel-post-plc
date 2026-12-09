<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PrinterRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\Requests\CompleteGroupageShipmentRequest;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ShipmentGroupageCompletionRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\LabelSizes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PaperLayouts;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterEncoding;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterLanguages;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnLabelService;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnShipmentFactory;
use AlexanderPoellmann\LaravelPostPlc\Shipping\PostPlcShippingAdapter;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\ShipmentFixtures;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\CapturingSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\ContractData;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\PlcSoapFake;
use AlexanderPoellmann\Shipping\Data\Address;
use AlexanderPoellmann\Shipping\Data\Parcel;
use AlexanderPoellmann\Shipping\Data\Shipment;

/**
 * Post's ImportShipment sample, changed so that SoapClient cannot decode it.
 * $operation renames the response elements for another operation.
 */
function undecodableAnswer(string $kind, string $operation = 'ImportShipment'): string
{
    $sample = (string) file_get_contents(CapturingSoapClient::fixtures().'/samples/result.txt');
    $sample = str_replace(['ImportShipmentResponse', 'ImportShipmentResult'], [$operation.'Response', $operation.'Result'], $sample);

    return match ($kind) {
        // A type Post's schema does not allow in one ColloCodeRow.
        'int-violation' => (string) preg_replace('#<NumberTypeID>213</NumberTypeID>#', '<NumberTypeID>X13</NumberTypeID>', $sample, 1),
        // What a proxy or firewall answers instead of Post.
        'html' => '<html><head><title>Service Unavailable</title></head><body><h1>Service Unavailable</h1></body></html>',
        // The connection ended after 80 % of the answer.
        'truncated' => substr($sample, 0, (int) (strlen($sample) * 0.8)),
    };
}

dataset('undecodable answers', [
    'int-violation' => ['int-violation', ['1000000500113230110301', '1000000500113240110308']],
    'html' => ['html', []],
    'truncated' => ['truncated', ['1000000500113230110301', '1000000500113240110308']],
]);

/** @param list<string> $trackingCodes */
function expectUndecodableAnswer(Closure $call, ServiceMethods $method, string $body, array $trackingCodes): void
{
    try {
        $call();
        test()->fail('Expected a PlcResponseException.');
    } catch (PlcResponseException $exception) {
        expect($exception->method)->toBe($method)
            ->and($exception->trackingCodes)->toBe($trackingCodes)
            ->and($exception->response->result)->toBeNull()
            ->and($exception->response->responseXml)->toBe($body)
            ->and($exception->response->requestXml)->toBeNull()
            ->and($exception->response->location)->toBe('https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure')
            ->and($exception->getPrevious())->toBeInstanceOf(SoapFault::class)
            ->and($exception->getMessage())->not->toContain('JVBERi0xLjQK')
            // SoapClient could not decode the answer, so whether Post created the shipment is not known.
            ->and($exception->getMessage())->toContain("Post answered {$method->value}, but the answer could not be decoded (SoapFault). The shipment may exist: look it up in PLC before sending it again.")
            ->and($exception->getMessage())->not->toContain('The shipment exists');
    }
}

it('keeps an answer SoapClient cannot decode in the shipping adapter', function (string $kind, array $trackingCodes): void {
    $body = undecodableAnswer($kind);
    $soap = PlcSoapFake::install()->respondWith($body);

    expectUndecodableAnswer(fn () => app(PostPlcShippingAdapter::class)
        ->forProduct(PostProductCodes::PaketOesterreich)
        ->createShipment(new Shipment(
            sender: new Address('Musterabsender GmbH', 'Musterstraße', '1010', 'Wien', 'AT', houseNumber: '1', email: 'versand@example.com'),
            recipient: new Address('Musterempfänger', 'Musterstraße', '1030', 'Wien', 'AT', houseNumber: '2', phone: '+43 1 0000000'),
            parcels: [new Parcel(17000), new Parcel(5000)],
            reference: 'ORDER-1',
        )), ServiceMethods::ImportShipment, $body, $trackingCodes);

    expect($soap->requests)->toHaveCount(1);
})->with('undecodable answers');

it('keeps an answer SoapClient cannot decode in request() before toObject() is reached', function (string $kind, array $trackingCodes): void {
    $body = undecodableAnswer($kind);
    PlcSoapFake::install()->respondWith($body);
    $client = app(LaravelPostPlc::class);

    expectUndecodableAnswer(function () use ($client): void {
        $client->request(ServiceMethods::ImportShipment, ContractData::minimalShipment(), asRow: true);
        $client->toObject();
    }, ServiceMethods::ImportShipment, $body, $trackingCodes);

    expect($client->getResponse())->toBeNull();
})->with('undecodable answers');

it('keeps an answer SoapClient cannot decode in createLabel()', function (string $kind, array $trackingCodes): void {
    $body = undecodableAnswer($kind);
    PlcSoapFake::install()->respondWith($body);
    $shipment = app(ReturnShipmentFactory::class)->fromAddresses(ShipmentFixtures::address('AT', true), ShipmentFixtures::address('AT', true));

    expectUndecodableAnswer(fn () => app(ReturnLabelService::class)->createLabel($shipment), ServiceMethods::ImportShipment, $body, $trackingCodes);
})->with('undecodable answers');

it('keeps an answer SoapClient cannot decode in createQr()', function (string $kind, array $trackingCodes): void {
    $body = undecodableAnswer($kind, 'ImportShipmentAndGenerateBarcode');
    PlcSoapFake::install()->respondWith($body);
    $shipment = app(ReturnShipmentFactory::class)->fromAddresses(ShipmentFixtures::address('AT', true), ShipmentFixtures::address('AT', true));

    expectUndecodableAnswer(fn () => app(ReturnLabelService::class)->createQr($shipment), ServiceMethods::ImportShipmentAndGenerateBarcode, $body, $trackingCodes);
})->with('undecodable answers');

it('keeps an answer SoapClient cannot decode in request() for CompleteGroupageShipment', function (string $kind, array $trackingCodes): void {
    $answer = (string) file_get_contents(CapturingSoapClient::fixtures().'/responses/CompleteGroupageShipment.single.xml');
    $body = match ($kind) {
        'int-violation' => str_replace('<NumberTypeID>213</NumberTypeID>', '<NumberTypeID>X13</NumberTypeID>', $answer),
        'html' => undecodableAnswer('html'),
        'truncated' => substr($answer, 0, (int) (strlen($answer) * 0.8)),
    };
    PlcSoapFake::install()->respondWith($body);
    $client = app(LaravelPostPlc::class);
    $configuration = $client->configuration();

    expectUndecodableAnswer(fn () => $client->request(ServiceMethods::CompleteGroupageShipment, new CompleteGroupageShipmentRequest(
        clientID: $configuration->clientId,
        orgUnitID: $configuration->orgUnitId,
        orgUnitGuid: $configuration->orgUnitGuid,
        row: new ShipmentGroupageCompletionRow('DE', PostProductCodes::PaketPremiumInternational, new PrinterRow(
            LanguageID: PrinterLanguages::PDF,
            LabelFormatID: LabelSizes::LONG,
            PaperLayoutID: PaperLayouts::A5T,
            Encoding: PrinterEncoding::UTF,
        )),
    )), ServiceMethods::CompleteGroupageShipment, $body, $trackingCodes);
})->with([
    'int-violation' => ['int-violation', ['1000000000000000000031']],
    'html' => ['html', []],
    'truncated' => ['truncated', ['1000000000000000000031']],
]);

it('carries the request XML of an undecodable answer only when tracing is enabled', function (): void {
    config()->set('post-plc.soap.trace', true);
    $body = undecodableAnswer('int-violation');
    $soap = PlcSoapFake::install()->respondWith($body);

    try {
        app(LaravelPostPlc::class)->request(ServiceMethods::ImportShipment, ContractData::minimalShipment(), asRow: true);
        test()->fail('Expected a PlcResponseException.');
    } catch (PlcResponseException $exception) {
        expect($exception->response->requestXml)->toBe($soap->lastRequest()['xml'])
            ->and($exception->response->responseXml)->toBe($body);
    }
});
