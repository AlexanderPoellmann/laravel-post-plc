<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\DataTransferObjects;

use Spatie\LaravelData\Data;

/** Post's answer to ImportPickupOrderBusiness (ImportPickupOrderBusinessResponse). */
class ImportPickupOrderBusinessResult extends Data
{
    public function __construct(
        public readonly ?string $ImportPickupOrderBusinessResult,
        public readonly ?string $errorCode,
        public readonly ?string $errorMessage,
    ) {}
}
