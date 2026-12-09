<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Enums;

/**
 * The return options ("Rücksendeoption"), sent as ReturnOptionID.
 *
 * Option 4 "Umleiten zu Adresse" is still in the PLC mapping file, but the
 * PLC changelog 1.7 removed it, so it has no case.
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
