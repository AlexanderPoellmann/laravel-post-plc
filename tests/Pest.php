<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
use AlexanderPoellmann\LaravelPostPlc\Tests\TestCase;
use PHPUnit\Framework\AssertionFailedError;

uses(TestCase::class)->in('Feature', 'Contract', 'Unit/PlcDateTimeTest.php');

/** The fictional credentials of the test configuration, at the top level and in testConfiguration(). */
const TEST_CLIENT_ID = '123456';

const TEST_ORG_UNIT_ID = '654321';

const TEST_ORG_UNIT_GUID = '00000000-0000-0000-0000-000000000001';

const TEST_IDENTIFIER = 'PLC Tests';

/** The fictional credentials of a second profile, configured as store-b. */
const STORE_B_CREDENTIALS = [
    'client_id' => '223456',
    'org_unit_id' => '754321',
    'org_unit_guid' => '00000000-0000-0000-0000-000000000002',
];

/** A service address that no request reaches. */
const TEST_LOCATION = 'https://plc.invalid';

const TEST_SANDBOX_LOCATION = 'https://sandbox.invalid';

const SHIPMENT_CREATING_OPERATIONS = [
    'ImportShipment',
    'ImportShipmentAndGenerateBarcode',
    'ImportShipmentReturnImage',
    'ImportShipmentForce',
    'CompleteGroupageShipment',
];

const READ_ONLY_OPERATIONS = ['GetAllowedServicesForCountry', 'GetAvailableTimeWindowsForPickupOrder'];

/** A configuration with the fictional test credentials; named arguments replace single values. */
function testConfiguration(
    ?string $identifier = TEST_IDENTIFIER,
    string $clientId = TEST_CLIENT_ID,
    string $orgUnitId = TEST_ORG_UNIT_ID,
    string $orgUnitGuid = TEST_ORG_UNIT_GUID,
    bool $sandbox = false,
    string $productionEndpoint = TEST_LOCATION,
    string $sandboxEndpoint = TEST_SANDBOX_LOCATION,
    ?string $profile = null,
): PlcConfiguration {
    return new PlcConfiguration($identifier, $clientId, $orgUnitId, $orgUnitGuid, $sandbox, $productionEndpoint, $sandboxEndpoint, $profile);
}

/**
 * The operations $filter accepts (every operation without one), as dataset
 * rows keyed by operation name.
 *
 * @param  (Closure(ServiceMethods): bool)|null  $filter
 * @return array<string, array{ServiceMethods}>
 */
function operations(?Closure $filter = null): array
{
    $rows = [];

    foreach (ServiceMethods::cases() as $method) {
        if ($filter === null || $filter($method)) {
            $rows[$method->value] = [$method];
        }
    }

    return $rows;
}

/**
 * Run $call, which must throw a $class, and return what it threw.
 *
 * @template T of Throwable
 *
 * @param  class-string<T>  $class
 * @return T
 */
function expectThrown(string $class, Closure $call): Throwable
{
    try {
        $call();
    } catch (Throwable $exception) {
        if ($exception instanceof $class) {
            return $exception;
        }

        throw $exception;
    }

    throw new AssertionFailedError(sprintf('Expected a %s.', $class));
}

function expectPlcRequestException(Closure $call): PlcRequestException
{
    return expectThrown(PlcRequestException::class, $call);
}

function expectPlcResponseException(Closure $call): PlcResponseException
{
    return expectThrown(PlcResponseException::class, $call);
}

/**
 * Assert that $build throws InvalidPlcConfiguration with this message, and
 * that the message does not contain $value, which may be a credential.
 */
function expectInvalidConfiguration(Closure $build, string $message, ?string $value = null): void
{
    $exception = expectThrown(InvalidPlcConfiguration::class, $build);

    expect($exception->getMessage())->toBe($message);

    if ($value !== null) {
        expect($exception->getMessage())->not->toContain($value);
    }
}
