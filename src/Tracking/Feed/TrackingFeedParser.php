<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed;

use AlexanderPoellmann\LaravelPostPlc\Casts\PlcDecimalCast;
use AlexanderPoellmann\LaravelPostPlc\Support\PlcDateTime;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\InvalidTrackingFeedFile;
use Carbon\CarbonImmutable;
use Closure;
use DOMDocument;
use DOMElement;
use LibXMLError;
use XMLReader;

/**
 * Reads a file of Austrian Post's tracking feed ("Trackingdaten an Kunden",
 * XML, structure version 2) into objects.
 *
 * The file is read once, from start to end, with XMLReader; every Header and
 * Event is copied into a small DOM element of its own. libxml runs without network
 * access (LIBXML_NONET) and without entity substitution or DTD loading, and a
 * document with a DOCTYPE is rejected when the reader reaches it, before the
 * root element. UTF-8, with or without a byte order mark, and UTF-16 with a
 * byte order mark are read as the XML declaration and the mark say.
 *
 * Elements are matched by their local name, so any namespace prefix works.
 * Their order within a Header or Event is not checked.
 */
final class TrackingFeedParser
{
    /** The only TrackingVersion this parser reads. */
    public const string VERSION = '2';

    /** The accepted roots: TrackingData of the current schema, and TrackingEvent of the older one. */
    private const array ROOTS = ['TrackingData', 'TrackingEvent'];

    /** The Header elements of the schema, as a set. */
    private const array HEADER_ELEMENTS = [
        'DebitorPayer' => true,
        'Customer' => true,
        'CreationDate' => true,
        'EventCount' => true,
        'TrackingVersion' => true,
    ];

    /** Header elements that must have a value. */
    private const array REQUIRED_HEADER_ELEMENTS = ['CreationDate', 'EventCount', 'TrackingVersion'];

    /**
     * Header elements that the schema requires, but that may be empty: Austrian
     * Post sends an empty DebitorPayer, and the file name carries the debtor number.
     */
    private const array PRESENT_HEADER_ELEMENTS = ['DebitorPayer'];

    /** The Event elements of the schema, in schema order, as a set. */
    private const array EVENT_ELEMENTS = [
        'ParcelEventId' => true,
        'IdentCode' => true,
        'ReferenceIdentCode' => true,
        'ReferencedParcelIdentCode' => true,
        'ColliRefNr' => true,
        'CustomerNumber' => true,
        'CustomerShipmentNr' => true,
        'ShpRefNr' => true,
        'CostCenterRefNr' => true,
        'AlternativeRefNr' => true,
        'EventTimestamp' => true,
        'EventCountry' => true,
        'EventPostalCode' => true,
        'EventCity' => true,
        'BranchKey' => true,
        'ParcelEventTypeCode' => true,
        'ParcelEventReasonCode' => true,
        'ShipmentState' => true,
        'Weight' => true,
        'ConsigneeName' => true,
        'Remark' => true,
        'SAPOrderNr' => true,
        'SAPInvoiceNr' => true,
    ];

    private const array REQUIRED_EVENT_ELEMENTS = ['IdentCode', 'EventTimestamp', 'ParcelEventTypeCode', 'ParcelEventReasonCode'];

    /**
     * @throws InvalidTrackingFeedFile when the file cannot be read; the message names positions, never values
     */
    public function parse(string $xml): TrackingFeedFile
    {
        if ($xml === '') {
            throw InvalidTrackingFeedFile::forFile('it is empty');
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;

        try {
            if (! $reader->XML($xml, null, LIBXML_NONET)) {
                throw InvalidTrackingFeedFile::forFile('it is not XML');
            }

            return $this->read($reader);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Walks the document once. A Header or Event is expanded into a DOM
     * element and then skipped with next(), which already moves the reader,
     * so the loop does not read again after it.
     */
    private function read(XMLReader $reader): TrackingFeedFile
    {
        $scratch = new DOMDocument;
        $batches = [];
        /** @var ?TrackingFeedBatchReader $batch */
        $batch = null;
        /** @var 'blocks'|'flat'|null $layout */
        $layout = null;
        $rootClosed = false;
        $advance = true;

        while (! $advance || $reader->read()) {
            $advance = true;

            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                throw InvalidTrackingFeedFile::forFile('it has a DOCTYPE, which a tracking feed file never has');
            }

            if ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($reader->depth === 0) {
                    $rootClosed = true;
                }

                if ($batch !== null && ($reader->depth === 0 || ($reader->depth === 1 && $layout === 'blocks'))) {
                    $batches[] = $batch->finish();
                    $batch = null;
                }

                continue;
            }

            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }

            $name = $reader->localName;
            $depth = $reader->depth;

            if ($depth === 0) {
                if (! in_array($name, self::ROOTS, true)) {
                    throw InvalidTrackingFeedFile::forFile(sprintf('the root element is %s, not TrackingData', $name));
                }

                $rootClosed = $reader->isEmptyElement;

                continue;
            }

            if ($depth === 1 && $name === 'TrackingEvents') {
                if ($layout === 'flat') {
                    throw InvalidTrackingFeedFile::forFile('it has TrackingEvents next to a Header or Event outside them');
                }

                $layout = 'blocks';
                $batch = new TrackingFeedBatchReader(count($batches) + 1);

                if ($reader->isEmptyElement) {
                    $batches[] = $batch->finish();
                    $batch = null;
                }

                continue;
            }

            $isLeaf = $name === 'Header' || $name === 'Event';

            // The layout of the outdated schema: Header and Event directly under the root.
            if ($depth === 1 && $isLeaf) {
                if ($layout === 'blocks') {
                    throw InvalidTrackingFeedFile::forFile('it has TrackingEvents next to a Header or Event outside them');
                }

                $layout = 'flat';
                $batch ??= new TrackingFeedBatchReader(1);
            }

            $expected = $layout === 'blocks' ? 2 : 1;

            if ($batch !== null && $isLeaf && $depth === $expected) {
                // On malformed XML, expand() also emits a warning; the libxml errors say more.
                $node = @$reader->expand($scratch);

                if (! $node instanceof DOMElement) {
                    throw $this->malformed($batch);
                }

                if ($name === 'Header') {
                    $batch->header($this->header($node, $batch->number));
                } else {
                    $batch->event(fn (int $position): TrackingFeedEvent => $this->event($node, $batch->number, $position));
                }
            }

            // Skip the subtree: of a Header or Event just read, and of any element the schema does not have here.
            $advance = false;

            if (! $reader->next()) {
                break;
            }
        }

        if ($this->firstError() !== null || ! $rootClosed) {
            throw $this->malformed($batch);
        }

        if ($batches === []) {
            throw InvalidTrackingFeedFile::forFile('it has no TrackingEvents');
        }

        return new TrackingFeedFile($batches);
    }

    /**
     * @return array{DebitorPayer: ?string, Customer: ?string, CreationDate: CarbonImmutable, EventCount: int, TrackingVersion: string, extra: array<string, ?string>}
     *
     * @throws InvalidTrackingFeedFile
     */
    private function header(DOMElement $node, int $batch): array
    {
        $fail = static fn (string $problem): InvalidTrackingFeedFile => InvalidTrackingFeedFile::forBatch($batch, "Header: {$problem}");
        [$values, $extra] = $this->values($node, self::HEADER_ELEMENTS, $fail);

        foreach (self::PRESENT_HEADER_ELEMENTS as $required) {
            if (! array_key_exists($required, $values)) {
                throw InvalidTrackingFeedFile::forBatch($batch, "missing {$required}");
            }
        }

        foreach (self::REQUIRED_HEADER_ELEMENTS as $required) {
            if (($values[$required] ?? null) === null) {
                throw InvalidTrackingFeedFile::forBatch($batch, "missing {$required}");
            }
        }

        $version = (string) $values['TrackingVersion'];

        if ($version !== self::VERSION) {
            throw InvalidTrackingFeedFile::forBatch($batch, sprintf('TrackingVersion is [%s], but only version %s can be read', $version, self::VERSION));
        }

        $count = (string) $values['EventCount'];

        if (preg_match('/^\d{1,9}$/D', $count) !== 1) {
            throw InvalidTrackingFeedFile::forBatch($batch, 'EventCount is not a whole number');
        }

        return [
            'DebitorPayer' => $values['DebitorPayer'],
            'Customer' => $values['Customer'] ?? null,
            'CreationDate' => $this->dateTime((string) $values['CreationDate'], 'CreationDate', $fail),
            'EventCount' => (int) $count,
            'TrackingVersion' => $version,
            'extra' => $extra,
        ];
    }

    /** @throws InvalidTrackingFeedFile */
    private function event(DOMElement $node, int $batch, int $position): TrackingFeedEvent
    {
        $fail = static fn (string $problem): InvalidTrackingFeedFile => InvalidTrackingFeedFile::forEvent($batch, $position, $problem);
        [$values, $extra] = $this->values($node, self::EVENT_ELEMENTS, $fail);

        foreach (self::REQUIRED_EVENT_ELEMENTS as $required) {
            if (($values[$required] ?? null) === null) {
                throw $fail("missing {$required}");
            }
        }

        return new TrackingFeedEvent(
            ParcelEventId: $this->long($values['ParcelEventId'] ?? null, 'ParcelEventId', $fail),
            IdentCode: (string) $values['IdentCode'],
            ReferenceIdentCode: $values['ReferenceIdentCode'] ?? null,
            ReferencedParcelIdentCode: $values['ReferencedParcelIdentCode'] ?? null,
            ColliRefNr: $values['ColliRefNr'] ?? null,
            CustomerNumber: $values['CustomerNumber'] ?? null,
            CustomerShipmentNr: $values['CustomerShipmentNr'] ?? null,
            ShpRefNr: $values['ShpRefNr'] ?? null,
            CostCenterRefNr: $values['CostCenterRefNr'] ?? null,
            AlternativeRefNr: $values['AlternativeRefNr'] ?? null,
            EventTimestamp: $this->dateTime((string) $values['EventTimestamp'], 'EventTimestamp', $fail),
            EventCountry: $values['EventCountry'] ?? null,
            EventPostalCode: $values['EventPostalCode'] ?? null,
            EventCity: $values['EventCity'] ?? null,
            BranchKey: $values['BranchKey'] ?? null,
            ParcelEventTypeCode: (string) $values['ParcelEventTypeCode'],
            ParcelEventReasonCode: (string) $values['ParcelEventReasonCode'],
            ShipmentState: $values['ShipmentState'] ?? null,
            Weight: $this->decimal($values['Weight'] ?? null, 'Weight', $fail),
            ConsigneeName: $values['ConsigneeName'] ?? null,
            Remark: $values['Remark'] ?? null,
            SAPOrderNr: $values['SAPOrderNr'] ?? null,
            SAPInvoiceNr: $values['SAPInvoiceNr'] ?? null,
            extra: $extra,
        );
    }

    /**
     * The text of each child element, trimmed; empty text is null.
     *
     * @param  array<string, true>  $known
     * @param  Closure(string): InvalidTrackingFeedFile  $fail
     * @return array{array<string, ?string>, array<string, ?string>} the known elements, and the others
     */
    private function values(DOMElement $node, array $known, Closure $fail): array
    {
        $values = [];
        $extra = [];

        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            $name = $child->localName ?? $child->nodeName;
            $text = trim($child->textContent);
            $text = $text === '' ? null : $text;

            if (isset($known[$name])) {
                if (array_key_exists($name, $values)) {
                    throw $fail("{$name} occurs more than once");
                }

                $values[$name] = $text;

                continue;
            }

            $key = $name;

            for ($occurrence = 2; array_key_exists($key, $extra); $occurrence++) {
                $key = "{$name}[{$occurrence}]";
            }

            $extra[$key] = $text;
        }

        return [$values, $extra];
    }

    /**
     * Read the way the tracking web service's dates are read (TrackingDateTimeCast).
     *
     * @param  Closure(string): InvalidTrackingFeedFile  $fail
     */
    private function dateTime(string $value, string $name, Closure $fail): CarbonImmutable
    {
        if (! PlcDateTime::isValid($value)) {
            throw $fail("{$name} is not a date");
        }

        return PlcDateTime::read($value);
    }

    /**
     * An xs:long. Leading zeros are allowed, as in the schema.
     *
     * @param  Closure(string): InvalidTrackingFeedFile  $fail
     */
    private function long(?string $value, string $name, Closure $fail): ?int
    {
        if ($value === null) {
            return null;
        }

        if (preg_match('/^(?<sign>[+-]?)(?<digits>\d+)$/D', $value, $matches) !== 1) {
            throw $fail("{$name} is not a whole number");
        }

        $digits = ltrim($matches['digits'], '0');
        $long = filter_var($matches['sign'].($digits === '' ? '0' : $digits), FILTER_VALIDATE_INT);

        if ($long === false) {
            throw $fail("{$name} is not a whole number");
        }

        return $long;
    }

    /**
     * An xs:decimal, kept as written.
     *
     * @param  Closure(string): InvalidTrackingFeedFile  $fail
     */
    private function decimal(?string $value, string $name, Closure $fail): ?string
    {
        if ($value !== null && preg_match(PlcDecimalCast::DECIMAL_PATTERN, $value) !== 1) {
            throw $fail("{$name} is not a decimal number");
        }

        return $value;
    }

    /** The first libxml error of the document; null when there is none (warnings do not count). */
    private function firstError(): ?LibXMLError
    {
        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                return $error;
            }
        }

        return null;
    }

    /** Names the line of the first libxml error, never its message: the message can quote the file. */
    private function malformed(?TrackingFeedBatchReader $batch): InvalidTrackingFeedFile
    {
        $error = $this->firstError();
        $line = $error === null ? '' : sprintf(' (line %d)', $error->line);

        return $batch === null
            ? InvalidTrackingFeedFile::forFile("it is not well-formed XML{$line}")
            : InvalidTrackingFeedFile::forBatch($batch->number, sprintf('the XML is not well-formed after event %d%s', $batch->count(), $line));
    }
}
