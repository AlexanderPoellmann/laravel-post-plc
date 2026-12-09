<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Transport;

use SoapClient;
use SoapFault;

/**
 * A SoapClient that records how far the current call got and keeps Post's
 * raw answer, so that a fault can be told apart: raised before sending, by
 * the HTTP layer, or while decoding an answer Post did send.
 *
 * Override send() to change how a request travels; __doRequest() keeps the
 * bookkeeping.
 */
class PlcSoapClient extends SoapClient
{
    private SoapCallStage $stage = SoapCallStage::NotSent;

    private ?string $rawResponse = null;

    /** Start a new call: nothing has been sent and no answer is known. */
    public function beginCall(): void
    {
        $this->stage = SoapCallStage::NotSent;
        $this->rawResponse = null;
    }

    public function stage(): SoapCallStage
    {
        return $this->stage;
    }

    /** Post's answer to the current call, as received, or null when none was received. */
    public function rawResponse(): ?string
    {
        return $this->rawResponse;
    }

    final public function __doRequest(
        string $request,
        string $location,
        string $action,
        int $version,
        bool $oneWay = false,
        ?string $uriParserClass = null,
    ): ?string {
        $this->stage = SoapCallStage::Sending;
        $this->rawResponse = null;

        try {
            $response = $this->send($request, $location, $action, $version, $oneWay, $uriParserClass);
        } catch (SoapFault $fault) {
            $this->stage = SoapCallStage::Failed;

            throw $fault;
        }

        // PHP's HTTP layer does not throw: it returns null and SoapClient raises the fault afterwards.
        $this->rawResponse = $response;
        $this->stage = $response === null ? SoapCallStage::Failed : SoapCallStage::Received;

        return $response;
    }

    /** Send the request and return the answer, or null when there is none. */
    protected function send(
        string $request,
        string $location,
        string $action,
        int $version,
        bool $oneWay = false,
        ?string $uriParserClass = null,
    ): ?string {
        if (PHP_VERSION_ID >= 80500) {
            return parent::__doRequest($request, $location, $action, $version, $oneWay, $uriParserClass);
        }

        return parent::__doRequest($request, $location, $action, $version, $oneWay);
    }
}
