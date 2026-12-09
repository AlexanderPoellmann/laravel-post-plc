<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Enums;

/**
 * What a failed PLC call means for the operation it carried.
 */
enum PlcCallOutcome: string
{
    /** Post never received a complete request: it is safe to send it again. */
    case NotSent = 'not_sent';

    /** Post answered and did not carry out the request: fix the cause and send it again. */
    case Rejected = 'rejected';

    /**
     * Post may have carried out the request: look it up in PLC before sending
     * it again. A read-only operation can be sent again; see
     * PlcRequestException::isSafeToResend().
     */
    case Unknown = 'unknown';
}
