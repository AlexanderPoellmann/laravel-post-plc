<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\DataTransferObjects;

use Spatie\LaravelData\Data;

/** Post's answer to PerformEndOfDay (PerformEndOfDayResponse). */
class PerformEndOfDayResult extends Data
{
    public function __construct(
        public readonly ?string $PerformEndOfDayResult,
        public readonly ?string $errorCode,
        public readonly ?string $errorMessage,
    ) {}
}
