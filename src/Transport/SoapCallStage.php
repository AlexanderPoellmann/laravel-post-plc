<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Transport;

/**
 * How far a PlcSoapClient got with the current call.
 */
enum SoapCallStage
{
    /** The request has not been handed to the HTTP layer. */
    case NotSent;

    /**
     * The HTTP layer is sending the request or waiting for the answer. A fault
     * raised in this stage is treated like Failed; the case exists to separate
     * a fault raised while the request is still being sent from one raised
     * after sending ended.
     */
    case Sending;

    /** The HTTP layer returned no answer; SoapClient raises the fault afterwards. */
    case Failed;

    /** Post's answer was received; decoding it may still fail. */
    case Received;
}
