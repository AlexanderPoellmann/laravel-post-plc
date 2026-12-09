<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\DataTransferObjects;

use AlexanderPoellmann\LaravelPostPlc\Casts\SoapCollectionCast;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/** Post's answer to PerformEndOfDaySelect (PerformEndOfDaySelectResponse). It has no errorCode: errors come as errorList. */
class PerformEndOfDaySelectResult extends Data
{
    /** @param  DataCollection<int, ErrorRow>|null  $errorList */
    public function __construct(
        public readonly ?string $PerformEndOfDaySelectResult,
        #[WithCast(SoapCollectionCast::class, 'ErrorRow')]
        #[DataCollectionOf(ErrorRow::class)]
        public readonly ?DataCollection $errorList,
    ) {}
}
