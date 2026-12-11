<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking;

/** One progress step of a parcel (IconDescriptionResponse). */
class TrackingStep extends TrackingData
{
    public function __construct(
        /** The step code, such as AN. Events do not always have the code of their step as TrackingState. */
        public readonly string $IconCode,
        /** Whether the step is active ("Aktivierungsstatus"). */
        public readonly bool $IconStatus,
        /** The position of the step ("Sortierreihenfolge"). */
        public readonly int $IconOrder,
    ) {}
}
