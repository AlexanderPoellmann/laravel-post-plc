<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Support;

use DOMDocument;

/**
 * Parses XML from PLC without network access and without leaving libxml
 * errors behind.
 *
 * @internal
 */
final class XmlDocument
{
    /** The parsed document, or null when $xml is empty or not well-formed. */
    public static function parse(string $xml): ?DOMDocument
    {
        if ($xml === '') {
            return null;
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            $parsed = $document->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $parsed ? $document : null;
    }
}
