<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Enums;

/**
 * What happened to the request of a failed PLC call. SoapPlcTransport sets it
 * for a fault, from the stage the call reached and the fault PLC sent;
 * PlcRequestException::fromErrorResponse() sets it for an errorCode.
 */
enum PlcCallOutcome: string
{
    /**
     * PLC never received a complete request; resend it. The WSDL could not be
     * loaded, SoapClient refused the request before sending it, or PHP's HTTP
     * layer could not send it: no connection (refused, connect timeout, TLS
     * handshake), an address it cannot parse, or an unknown scheme.
     */
    case NotSent = 'not_sent';

    /**
     * PLC responded and did not carry out the request; fix the cause, then
     * resend. One of:
     *
     * - an errorCode without tracking codes or shipment documents
     *   (PlcRequestException::fromErrorResponse());
     * - HTTP 401, 403, 404, 405 or 415 without a SOAP body;
     * - a fault of WCF's dispatcher, which is raised before the operation runs:
     *   DeserializationFailed, ActionNotSupported or InvalidMessage in the
     *   namespace http://schemas.microsoft.com/net/2005/12/windowscommunicationfoundation/dispatcher,
     *   matched by namespace and local name, with any prefix;
     * - a SOAP Client fault (also Client.*) to a read-only operation.
     */
    case Rejected = 'rejected';

    /**
     * PLC may have carried out the request; look it up in PLC before resending,
     * unless the operation is read-only (PlcRequestException::isSafeToResend()).
     * One of:
     *
     * - a timeout or broken connection after the request was sent, including
     *   "Error Fetching http headers" when PLC closed a kept-alive connection
     *   just as the request went out;
     * - HTTP 408, 429, 5xx or another status without a SOAP body;
     * - a SOAP Server fault, InternalServiceFault, or a Client fault to an
     *   operation that is not read-only: WCF also gives Client to a fault that
     *   the operation throws, possibly after it stored data;
     * - an empty or undecodable response to an operation that creates no
     *   shipment;
     * - an errorCode together with tracking codes or shipment documents;
     * - any fault, when the SoapClient is not a PlcSoapClient and the stage of
     *   the call is unknown.
     */
    case Unknown = 'unknown';
}
