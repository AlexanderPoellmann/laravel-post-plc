<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Enums;

/**
 * Post's return options ("Rücksendeoption"), sent as ReturnOptionID.
 *
 * Option 4 "Umleiten zu Adresse" is still in Post's list, but Post's
 * changelog 1.7 removed it, so it has no case.
 */
enum ReturnOptions: int
{
    /** Sofort zurück zum Absender. */
    case Instant = 1;

    /** Zurück zum Absender nach … Tagen: the days go in ReturnDays. */
    case AfterDays = 2;

    /** Als verfallen behandeln. */
    case Obsolete = 3;
}
