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

/** The operations that only read from Post, listed here so that the test does not reuse isReadOnly(). */
const READ_ONLY_OPERATIONS = ['GetAllowedServicesForCountry', 'GetAvailableTimeWindowsForPickupOrder'];

it('says whether a request is safe to resend and whether it may have changed state', function (ServiceMethods $method, PlcCallOutcome $outcome): void {
    $exception = new PlcRequestException($method, 'CODE', 'message', outcome: $outcome);
    $readOnly = in_array($method->value, READ_ONLY_OPERATIONS, true);

    // NotSent: send it again; Unknown: send it again if read-only, else look it up in PLC; Rejected: correct it first.
    [$safe, $changed] = match ($outcome) {
        PlcCallOutcome::NotSent => [true, false],
        PlcCallOutcome::Unknown => [$readOnly, ! $readOnly],
        PlcCallOutcome::Rejected => [false, false],
    };

    expect($exception->isSafeToResend())->toBe($safe)
        ->and($exception->mayHaveChangedState())->toBe($changed)
        // At most one of the two holds, and neither holds exactly after Rejected.
        ->and($exception->isSafeToResend() && $exception->mayHaveChangedState())->toBeFalse()
        ->and(! $exception->isSafeToResend() && ! $exception->mayHaveChangedState())->toBe($outcome === PlcCallOutcome::Rejected)
        // A shipment is a change of state at Post.
        ->and(! $exception->mayHaveCreatedShipment() || $exception->mayHaveChangedState())->toBeTrue();
})->with(ServiceMethods::cases())->with(PlcCallOutcome::cases());

it('covers all fourteen operations and both read-only ones', function (): void {
    expect(ServiceMethods::cases())->toHaveCount(14)
        ->and(array_values(array_map(
            static fn (ServiceMethods $method): string => $method->value,
            array_filter(ServiceMethods::cases(), static fn (ServiceMethods $method): bool => $method->isReadOnly()),
        )))->toBe(READ_ONLY_OPERATIONS);
});

it('says that a read-only request with tracking codes in an error answer can be sent again', function (): void {
    $response = new PlcResponse(ServiceMethods::GetAllowedServicesForCountry, 'https://plc.invalid', [
        'ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000111']]],
        'errorCode' => 'SN#99999',
        'errorMessage' => 'Fehler',
    ]);

    $exception = PlcRequestException::fromErrorAnswer($response);

    expect($exception->outcome)->toBe(PlcCallOutcome::Unknown)
        ->and($exception->isSafeToResend())->toBeTrue()
        ->and($exception->mayHaveChangedState())->toBeFalse()
        ->and($exception->getMessage())->toBe('GetAllowedServicesForCountry returned errorCode SN#99999 (Fehler) together with tracking codes 1000000000000000000111. The request only reads from Post and can be sent again. $exception->response holds the complete answer.');
});

it('keeps the look-it-up advice for an error answer with tracking codes to an operation that changes state', function (): void {
    $response = new PlcResponse(ServiceMethods::ImportShipment, 'https://plc.invalid', [
        'ColloCodeList' => ['ColloCodeRow' => [['Code' => '1000000000000000000111']]],
        'errorCode' => 'SN#99999',
        'errorMessage' => 'Fehler',
    ]);

    expect(PlcRequestException::fromErrorAnswer($response)->getMessage())
        ->toBe('ImportShipment returned errorCode SN#99999 (Fehler) together with tracking codes 1000000000000000000111; the shipment may exist. Look it up in PLC before sending it again; $exception->response holds the complete answer.');
});
