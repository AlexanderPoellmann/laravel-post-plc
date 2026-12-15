<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed;

use Carbon\CarbonImmutable;

/**
 * One Event of a tracking feed file. The properties have the names of the XML
 * elements, in the order of the schema (TrackingEventV2.xsd). An empty element
 * is null.
 *
 * The codes are strings as Austrian Post sends them. ShipmentState holds step
 * codes and ParcelEventReasonCode holds reason codes: these are two code sets,
 * even where the letters are the same.
 */
final readonly class TrackingFeedEvent
{
    /**
     * @param  array<string, ?string>  $extra  elements the schema does not list, by name
     */
    public function __construct(
        /** Austrian Post's ID of the event. The schema makes it optional. */
        public ?int $ParcelEventId,
        /** The current parcel number. */
        public string $IdentCode,
        /** The original parcel number. */
        public ?string $ReferenceIdentCode,
        /** The number of the referenced parcel, such as the return parcel of a PLC shipment. */
        public ?string $ReferencedParcelIdentCode,
        /** The parcel reference. */
        public ?string $ColliRefNr,
        public ?string $CustomerNumber,
        /** The shipment number; for a PLC shipment, the Number sent to PLC. */
        public ?string $CustomerShipmentNr,
        /** The shipment reference. */
        public ?string $ShpRefNr,
        /** The cost center. */
        public ?string $CostCenterRefNr,
        /** The alternative reference. */
        public ?string $AlternativeRefNr,
        /** When the event happened. Without an offset, the time is read in post-plc.timezone. */
        public CarbonImmutable $EventTimestamp,
        /** The country, as a two-letter code. */
        public ?string $EventCountry,
        public ?string $EventPostalCode,
        public ?string $EventCity,
        /** Identifies the Austrian Post location. */
        public ?string $BranchKey,
        public string $ParcelEventTypeCode,
        public string $ParcelEventReasonCode,
        /** A step code, such as AV or ZU. Not a reason code: do not map one onto the other. */
        public ?string $ShipmentState,
        /** The weight as written in the file, such as "2.050"; the documentation names no unit. */
        public ?string $Weight,
        /** The recipient's name, when it was recorded on delivery. */
        public ?string $ConsigneeName,
        public ?string $Remark,
        public ?string $SAPOrderNr,
        public ?string $SAPInvoiceNr,
        private array $extra = [],
    ) {}

    /**
     * A key that is the same for every copy of this event, for skipping
     * events that were already stored.
     *
     * - With a ParcelEventId, the key is that ID, such as "2000000001".
     * - Without one, it is a SHA-256 hash (64 hexadecimal characters) of
     *   IdentCode, EventTimestamp, ParcelEventTypeCode and
     *   ParcelEventReasonCode. The timestamp enters as its local date and time
     *   with microseconds, so "20:50:38" and "20:50:38.000" give the same key,
     *   independent of post-plc.timezone.
     *
     * The two forms cannot collide: an ID has at most 20 characters.
     */
    public function dedupeKey(): string
    {
        if ($this->ParcelEventId !== null) {
            return (string) $this->ParcelEventId;
        }

        return hash('sha256', implode("\n", [
            $this->IdentCode,
            $this->EventTimestamp->format('Y-m-d\TH:i:s.u'),
            $this->ParcelEventTypeCode,
            $this->ParcelEventReasonCode,
        ]));
    }

    /**
     * Elements of the Event that the schema does not list, by element name,
     * with their text; an empty element is null. A name that occurs more than
     * once gets its position from the second occurrence on: "Name[2]".
     *
     * @return array<string, ?string>
     */
    public function extra(): array
    {
        return $this->extra;
    }
}
