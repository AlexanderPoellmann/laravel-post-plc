<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking;

use AlexanderPoellmann\LaravelPostPlc\Casts\TrackingDateTimeCast;
use AlexanderPoellmann\LaravelPostPlc\Transformers\TrackingDateTimeTransformer;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;

/** A tracked shipment with all its parcels (the response of GetParcelDetail). */
class ShipmentTracking extends TrackingData
{
    protected const array OPTIONAL_LISTS = ['SapOrderNr', 'SapInvoiceNr'];

    /**
     * @param  list<string>  $SapOrderNr
     * @param  list<string>  $SapInvoiceNr
     * @param  list<TrackedParcel>  $Parcels
     */
    public function __construct(
        /** Austrian Post's customer ID ("Kunden-ID") the shipment was booked under; not post-plc.identifier. */
        public readonly ?string $CustomerIdentCode,
        /** The shipment number; for a PLC shipment, the Number sent to PLC. */
        public readonly ?string $CustomerShipmentNr,
        /** The shipment reference. */
        public readonly ?string $ShpRefNr,
        /** The cost center. */
        public readonly ?string $CostCenterRefNr,
        /** The alternative reference. */
        public readonly ?string $AlternativeRefNr,
        /** The expected delivery day. */
        #[WithCast(TrackingDateTimeCast::class)]
        #[WithTransformer(TrackingDateTimeTransformer::class)]
        public readonly ?CarbonImmutable $DeliveryDay,
        /** The start of the expected delivery window, a TimeSpan such as 09:00:00. */
        public readonly ?string $DeliveryTimeFrameFrom,
        /** The end of the expected delivery window, a TimeSpan such as 12:00:00. */
        public readonly ?string $DeliveryTimeFrameTo,
        public readonly ?string $ProductName,
        /** The SAP numbers of acceptance and delivery, when they exist already. */
        public readonly array $SapOrderNr,
        /** The SAP invoice numbers of acceptance and delivery, when they exist already. */
        public readonly array $SapInvoiceNr,
        #[DataCollectionOf(TrackedParcel::class)]
        public readonly array $Parcels,
    ) {}

    /** The parcel with this IdentCode; null when the shipment has none. */
    public function parcel(string $identCode): ?TrackedParcel
    {
        foreach ($this->Parcels as $parcel) {
            if ($parcel->IdentCode === $identCode) {
                return $parcel;
            }
        }

        return null;
    }
}
