<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap;

use DOMDocument;
use DOMElement;
use LogicException;
use SoapClient;

/**
 * A real SoapClient on the committed PLC WSDL that records every request and
 * answers from a queue instead of the network.
 */
final class CapturingSoapClient extends SoapClient
{
    public const string UNREACHABLE_LOCATION = 'http://127.0.0.1:9/';

    public const string ACTION_PREFIX = 'http://post.ondot.at/IShippingService/';

    /** @var list<array{method: string, action: string, location: string, xml: string}> */
    public array $requests = [];

    /** The WSDL address the code under test asked for; the local copy is used instead. */
    public ?string $requestedWsdl = null;

    /** @var list<string> */
    private array $responses = [];

    /** @param array<string, mixed> $options */
    public function __construct(array $options = [])
    {
        parent::__construct(self::wsdl(), [
            ...$options,
            'location' => self::UNREACHABLE_LOCATION,
            'soap_version' => SOAP_1_1,
            'cache_wsdl' => WSDL_CACHE_NONE,
            'exceptions' => true,
            'trace' => true,
        ]);
    }

    public static function wsdl(): string
    {
        return self::fixtures().'/wsdl/ShippingService.wsdl';
    }

    public static function fixtures(): string
    {
        return dirname(__DIR__, 2).'/Fixtures/plc';
    }

    /**
     * Wrap a response body (for example `<ImportShipmentResponse xmlns="http://post.ondot.at">…`)
     * in a SOAP 1.1 envelope.
     */
    public static function envelope(string $body): string
    {
        return '<?xml version="1.0" encoding="utf-8"?>'
            .'<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/">'
            .'<s:Body>'.$body.'</s:Body>'
            .'</s:Envelope>';
    }

    public function respondWith(string $envelope): self
    {
        $this->responses[] = $envelope;

        return $this;
    }

    public function respondWithBody(string $body): self
    {
        return $this->respondWith(self::envelope($body));
    }

    public function respondWithFixture(string $path): self
    {
        $contents = file_get_contents(self::fixtures().'/'.ltrim($path, '/'));

        if ($contents === false) {
            throw new LogicException("Missing fixture {$path}.");
        }

        return $this->respondWith($contents);
    }

    /** @return array{method: string, action: string, location: string, xml: string} */
    public function lastRequest(): array
    {
        return $this->requests[array_key_last($this->requests)]
            ?? throw new LogicException('No SOAP request was captured.');
    }

    /** The first child of the SOAP body of the last request, in a document of its own. */
    public function lastRequestBody(): DOMDocument
    {
        $envelope = new DOMDocument;
        $envelope->loadXML($this->lastRequest()['xml']);

        $body = $envelope->getElementsByTagNameNS('http://schemas.xmlsoap.org/soap/envelope/', 'Body')->item(0);
        $operation = null;

        foreach ($body?->childNodes ?? [] as $child) {
            if ($child instanceof DOMElement) {
                $operation = $child;

                break;
            }
        }

        if ($operation === null) {
            throw new LogicException('The captured SOAP body is empty.');
        }

        $document = new DOMDocument;
        $document->appendChild($document->importNode($operation, true));

        return $document;
    }

    public function __doRequest(
        string $request,
        string $location,
        string $action,
        int $version,
        bool $oneWay = false,
        ?string $uriParserClass = null,
    ): ?string {
        if ($location !== self::UNREACHABLE_LOCATION) {
            throw new LogicException("Refusing to send a SOAP request to {$location}.");
        }

        $method = str_starts_with($action, self::ACTION_PREFIX)
            ? substr($action, strlen(self::ACTION_PREFIX))
            : $action;

        $this->requests[] = [
            'method' => $method,
            'action' => $action,
            'location' => $location,
            'xml' => $request,
        ];

        return array_shift($this->responses)
            ?? self::envelope(sprintf('<%sResponse xmlns="http://post.ondot.at"/>', $method));
    }
}
