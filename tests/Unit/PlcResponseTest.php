<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;

function plcResponse(mixed $result, ServiceMethods $method = ServiceMethods::ImportShipment): PlcResponse
{
    return new PlcResponse($method, 'https://plc.example.com/ShippingService.svc/secure', $result);
}

it('finds no tracking codes, without throwing, in responses without collo codes', function (mixed $result): void {
    expect(plcResponse($result)->trackingCodes())->toBe([]);
})->with([
    'null' => [null],
    'true' => [true],
    'integer' => [42],
    'float' => [1.5],
    'string' => ['1000000000000000000001'],
    'empty array' => [[]],
    'empty object' => [new stdClass],
    'Code outside a ColloCodeList' => [['Code' => '1000000000000000000001', 'ColloRow' => (object) ['Code' => 'X']]],
    'empty ColloCodeList' => [['ColloCodeList' => new stdClass]],
    'null ColloCodeList' => [['ColloCodeList' => null]],
    'scalar ColloCodeList' => [['ColloCodeList' => 'not a list']],
    'blank and non-scalar codes' => [['ColloCodeList' => ['ColloCodeRow' => [['Code' => ' '], ['Code' => null], ['Code' => ['x']], ['Code' => (object) []], ['Code' => 1.5]]]]],
    'unrelated shape' => [(object) ['GetAllowedServicesForCountryResult' => (object) ['CarrierServiceRow' => [(object) ['ThirdPartyID' => '45']]]]],
    'exception object' => [new RuntimeException('ColloCodeList')],
]);

it('collects every code below a ColloCodeList from any shape, in order and without duplicates', function (): void {
    $result = (object) [
        'ImportShipmentResult' => (object) ['ColloRow' => [
            (object) ['ColloCodeList' => (object) ['ColloCodeRow' => [
                (object) ['Code' => '1000000000000000000001', 'NumberTypeID' => 213],
                (object) ['Code' => ' CC000000001AT ', 'NumberTypeID' => 'broken'],
            ]]],
            ['ColloCodeList' => ['ColloCodeRow' => ['Code' => 1000000000000000002]]],
            ['ColloCodeList' => [['Code' => '1000000000000000000001']]],
        ]],
        'CompleteGroupageShipmentResult' => ['ColloCodeList' => ['ColloCodeRow' => (object) ['Code' => 'PALLET-0001']]],
        'pdfData' => 'JVBERi0xLjQK',
    ];

    expect(plcResponse($result)->trackingCodes())->toBe([
        '1000000000000000000001',
        'CC000000001AT',
        '1000000000000000002',
        'PALLET-0001',
    ]);
});

it('stops at a self-referencing response instead of looping', function (): void {
    $node = new stdClass;
    $node->ColloCodeList = (object) ['ColloCodeRow' => (object) ['Code' => 'LOOP-0001']];
    $node->self = $node;

    expect(plcResponse($node)->trackingCodes())->toBe(['LOOP-0001']);
});

it('normalises the result with toArray()', function (): void {
    expect(plcResponse((object) ['pdfData' => 'JVBERi0xLjQK', 'errorCode' => null])->toArray())
        ->toBe(['pdfData' => 'JVBERi0xLjQK', 'errorCode' => null])
        ->and(plcResponse(null)->toArray())->toBe(['value' => null]);
});

it('names the tracking codes and the recovery path but never label data', function (): void {
    $response = plcResponse([
        'ImportShipmentResult' => ['ColloRow' => [['ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000001']]]]]],
        'pdfData' => 'JVBERi0xLjQK',
        'zplLabelData' => '^XA^XZ',
    ]);

    $exception = PlcResponseException::unreadable($response, new RuntimeException('JVBERi0xLjQK ^XA^XZ'));

    expect($exception->getMessage())->toBe('Post accepted ImportShipment, but the response could not be read (RuntimeException). The shipment exists; do not retry. Tracking codes: 1000000000000000000001. Use $exception->response to recover the label ($exception->response->result holds the raw response).')
        ->and($exception->trackingCodes)->toBe(['1000000000000000000001'])
        ->and($exception->response)->toBe($response)
        ->and($exception->method)->toBe(ServiceMethods::ImportShipment);
});

it('wraps failures only for operations that create a shipment', function (): void {
    $failure = new RuntimeException('cannot read');

    expect(fn () => PlcResponseException::guard(plcResponse([]), static fn (): never => throw $failure))
        ->toThrow(PlcResponseException::class)
        ->and(fn () => PlcResponseException::guard(plcResponse([], ServiceMethods::CancelShipments), static fn (): never => throw $failure))
        ->toThrow(RuntimeException::class, 'cannot read')
        ->and(PlcResponseException::guard(plcResponse([]), static fn (): string => 'read'))->toBe('read')
        ->and(array_map(
            static fn (ServiceMethods $method): string => $method->value,
            array_values(array_filter(ServiceMethods::cases(), static fn (ServiceMethods $method): bool => $method->createsShipment())),
        ))->toBe(['ImportShipment', 'ImportShipmentAndGenerateBarcode', 'ImportShipmentReturnImage', 'ImportShipmentForce', 'CompleteGroupageShipment']);
});
