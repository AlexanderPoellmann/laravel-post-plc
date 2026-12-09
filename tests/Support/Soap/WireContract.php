<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap;

use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloCodeRow;
use DOMDocument;
use DOMElement;
use LogicException;

/**
 * Checks a captured SOAP body against the committed PLC schema and against the
 * payload it was built from.
 */
final class WireContract
{
    public static function schema(): string
    {
        return CapturingSoapClient::fixtures().'/schema.xsd';
    }

    /** The first child of the SOAP body of a fixture envelope, in a document of its own. */
    public static function fixtureBody(string $path): DOMDocument
    {
        $envelope = new DOMDocument;
        $envelope->load(CapturingSoapClient::fixtures().'/'.$path);

        return self::bodyOf($envelope, $path);
    }

    /** The first child of an envelope's SOAP body, in a document of its own. */
    public static function bodyOf(DOMDocument $envelope, string $source): DOMDocument
    {
        $body = $envelope->getElementsByTagNameNS('http://schemas.xmlsoap.org/soap/envelope/', 'Body')->item(0);

        foreach ($body->childNodes ?? [] as $child) {
            if ($child instanceof DOMElement) {
                $document = new DOMDocument;
                $document->appendChild($document->importNode($child, true));

                return $document;
            }
        }

        throw new LogicException("{$source} has an empty SOAP body.");
    }

    /**
     * Code, NumberTypeID and OUCarrierThirdPartyID of every tracking code.
     *
     * @param  iterable<ColloCodeRow>|null  $codes
     * @return list<array{0: ?string, 1: int|string|null, 2: ?string}>
     */
    public static function codeRows(?iterable $codes): array
    {
        $rows = [];

        foreach ($codes ?? [] as $code) {
            $rows[] = [$code->Code, $code->NumberTypeID, $code->OUCarrierThirdPartyID];
        }

        return $rows;
    }

    /**
     * Validate a document whose root is a SOAP body's first child.
     *
     * @return list<string> libxml errors, empty when the document is valid
     */
    public static function schemaErrors(DOMDocument $document): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $valid = $document->schemaValidate(self::schema());
            $errors = array_map(
                static fn (\LibXMLError $error): string => sprintf('line %d: %s', $error->line, trim($error->message)),
                libxml_get_errors(),
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $valid ? [] : ($errors === [] ? ['schemaValidate() returned false without an error message'] : $errors);
    }

    /**
     * Walk the payload and the wire document together and list the payload path
     * of every non-null leaf that has no element on the wire.
     *
     * @param  array<array-key, mixed>  $payload
     * @return list<string>
     */
    public static function missingPaths(array $payload, DOMDocument $document): array
    {
        $root = $document->documentElement;

        if (! $root instanceof DOMElement) {
            return ['(no root element)'];
        }

        $missing = [];
        self::walk($payload, $root, '', $missing);

        return $missing;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @param  list<string>  $missing
     */
    private static function walk(array $payload, DOMElement $parent, string $path, array &$missing): void
    {
        foreach ($payload as $key => $value) {
            if ($value === null) {
                continue;
            }

            $childPath = $path === '' ? (string) $key : $path.'.'.$key;
            $element = self::child($parent, (string) $key);

            if ($element === null) {
                if (! is_array($value) || self::hasLeaf($value)) {
                    $missing[] = $childPath;
                }

                continue;
            }

            if (! is_array($value)) {
                continue;
            }

            if (array_is_list($value)) {
                self::walkList($value, $element, $childPath, $missing);

                continue;
            }

            self::walk($value, $element, $childPath, $missing);
        }
    }

    /**
     * @param  list<mixed>  $items
     * @param  list<string>  $missing
     */
    private static function walkList(array $items, DOMElement $list, string $path, array &$missing): void
    {
        $elements = self::children($list);

        foreach ($items as $index => $item) {
            $itemPath = sprintf('%s[%d]', $path, $index);
            $element = $elements[$index] ?? null;

            if ($item === null) {
                continue;
            }

            if ($element === null) {
                $missing[] = $itemPath;

                continue;
            }

            if (is_array($item)) {
                array_is_list($item)
                    ? self::walkList($item, $element, $itemPath, $missing)
                    : self::walk($item, $element, $itemPath, $missing);
            }
        }
    }

    /** @param  array<array-key, mixed>  $value */
    private static function hasLeaf(array $value): bool
    {
        foreach ($value as $item) {
            if ($item !== null && (! is_array($item) || self::hasLeaf($item))) {
                return true;
            }
        }

        return false;
    }

    private static function child(DOMElement $parent, string $name): ?DOMElement
    {
        foreach (self::children($parent) as $child) {
            if ($child->localName === $name) {
                return $child;
            }
        }

        return null;
    }

    /** @return list<DOMElement> */
    private static function children(DOMElement $parent): array
    {
        $children = [];

        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement) {
                $children[] = $node;
            }
        }

        return $children;
    }
}
