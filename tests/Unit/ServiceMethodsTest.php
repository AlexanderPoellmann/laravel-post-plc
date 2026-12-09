<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;

it('says which operations create a shipment', function (ServiceMethods $method): void {
    expect($method->createsShipment())->toBe(in_array($method->value, SHIPMENT_CREATING_OPERATIONS, true));
})->with(operations());

it('says which operations only read from PLC', function (ServiceMethods $method): void {
    expect($method->isReadOnly())->toBe(in_array($method->value, READ_ONLY_OPERATIONS, true));
})->with(operations());
