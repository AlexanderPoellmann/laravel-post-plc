<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Transport;

use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Support\PayloadNormalizer;
use Throwable;

/**
 * Post's answer to one PLC operation, as SoapClient returned it.
 */
final readonly class PlcResponse
{
    private const int MAX_DEPTH = 64;

    /**
     * @param  string  $location  the service address the request was sent to
     * @param  mixed  $result  what SoapClient returned, usually a stdClass tree
     * @param  string|null  $requestXml  the SOAP request, when tracing is enabled
     * @param  string|null  $responseXml  the SOAP response, when tracing is enabled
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
     * used when the response cannot be hydrated.
     *
     * @return list<string>
     */
    public function trackingCodes(): array
    {
        $codes = [];

        try {
            self::collectTrackingCodes($this->result, false, 0, $codes);
        } catch (Throwable) {
            // Best effort: keep what was found before the failure.
        }

        return array_values(array_unique($codes));
    }

    /** @param list<string> $codes */
    private static function collectTrackingCodes(mixed $node, bool $insideCodeList, int $depth, array &$codes): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }

        if (is_object($node)) {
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

            self::collectTrackingCodes($value, $insideCodeList || $key === 'ColloCodeList', $depth + 1, $codes);
        }
    }
}
