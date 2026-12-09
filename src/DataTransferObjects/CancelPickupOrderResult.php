<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\DataTransferObjects;

use Spatie\LaravelData\Data;

/** Post's answer to CancelPickupOrder (CancelPickupOrderResponse): only errorCode and errorMessage. */
class CancelPickupOrderResult extends Data
{
    public function __construct(
        public readonly ?string $errorCode,
        public readonly ?string $errorMessage,
    ) {}
}
