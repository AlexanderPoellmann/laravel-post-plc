<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Enums;

/**
 * The return routes ("Rücksendeweg"), sent as ReturnModeID.
 */
enum ReturnPaths: int
{
    /** Auf dem Land-Seeweg. */
    case LandSea = 1;

    /** Auf dem Luftweg. */
    case Air = 2;
}
