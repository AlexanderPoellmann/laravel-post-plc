<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\DataTransferObjects;

use Spatie\LaravelData\Data;

/** Post's answer to ImportAddress (ImportAddressResponse): only errorCode and errorMessage. */
class ImportAddressResult extends Data
{
    public function __construct(
        public readonly ?string $errorCode,
        public readonly ?string $errorMessage,
    ) {}
}
