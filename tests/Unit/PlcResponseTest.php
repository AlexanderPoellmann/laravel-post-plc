<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;

function plcResponse(mixed $result, ServiceMethods $method = ServiceMethods::ImportShipment): PlcResponse
{
    return new PlcResponse($method, TEST_LOCATION, $result);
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

it('normalizes the result with toArray()', function (): void {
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

    expect($exception->getMessage())->toBe('PLC accepted ImportShipment, but the response could not be read (RuntimeException). The shipment exists: do not resend it. Tracking codes: 1000000000000000000001. Use $exception->response to recover the label ($exception->response->result holds the decoded response).')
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

it('reads the tracking codes from the response XML when the result has none', function (string $kind, array $expected): void {
    $sample = (string) file_get_contents(dirname(__DIR__).'/Fixtures/plc/samples/result.txt');
    $xml = match ($kind) {
        'complete' => $sample,
        'undecodable' => (string) preg_replace('#<NumberTypeID>213</NumberTypeID>#', '<NumberTypeID>X13</NumberTypeID>', $sample, 1),
        // Cut inside the second code: only the first ColloCodeList is complete.
        'truncated' => substr($sample, 0, (int) strpos($sample, '1000000500113240') + 8),
        'other prefixes' => '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><p:R xmlns:p="http://post.ondot.at"><p:ColloCodeList><p:ColloCodeRow><p:Code> CC000000001AT </p:Code></p:ColloCodeRow><p:ColloCodeRow><p:Code>CC000000001AT</p:Code></p:ColloCodeRow></p:ColloCodeList><p:Code>OUTSIDE</p:Code></p:R></soap:Body></soap:Envelope>',
        'html' => '<html><body><h1>Service Unavailable</h1></body></html>',
        'not XML' => 'Service Unavailable',
    };

    $response = new PlcResponse(ServiceMethods::ImportShipment, TEST_LOCATION, null, null, $xml);

    expect($response->trackingCodes())->toBe($expected);
})->with([
    'complete' => ['complete', ['1000000500113230110301', '1000000500113240110308']],
    'undecodable' => ['undecodable', ['1000000500113230110301', '1000000500113240110308']],
    'truncated' => ['truncated', ['1000000500113230110301']],
    'other prefixes' => ['other prefixes', ['CC000000001AT']],
    'html' => ['html', []],
    'not XML' => ['not XML', []],
]);

it('prefers the tracking codes of the result over the response XML', function (): void {
    $response = new PlcResponse(
        ServiceMethods::ImportShipment,
        TEST_LOCATION,
        ['ColloCodeList' => ['ColloCodeRow' => [['Code' => 'FROM-RESULT']]]],
        null,
        '<ColloCodeList><ColloCodeRow><Code>FROM-XML</Code></ColloCodeRow></ColloCodeList>',
    );

    expect($response->trackingCodes())->toBe(['FROM-RESULT']);
});

it('visits an object shared across the response only once', function (): void {
    $node = (object) ['ColloCodeList' => (object) ['ColloCodeRow' => (object) ['Code' => 'SHARED-0001']]];

    // 2^24 paths without the visited set: several seconds instead of milliseconds.
    for ($level = 0; $level < 24; $level++) {
        $node = (object) ['a' => $node, 'b' => $node];
    }

    $started = microtime(true);

    expect(plcResponse($node)->trackingCodes())->toBe(['SHARED-0001'])
        ->and(microtime(true) - $started)->toBeLessThan(1.0);

    $shallow = (object) ['ColloCodeList' => (object) ['ColloCodeRow' => (object) ['Code' => 'SHARED-0002']]];
    $shallow = (object) ['a' => $shallow, 'b' => $shallow, 'c' => (object) ['ColloCodeList' => ['ColloCodeRow' => ['Code' => 'OTHER-0001']]]];

    expect(plcResponse($shallow)->trackingCodes())->toBe(['SHARED-0002', 'OTHER-0001']);
});

it('points to the raw response XML when the response could not be decoded', function (): void {
    $response = new PlcResponse(ServiceMethods::ImportShipment, TEST_LOCATION, null, null, '<html/>');

    expect(PlcResponseException::unreadable($response, new SoapFault('VersionMismatch', 'Wrong Version'))->getMessage())
        ->toBe('PLC responded to ImportShipment, but the response could not be decoded (SoapFault). The shipment may exist: look it up in PLC before resending it. Tracking codes: none found. $exception->response->responseXml holds the raw response, including the label if there is one.');
});

it('names the tracking codes of an undecodable response and says when no raw response was kept', function (): void {
    $withCodes = new PlcResponse(
        ServiceMethods::CompleteGroupageShipment,
        TEST_LOCATION,
        null,
        null,
        '<ColloCodeList><ColloCodeRow><Code>1000000000000000000001</Code></ColloCodeRow></ColloCodeList><labelData>JVBERi0xLjQK',
    );
    $withoutXml = new PlcResponse(ServiceMethods::ImportShipment, TEST_LOCATION, null);

    expect(PlcResponseException::unreadable($withCodes, new SoapFault('Client', 'looks like we got no XML document'))->getMessage())
        ->toBe('PLC responded to CompleteGroupageShipment, but the response could not be decoded (SoapFault). The shipment may exist: look it up in PLC before resending it. Tracking codes: 1000000000000000000001. $exception->response->responseXml holds the raw response, including the label if there is one.')
        ->and(new PlcResponseException($withoutXml, [])->getMessage())
        ->toBe('PLC responded to ImportShipment, but the response could not be decoded. The shipment may exist: look it up in PLC before resending it. Tracking codes: none found. The raw response was not kept.')
        ->not->toContain('The shipment exists');
});

it('says that the shipment may exist when a decoded response carries no tracking code', function (mixed $result): void {
    $exception = PlcResponseException::withoutTrackingCode(plcResponse($result));

    expect($exception->getMessage())
        ->toBe('PLC responded to ImportShipment without a tracking code. The shipment may exist: look it up in PLC before resending it. $exception->response->result holds the decoded response.')
        ->and($exception->trackingCodes)->toBe([])
        ->and($exception->getPrevious())->toBeNull();
})->with([
    'empty object' => [new stdClass],
    'parcels without codes' => [['ImportShipmentResult' => ['ColloRow' => [['ColloCodeList' => null]]], 'pdfData' => 'JVBERi0xLjQK']],
    'blank errorCode' => [['ImportShipmentResult' => null, 'errorCode' => ' ']],
]);

it('names the errorCode of a decoded response and never calls the shipment certain next to it', function (array|object $result, string $message): void {
    $exception = PlcResponseException::unreadable(plcResponse($result), new UnexpectedValueException('Weight 1,2'));

    expect($exception->getMessage())->toBe($message)
        ->not->toContain('The shipment exists')
        ->not->toContain('JVBERi0xLjQK');
})->with([
    'without tracking codes' => [
        ['ImportShipmentResult' => ['ColloRow' => [['Weight' => '1,2']]], 'errorCode' => 'SN#10035', 'pdfData' => 'JVBERi0xLjQK'],
        'PLC responded to ImportShipment, but the response could not be read (UnexpectedValueException). The shipment may exist: look it up in PLC before resending it. Tracking codes: none found. $exception->response->result holds the decoded response. The response carries errorCode [SN#10035]: check it before using pdfData.',
    ],
    'with tracking codes' => [
        ['ImportShipmentResult' => ['ColloRow' => [['ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000001']]]]]], 'errorCode' => 'SN#10047', 'pdfData' => 'JVBERi0xLjQK'],
        'PLC responded to ImportShipment, but the response could not be read (UnexpectedValueException). The shipment may exist: look it up in PLC before resending it. Tracking codes: 1000000000000000000001. $exception->response->result holds the decoded response. The response carries errorCode [SN#10047]: check it before using pdfData.',
    ],
    'an errorCode that is not a code' => [
        (object) ['ImportShipmentResult' => null, 'errorCode' => 'JVBERi0xLjQK JVBERi0xLjQK JVBERi0xLjQK'],
        'PLC responded to ImportShipment, but the response could not be read (UnexpectedValueException). The shipment may exist: look it up in PLC before resending it. Tracking codes: none found. $exception->response->result holds the decoded response. The response carries an errorCode that is not shown here: check it before using pdfData.',
    ],
]);
