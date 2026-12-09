<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\DataTransferObjects;

use Spatie\LaravelData\Data;

/** The response to BuildGroupageShipment (BuildGroupageShipmentResponse): only errorCode and errorMessage. */
class BuildGroupageShipmentResult extends Data
{
    public function __construct(
        public readonly ?string $errorCode,
        public readonly ?string $errorMessage,
    ) {}
}
