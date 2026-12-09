<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\DataTransferObjects;

use AlexanderPoellmann\LaravelPostPlc\Casts\SoapCollectionCast;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/** Post's answer to GetAllowedServicesForCountry (GetAllowedServicesForCountryResponse). */
class GetAllowedServicesForCountryResult extends Data
{
    /** @param  DataCollection<int, CarrierServiceRow>|null  $GetAllowedServicesForCountryResult */
    public function __construct(
        #[WithCast(SoapCollectionCast::class, 'CarrierServiceRow')]
        #[DataCollectionOf(CarrierServiceRow::class)]
        public readonly ?DataCollection $GetAllowedServicesForCountryResult,
        public readonly ?string $errorCode,
        public readonly ?string $errorMessage,
    ) {}
}
