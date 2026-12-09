<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\DataTransferObjects;

use AlexanderPoellmann\LaravelPostPlc\Casts\SoapCollectionCast;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/** Post's answer to CancelShipments (CancelShipmentsResponse): one result per CancelShipmentRow sent. */
class CancelShipmentsResult extends Data
{
    /** @param  DataCollection<int, CancelShipmentResult>|null  $CancelShipmentsResult */
    public function __construct(
        #[WithCast(SoapCollectionCast::class, 'CancelShipmentResult')]
        #[DataCollectionOf(CancelShipmentResult::class)]
        public readonly ?DataCollection $CancelShipmentsResult,
    ) {}
}
