<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking;

use AlexanderPoellmann\LaravelPostPlc\Casts\PlcDecimalCast;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\WithCast;

/** One parcel of a tracked shipment (ParcelResponse). */
class TrackedParcel extends TrackingData
{
    protected const array OPTIONAL_LISTS = ['IconDescriptionList', 'ParcelEvents'];

    /** @var list<ParcelEvent> sorted by EventTimestamp, oldest first */
    #[DataCollectionOf(ParcelEvent::class)]
    public readonly array $ParcelEvents;

    /**
     * @param  list<TrackingStep>  $IconDescriptionList  in the order of the response; see steps()
     * @param  list<ParcelEvent>  $ParcelEvents  in any order
     */
    public function __construct(
        /** The current parcel number. */
        public readonly string $IdentCode,
        /** The original parcel number. */
        public readonly ?string $ReferenceIdentCode,
        /** The number of the referenced parcel: the IdentCode of the return parcel. */
        public readonly ?string $ReferencedParcelIdentCode,
        /** The parcel reference. */
        public readonly ?string $ColliRefNr,
        #[DataCollectionOf(TrackingStep::class)]
        public readonly array $IconDescriptionList,
        #[WithCast(PlcDecimalCast::class)]
        public readonly ?float $Weight,
        array $ParcelEvents,
    ) {
        usort($ParcelEvents, static fn (ParcelEvent $a, ParcelEvent $b): int => $a->EventTimestamp <=> $b->EventTimestamp);

        $this->ParcelEvents = $ParcelEvents;
    }

    /** The event with the latest EventTimestamp; null without events. */
    public function latestEvent(): ?ParcelEvent
    {
        return $this->ParcelEvents === [] ? null : $this->ParcelEvents[count($this->ParcelEvents) - 1];
    }

    /** @return list<TrackingStep> IconDescriptionList sorted by IconOrder */
    public function steps(): array
    {
        $steps = $this->IconDescriptionList;
        usort($steps, static fn (TrackingStep $a, TrackingStep $b): int => $a->IconOrder <=> $b->IconOrder);

        return $steps;
    }

    /** The last of steps() whose IconStatus is true; null when there is none. */
    public function reachedStep(): ?TrackingStep
    {
        $reached = null;

        foreach ($this->steps() as $step) {
            $reached = $step->IconStatus ? $step : $reached;
        }

        return $reached;
    }
}
