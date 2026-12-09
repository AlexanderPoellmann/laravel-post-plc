<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Transport;

use AlexanderPoellmann\LaravelPostPlc\Configuration\ConfigValue;
use AlexanderPoellmann\LaravelPostPlc\Contracts\PlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
use AlexanderPoellmann\LaravelPostPlc\Support\XmlDocument;
use DOMElement;
use SoapClient;
use SoapFault;
use UnexpectedValueException;

/**
 * Calls PLC through a SoapClient from the SoapClientFactory and turns every
 * failure into PlcRequestException or PlcResponseException. PlcCallOutcome
 * lists which fault gives which outcome.
 *
 * Connections are kept alive. A long-running worker can reuse a connection
 * that PLC has closed in the meantime; when the close races a request, the
 * call fails with "Error Fetching http headers" and its outcome is Unknown.
 */
final class SoapPlcTransport implements PlcTransport
{
    private const string SOAP_ENVELOPE_NAMESPACE = 'http://schemas.xmlsoap.org/soap/envelope/';

    /** The namespace of the faults WCF's dispatcher raises before an operation runs. */
    private const string WCF_DISPATCHER_NAMESPACE = 'http://schemas.microsoft.com/net/2005/12/windowscommunicationfoundation/dispatcher';

    /**
     * Dispatcher faults for a message that never reached the operation: it could
     * not be deserialized, named no known action, or was not a valid message.
     * InternalServiceFault (same namespace) comes from the operation itself.
     */
    private const array UNDISPATCHED_FAULTS = ['DeserializationFailed', 'ActionNotSupported', 'InvalidMessage'];

    /** Messages of PHP's HTTP layer for requests that never reached PLC completely. */
    private const array NOT_SENT_MESSAGES = [
        'Unable to parse URL',
        'Unknown protocol',
        'SSL support is not available',
        'Could not connect to host',
        'Failed Sending HTTP SOAP request',
        'Failed to create stream',
    ];

    /** HTTP statuses with which a server refuses a request without processing it. */
    private const array REJECTING_STATUSES = [401, 403, 404, 405, 415];

    /** @var array<string, SoapClient> */
    private array $clients = [];

    /**
     * @param  ?string  $wsdl  a local path or URL; null uses the WSDL bundled with the package
     * @param  int  $timeout  seconds to wait for each read of the response; 0 keeps PHP's default_socket_timeout
     * @param  bool  $trace  whether responses and exceptions carry the request and response XML
     */
    public function __construct(
        private readonly SoapClientFactory $factory = new DefaultSoapClientFactory,
        private readonly ?string $wsdl = null,
        private readonly int $timeout = 60,
        private readonly bool $trace = false,
    ) {}

    /**
     * @throws InvalidPlcConfiguration when a post-plc.soap value is an array or object or cannot be read as
     *                                 its kind, the timeout is below 1, or a WSDL URL does not use https
     */
    public static function fromConfig(?SoapClientFactory $factory = null): self
    {
        // Trimmed once, so that the https check and the path see the same value; blank uses the bundled WSDL.
        $wsdl = trim(ConfigValue::string('post-plc.soap.wsdl', config('post-plc.soap.wsdl')) ?? '');

        if ($wsdl !== '' && self::isRemote($wsdl)) {
            ConfigValue::assertHttps('post-plc.soap.wsdl', $wsdl);
        }

        return new self(
            factory: $factory ?? DefaultSoapClientFactory::fromConfig(),
            wsdl: $wsdl !== '' ? self::resolveWsdl($wsdl) : null,
            timeout: ConfigValue::int('post-plc.soap.timeout', config('post-plc.soap.timeout'), 60, minimum: 1),
            trace: ConfigValue::bool('post-plc.soap.trace', config('post-plc.soap.trace'), false),
        );
    }

    public static function bundledWsdl(): string
    {
        return dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'wsdl'.DIRECTORY_SEPARATOR.'ShippingService.wsdl';
    }

    public function wsdl(): string
    {
        return $this->wsdl !== null && $this->wsdl !== '' ? $this->wsdl : self::bundledWsdl();
    }

    /**
     * @throws PlcRequestException when the call fails, or PLC responded to an operation that creates no shipment with an empty body; its outcome says whether PLC may have carried it out
     * @throws PlcResponseException when PLC responded to a shipment-creating call, but SoapClient could not decode the response or it was empty
     */
    public function call(string $location, ServiceMethods $method, array $payload): PlcResponse
    {
        $previousTimeout = $this->timeout > 0 ? ini_get('default_socket_timeout') : false;

        if ($previousTimeout !== false) {
            ini_set('default_socket_timeout', (string) $this->timeout);
        }

        try {
            // Creating the client loads the WSDL, which can fault as well.
            try {
                $client = $this->client($location);
            } catch (SoapFault $fault) {
                throw PlcRequestException::fromSoapFault($method, $fault, outcome: PlcCallOutcome::NotSent);
            }

            if ($client instanceof PlcSoapClient) {
                $client->beginCall();
            }

            try {
                $result = $client->__soapCall($method->value, [$payload]);
            } catch (SoapFault $fault) {
                throw $this->failure($client, $location, $method, $fault);
            }
        } finally {
            if ($previousTimeout !== false) {
                ini_set('default_socket_timeout', $previousTimeout);
            }
        }

        $requestXml = $this->trace ? $client->__getLastRequest() : null;

        // An empty body decodes to null without a fault. A PLC response, even an empty
        // response element, decodes to an object, so null says nothing about what PLC did.
        if ($result === null) {
            $body = $client instanceof PlcSoapClient ? $client->rawResponse() : $client->__getLastResponse();
            $response = new PlcResponse($method, $location, null, $requestXml, $body);
            $cause = new UnexpectedValueException('PLC responded with an empty body.');

            if ($method->createsShipment()) {
                throw PlcResponseException::unreadable($response, $cause);
            }

            throw PlcRequestException::emptyResponse($response, $this->trace ? $body : null, $cause);
        }

        return new PlcResponse(
            method: $method,
            location: $location,
            result: $result,
            requestXml: $requestXml,
            responseXml: $this->trace ? $client->__getLastResponse() : null,
        );
    }

    /** Whether the WSDL is loaded over the network; a local path or file:// URL is not. */
    private static function isRemote(string $wsdl): bool
    {
        return preg_match('#^(?:https?|ftps?)://#i', $wsdl) === 1;
    }

    /** A relative PLC_WSDL is relative to the application, not to the process's working directory. */
    private static function resolveWsdl(string $wsdl): string
    {
        $isUrl = preg_match('#^[a-z][a-z0-9+.-]*://#i', $wsdl) === 1;
        $isAbsolute = str_starts_with($wsdl, '/') || str_starts_with($wsdl, '\\') || preg_match('#^[a-z]:[\\\\/]#i', $wsdl) === 1;

        return $isUrl || $isAbsolute ? $wsdl : base_path($wsdl);
    }

    private function client(string $location): SoapClient
    {
        $wsdl = $this->wsdl();

        return $this->clients[$wsdl."\n".$location] ??= $this->factory->make($wsdl, $location);
    }

    /** Turn a SoapFault from __soapCall() into the exception that says what happened to the request. */
    private function failure(SoapClient $client, string $location, ServiceMethods $method, SoapFault $fault): PlcRequestException|PlcResponseException
    {
        // A client from another factory cannot tell when the fault was raised.
        if (! $client instanceof PlcSoapClient) {
            return PlcRequestException::fromSoapFault(
                $method,
                $fault,
                $this->trace ? $client->__getLastRequest() : null,
                $this->trace ? $client->__getLastResponse() : null,
                PlcCallOutcome::Unknown,
            );
        }

        $stage = $client->stage();

        // Raised before sending: the traced XML still belongs to the previous call.
        if ($stage === SoapCallStage::NotSent) {
            return PlcRequestException::fromSoapFault($method, $fault, outcome: PlcCallOutcome::NotSent);
        }

        $requestXml = $this->trace ? $client->__getLastRequest() : null;
        $body = $client->rawResponse();

        if ($stage !== SoapCallStage::Received || $body === null) {
            return PlcRequestException::fromSoapFault($method, $fault, $requestXml, null, self::transportOutcome($client, $fault));
        }

        $faultCode = self::soapFaultCode($body);

        if ($faultCode !== null) {
            [$namespace, $localName] = $faultCode;

            return PlcRequestException::fromSoapFault(
                $method,
                $fault,
                $requestXml,
                $this->trace ? $body : null,
                self::isUndispatchedFault($namespace, $localName) || (self::isClientFault($localName) && $method->isReadOnly())
                    ? PlcCallOutcome::Rejected
                    : PlcCallOutcome::Unknown,
            );
        }

        // PLC responded, but SoapClient could not decode the response.
        if ($method->createsShipment()) {
            // The raw response is the only copy of the label: keep it, also without tracing.
            return PlcResponseException::unreadable(new PlcResponse($method, $location, null, $requestXml, $body), $fault);
        }

        return PlcRequestException::fromSoapFault($method, $fault, $requestXml, $this->trace ? $body : null, PlcCallOutcome::Unknown);
    }

    /** The outcome of a fault raised by the HTTP layer, before a response was received. */
    private static function transportOutcome(SoapClient $client, SoapFault $fault): PlcCallOutcome
    {
        if ($fault->faultcode !== 'HTTP') {
            return PlcCallOutcome::Unknown;
        }

        $message = (string) $fault->faultstring;

        foreach (self::NOT_SENT_MESSAGES as $notSent) {
            if (str_starts_with($message, $notSent)) {
                return PlcCallOutcome::NotSent;
            }
        }

        // An HTTP error status without an XML body: the fault string is the reason phrase.
        $status = self::httpStatus($client->__getLastResponseHeaders(), $message);

        if ($status !== null && in_array($status, self::REJECTING_STATUSES, true)) {
            return PlcCallOutcome::Rejected;
        }

        return PlcCallOutcome::Unknown;
    }

    /**
     * The HTTP status of the response whose reason phrase is the fault string.
     * Headers of an earlier call, with another reason phrase, are ignored.
     */
    private static function httpStatus(?string $headers, string $reasonPhrase): ?int
    {
        if ($headers === null || preg_match('#^HTTP/\S+\s+(\d{3})(?:[ \t]+([^\r\n]*))?#', $headers, $matches) !== 1) {
            return null;
        }

        return trim($matches[2] ?? '') === trim($reasonPhrase) ? (int) $matches[1] : null;
    }

    /**
     * The faultcode of a SOAP Fault response as [namespace URI, local name], or null
     * when the body is not a SOAP Fault. The prefix of the QName is resolved
     * against the namespaces in scope at the faultcode element; an unknown prefix
     * gives a null namespace.
     *
     * @return array{0: ?string, 1: string}|null
     */
    private static function soapFaultCode(string $body): ?array
    {
        $document = XmlDocument::parse($body);

        if ($document === null) {
            return null;
        }

        $fault = $document->getElementsByTagNameNS(self::SOAP_ENVELOPE_NAMESPACE, 'Fault')->item(0);

        if (! $fault instanceof DOMElement) {
            return null;
        }

        foreach ($fault->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'faultcode') {
                $qualifiedName = trim($child->textContent);
                $separator = strpos($qualifiedName, ':');
                $prefix = $separator === false ? null : substr($qualifiedName, 0, $separator);
                $localName = $separator === false ? $qualifiedName : substr($qualifiedName, $separator + 1);

                return [$child->lookupNamespaceURI($prefix), $localName];
            }
        }

        return [null, ''];
    }

    /**
     * A SOAP 1.1 Client fault (also Client.Subcode). WCF also gives this code to
     * a fault the operation itself throws, possibly after it stored data, so it
     * proves a rejection only for a read-only operation.
     */
    private static function isClientFault(string $localName): bool
    {
        return $localName === 'Client' || str_starts_with($localName, 'Client.');
    }

    /** A fault of WCF's dispatcher for a message that never reached the operation. */
    private static function isUndispatchedFault(?string $namespace, string $localName): bool
    {
        return $namespace === self::WCF_DISPATCHER_NAMESPACE && in_array($localName, self::UNDISPATCHED_FAULTS, true);
    }
}
