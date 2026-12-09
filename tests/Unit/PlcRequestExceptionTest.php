<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;

it('reads errorCode and errorMessage from the response when only the response is given', function (): void {
    $response = new PlcResponse(ServiceMethods::ImportShipmentForce, TEST_LOCATION, [
        'errorCode' => 'SN#10069',
        'errorMessage' => 'Die Nutzung des ImportShipmentForce-Service ist für den Kunden nicht freigeschalten',
    ]);

    $exception = PlcRequestException::fromErrorResponse($response);

    expect($exception->errorCode)->toBe('SN#10069')
        ->and($exception->errorMessage)->toBe('Die Nutzung des ImportShipmentForce-Service ist für den Kunden nicht freigeschalten')
        ->and($exception->method)->toBe(ServiceMethods::ImportShipmentForce)
        ->and($exception->response)->toBe($response)
        ->and($exception->outcome)->toBe(PlcCallOutcome::Rejected)
        ->and($exception->getMessage())->toBe('ImportShipmentForce failed [SN#10069]: Die Nutzung des ImportShipmentForce-Service ist für den Kunden nicht freigeschalten');
});

it('classifies an error response with tracking codes as unknown', function (): void {
    $response = new PlcResponse(ServiceMethods::ImportShipment, TEST_LOCATION, [
        'ImportShipmentResult' => ['ColloRow' => [['ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000111', 'NumberTypeID' => 213]]]]]],
        'errorCode' => 'SN#10047',
        'errorMessage' => 'Es konnte kein korrekter Zustellfrächter ermittelt werden.',
    ]);

    $exception = PlcRequestException::fromErrorResponse($response);

    expect($exception->errorCode)->toBe('SN#10047')
        ->and($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->getMessage())->toBe('ImportShipment failed [SN#10047]: Es konnte kein korrekter Zustellfrächter ermittelt werden. The response also carries tracking codes 1000000000000000000111. The shipment may exist: look it up in PLC before resending it. $exception->response holds the complete response.');
});

it('prefers a given errorCode and errorMessage to those of the response', function (): void {
    $response = new PlcResponse(ServiceMethods::ImportShipment, TEST_LOCATION, [
        'errorCode' => 'SN#10035',
        'errorMessage' => 'Das gewählte Produkt ist nicht korrekt.',
    ]);

    $exception = PlcRequestException::fromErrorResponse($response, 'CUSTOM', 'Own message');

    expect($exception->errorCode)->toBe('CUSTOM')
        ->and($exception->errorMessage)->toBe('Own message')
        ->and($exception->outcome)->toBe(PlcCallOutcome::Rejected);
});

it('leaves errorMessage empty when the response has none', function (): void {
    $response = new PlcResponse(ServiceMethods::ImportShipment, TEST_LOCATION, ['errorCode' => 'SN#10035']);

    expect(PlcRequestException::fromErrorResponse($response)->errorMessage)->toBeNull()
        ->and(PlcRequestException::fromErrorResponse($response)->getMessage())->toBe('ImportShipment failed [SN#10035]: Unknown PLC error');
});

it('rejects a response without errorCode when none is given', function (array $result): void {
    $response = new PlcResponse(ServiceMethods::ImportShipment, TEST_LOCATION, $result);

    expect(fn () => PlcRequestException::fromErrorResponse($response))
        ->toThrow(InvalidArgumentException::class, 'The response to ImportShipment carries no errorCode.');
})->with([
    'no errorCode' => [['pdfData' => 'JVBERi0xLjQK']],
    'empty errorCode' => [['errorCode' => '', 'errorMessage' => 'text']],
]);

it('says whether a request is safe to resend and whether it may have changed state', function (ServiceMethods $method, PlcCallOutcome $outcome): void {
    $exception = new PlcRequestException($method, 'CODE', 'message', outcome: $outcome);
    $readOnly = in_array($method->value, READ_ONLY_OPERATIONS, true);

    [$safe, $changed] = match ($outcome) {
        PlcCallOutcome::NotSent => [true, false],
        PlcCallOutcome::Unknown => [$readOnly, ! $readOnly],
        PlcCallOutcome::Rejected => [false, false],
    };

    expect($exception->isSafeToResend())->toBe($safe)
        ->and($exception->mayHaveChangedState())->toBe($changed)
        ->and($exception->isSafeToResend() && $exception->mayHaveChangedState())->toBeFalse()
        ->and(! $exception->isSafeToResend() && ! $exception->mayHaveChangedState())->toBe($outcome === PlcCallOutcome::Rejected)
        ->and(! $exception->mayHaveCreatedShipment() || $exception->mayHaveChangedState())->toBeTrue();
})->with(operations())->with(PlcCallOutcome::cases());

it('defaults the outcome of an exception built by hand to unknown', function (): void {
    $exception = new PlcRequestException(ServiceMethods::ImportShipment, 'SN#10005', 'Ungültige KundenID');

    expect($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->mayHaveCreatedShipment())->toBeTrue()
        ->and((new PlcRequestException(ServiceMethods::CancelShipments, 'HTTP', 'Error Fetching http headers'))->mayHaveCreatedShipment())->toBeFalse()
        ->and((new PlcRequestException(ServiceMethods::ImportShipment, 'SN#10005', 'Ungültige KundenID', outcome: PlcCallOutcome::Rejected))->mayHaveCreatedShipment())->toBeFalse();
});

it('says that a read-only request with tracking codes in an error response can be resent', function (): void {
    $response = new PlcResponse(ServiceMethods::GetAllowedServicesForCountry, TEST_LOCATION, [
        'ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000111']]],
        'errorCode' => 'SN#99999',
        'errorMessage' => 'Fehler',
    ]);

    $exception = PlcRequestException::fromErrorResponse($response);

    expect($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->isSafeToResend())->toBeTrue()
        ->and($exception->mayHaveChangedState())->toBeFalse()
        ->and($exception->getMessage())->toBe('GetAllowedServicesForCountry failed [SN#99999]: Fehler. The response also carries tracking codes 1000000000000000000111. The request only reads from PLC and can be resent. $exception->response holds the complete response.');
});
