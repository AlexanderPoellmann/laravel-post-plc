<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Transport;

use SoapClient;
use SoapFault;

/**
 * A SoapClient that records how far the current call got and keeps the raw
 * response, so that SoapPlcTransport can tell whether a fault was raised
 * before sending, by the HTTP layer, or while decoding a response.
 *
 * Override send() to change how a request travels; __doRequest() keeps the
 * bookkeeping.
 */
class PlcSoapClient extends SoapClient
{
    private SoapCallStage $stage = SoapCallStage::NotSent;

    private ?string $rawResponse = null;

    /** Start a new call: nothing has been sent and no response is known. */
    public function beginCall(): void
    {
        $this->stage = SoapCallStage::NotSent;
        $this->rawResponse = null;
    }

    public function stage(): SoapCallStage
    {
        return $this->stage;
    }

    /** The raw response to the current call, or null when none was received. */
    public function rawResponse(): ?string
    {
        return $this->rawResponse;
    }

    /**
     * After a successful decode, the raw response, which can hold labels and
     * personal data, is dropped. After a fault or a null result, it is kept
     * until the next call, because it is the only record of what PLC sent.
     *
     * @param  array<mixed>  $args
     * @param  array<string, mixed>|null  $options
     * @param  array<mixed>|null  $outputHeaders
     */
    public function __soapCall(string $name, array $args, ?array $options = null, $inputHeaders = null, &$outputHeaders = null): mixed
    {
        $result = parent::__soapCall($name, $args, $options, $inputHeaders, $outputHeaders);

        if ($result !== null) {
            $this->rawResponse = null;
        }

        return $result;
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

    /** Send the request and return the raw response, or null when there is none. */
    protected function send(
        string $request,
        string $location,
        string $action,
        int $version,
        bool $oneWay = false,
        ?string $uriParserClass = null,
    ): ?string {
        $arguments = [$request, $location, $action, $version, $oneWay];

        // PHP 8.5 added $uriParserClass to SoapClient::__doRequest().
        if (PHP_VERSION_ID >= 80500) {
            $arguments[] = $uriParserClass;
        }

        return parent::__doRequest(...$arguments);
    }
}
