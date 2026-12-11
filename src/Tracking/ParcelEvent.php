<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking;

use AlexanderPoellmann\LaravelPostPlc\Casts\PlcDecimalCast;
use AlexanderPoellmann\LaravelPostPlc\Casts\TrackingDateTimeCast;
use AlexanderPoellmann\LaravelPostPlc\Transformers\TrackingDateTimeTransformer;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;

/** One event of a parcel (ParcelEventResponse). */
class ParcelEvent extends TrackingData
{
    public function __construct(
        /** The country, as a two-letter ISO code. */
        public readonly ?string $EventCountry,
        public readonly ?string $EventLocation,
        public readonly ?string $EventPostalCode,
        #[WithCast(TrackingDateTimeCast::class)]
        #[WithTransformer(TrackingDateTimeTransformer::class)]
        public readonly CarbonImmutable $EventTimestamp,
        /** The code of the event. */
        public readonly ?string $ParcelEventReasonCode,
        /** The German description. */
        public readonly ?string $ParcelEventReasonDescription,
        /** The English description. */
        public readonly ?string $ParcelEventReasonDescriptionEn,
        public readonly ?string $ParcelEventTypeCode,
        /** Not always the IconCode of a TrackingStep: do not match events to steps by it. */
        public readonly ?string $TrackingState,
        /** The recipient's name, when it was recorded on delivery. */
        public readonly ?string $ConsigneeName,
        public readonly ?string $Remark,
        /** Identifies the Austrian Post location; filled only for some events. */
        public readonly ?string $BranchKey,
        /** The postcode of the place where the parcel is held for pickup. */
        public readonly ?string $Depository,
        /** The end of the storage period. */
        #[WithCast(TrackingDateTimeCast::class)]
        #[WithTransformer(TrackingDateTimeTransformer::class)]
        public readonly ?CarbonImmutable $EndOfStorageDate,
        public readonly ?string $PickupCode,
        /** The cash-on-delivery amount. */
        #[WithCast(PlcDecimalCast::class)]
        public readonly ?float $Amount,
        /** The URL of the notification page. */
        public readonly ?string $PickupLink,
    ) {}
}
