<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Transport;

use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Support\PayloadNormalizer;
use DOMDocument;
use DOMElement;
use SplObjectStorage;
use Throwable;

/**
 * Post's answer to one PLC operation, as SoapClient returned it.
 */
final readonly class PlcResponse
{
    private const int MAX_DEPTH = 64;

    /**
     * @param  string  $location  the service address the request was sent to
     * @param  mixed  $result  what SoapClient returned, usually a stdClass tree; null when the answer could not be decoded
     * @param  string|null  $requestXml  the SOAP request, when tracing is enabled
     * @param  string|null  $responseXml  the SOAP response, when tracing is enabled, and always when the answer could not be decoded
     */
    public function __construct(
        public ServiceMethods $method,
        public string $location,
        public mixed $result,
        public ?string $requestXml = null,
        public ?string $responseXml = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return PayloadNormalizer::response($this->result);
    }

    /**
     * Every non-empty `Code` below a `ColloCodeList`, in response order and
     * without duplicates. Works on any shape and never throws, so it can be
     * used when the response cannot be hydrated. When the result holds no
     * code, the codes are read from the response XML, which may be truncated.
     *
     * @return list<string>
     */
    public function trackingCodes(): array
    {
        $codes = [];

        try {
            /** @var SplObjectStorage<object, null> $visited */
            $visited = new SplObjectStorage;
            self::collectTrackingCodes($this->result, false, 0, $codes, $visited);

            if ($codes === [] && is_string($this->responseXml) && $this->responseXml !== '') {
                $codes = self::trackingCodesFromXml($this->responseXml);
            }
        } catch (Throwable) {
            // Best effort: keep what was found before the failure.
        }

        return array_values(array_unique($codes));
    }

    /**
     * @param  list<string>  $codes
     * @param  SplObjectStorage<object, null>  $visited
     */
    private static function collectTrackingCodes(mixed $node, bool $insideCodeList, int $depth, array &$codes, SplObjectStorage $visited): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }

        if (is_object($node)) {
            // An object reached twice adds no codes; skipping it keeps shared graphs linear.
            if ($visited->offsetExists($node)) {
                return;
            }

            $visited->offsetSet($node);
            $node = get_object_vars($node);
        }

        if (! is_array($node)) {
            return;
        }

        foreach ($node as $key => $value) {
            if ($insideCodeList && $key === 'Code') {
                if ((is_string($value) || is_int($value)) && trim((string) $value) !== '') {
                    $codes[] = trim((string) $value);
                }

                continue;
            }

            self::collectTrackingCodes($value, $insideCodeList || $key === 'ColloCodeList', $depth + 1, $codes, $visited);
        }
    }

    /** @return list<string> */
    private static function trackingCodesFromXml(string $xml): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            $parsed = $document->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($parsed) {
            $codes = [];

            foreach ($document->getElementsByTagName('*') as $element) {
                if ($element->localName === 'Code' && self::insideCodeList($element)) {
                    $code = trim($element->textContent);

                    if ($code !== '') {
                        $codes[] = $code;
                    }
                }
            }

            return $codes;
        }

        // A truncated answer does not parse: read the complete code lists it still contains.
        $codes = [];
        preg_match_all('#<(?:\w+:)?ColloCodeList\b.*?</(?:\w+:)?ColloCodeList>#s', $xml, $lists);

        foreach ($lists[0] as $list) {
            preg_match_all('#<(?:\w+:)?Code>([^<]+)</#', $list, $matches);

            foreach ($matches[1] as $code) {
                if (trim($code) !== '') {
                    $codes[] = trim($code);
                }
            }
        }

        return $codes;
    }

    private static function insideCodeList(DOMElement $element): bool
    {
        for ($parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode) {
            if ($parent->localName === 'ColloCodeList') {
                return true;
            }
        }

        return false;
    }
}
