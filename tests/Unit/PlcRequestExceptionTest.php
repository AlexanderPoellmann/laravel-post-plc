<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;

it('reads errorCode and errorMessage from the answer when only the response is given', function (): void {
    $response = new PlcResponse(ServiceMethods::ImportShipmentForce, 'https://plc.invalid', [
        'errorCode' => 'SN#10069',
        'errorMessage' => 'Die Nutzung des ImportShipmentForce-Service ist für den Kunden nicht freigeschalten',
    ]);

    $exception = PlcRequestException::fromErrorAnswer($response);

    expect($exception->errorCode)->toBe('SN#10069')
        ->and($exception->errorMessage)->toBe('Die Nutzung des ImportShipmentForce-Service ist für den Kunden nicht freigeschalten')
        ->and($exception->method)->toBe(ServiceMethods::ImportShipmentForce)
        ->and($exception->response)->toBe($response)
        ->and($exception->outcome)->toBe(PlcCallOutcome::Rejected)
        ->and($exception->getMessage())->toBe('ImportShipmentForce failed [SN#10069]: Die Nutzung des ImportShipmentForce-Service ist für den Kunden nicht freigeschalten');
});

it('classifies a one-argument error answer with tracking codes as Unknown', function (): void {
    $response = new PlcResponse(ServiceMethods::ImportShipment, 'https://plc.invalid', [
        'ImportShipmentResult' => ['ColloRow' => [['ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000111', 'NumberTypeID' => 213]]]]]],
        'errorCode' => 'SN#10047',
        'errorMessage' => 'Es konnte kein korrekter Zustellfrächter ermittelt werden.',
    ]);

    $exception = PlcRequestException::fromErrorAnswer($response);

    expect($exception->errorCode)->toBe('SN#10047')
        ->and($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->getMessage())->toContain('returned errorCode SN#10047 (Es konnte kein korrekter Zustellfrächter ermittelt werden.) together with tracking codes 1000000000000000000111');
});

it('keeps the three-argument form', function (): void {
    $response = new PlcResponse(ServiceMethods::ImportShipment, 'https://plc.invalid', [
        'errorCode' => 'SN#10035',
        'errorMessage' => 'Das gewählte Produkt ist nicht korrekt.',
    ]);

    $exception = PlcRequestException::fromErrorAnswer($response, 'CUSTOM', 'Own message');

    expect($exception->errorCode)->toBe('CUSTOM')
        ->and($exception->errorMessage)->toBe('Own message')
        ->and($exception->outcome)->toBe(PlcCallOutcome::Rejected);
});

it('reads a missing errorMessage from the answer', function (): void {
    $response = new PlcResponse(ServiceMethods::ImportShipment, 'https://plc.invalid', ['errorCode' => 'SN#10035']);

    expect(PlcRequestException::fromErrorAnswer($response)->errorMessage)->toBeNull()
        ->and(PlcRequestException::fromErrorAnswer($response)->getMessage())->toBe('ImportShipment failed [SN#10035]: Unknown PLC error');
});

it('refuses an answer without errorCode when none is given', function (array $result): void {
    $response = new PlcResponse(ServiceMethods::ImportShipment, 'https://plc.invalid', $result);

    expect(fn () => PlcRequestException::fromErrorAnswer($response))
        ->toThrow(InvalidArgumentException::class, 'The answer to ImportShipment carries no errorCode.');
})->with([
    'no errorCode' => [['pdfData' => 'JVBERi0xLjQK']],
    'empty errorCode' => [['errorCode' => '', 'errorMessage' => 'text']],
]);
