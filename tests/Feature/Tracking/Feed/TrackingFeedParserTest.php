<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Tests\Support\TrackingFeedFixtures as Feed;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\Exceptions\InvalidTrackingFeedFile;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedBatch;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedEvent;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedFile;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedParser;

function parseFeed(string $xml): TrackingFeedFile
{
    return (new TrackingFeedParser)->parse($xml);
}

/** Assert that parsing fails with this message, and that the message holds no value of the file. */
function expectInvalidFeed(string $xml, string $message, ?int $batch = null, ?int $event = null): void
{
    $exception = expectThrown(InvalidTrackingFeedFile::class, static fn () => parseFeed($xml));

    expect($exception->getMessage())->toBe($message)
        ->and($exception->getMessage())->not->toContain('Test Recipient')
        ->and($exception->batch)->toBe($batch)
        ->and($exception->event)->toBe($event);
}

it('reads the header and every event element in schema order', function (): void {
    $file = parseFeed(Feed::contents());

    expect($file->batches)->toHaveCount(1)
        ->and($file->isEmpty())->toBeFalse();

    $batch = $file->batches[0];

    expect($batch->DebitorPayer)->toBe('0000000000')
        ->and($batch->Customer)->toBe('Test Customer GmbH & Co KG')
        ->and($batch->CreationDate->format('Y-m-d\TH:i:s.vP e'))->toBe('2026-03-02T11:08:01.000+01:00 Europe/Vienna')
        ->and($batch->EventCount)->toBe(3)
        ->and($batch->TrackingVersion)->toBe('2')
        ->and($batch->extra())->toBe([])
        ->and($batch->events)->toHaveCount(3);

    $properties = array_map(
        static fn (ReflectionParameter $parameter): string => $parameter->getName(),
        (new ReflectionMethod(TrackingFeedEvent::class, '__construct'))->getParameters(),
    );

    expect($properties)->toBe([
        'ParcelEventId', 'IdentCode', 'ReferenceIdentCode', 'ReferencedParcelIdentCode', 'ColliRefNr', 'CustomerNumber',
        'CustomerShipmentNr', 'ShpRefNr', 'CostCenterRefNr', 'AlternativeRefNr', 'EventTimestamp', 'EventCountry',
        'EventPostalCode', 'EventCity', 'BranchKey', 'ParcelEventTypeCode', 'ParcelEventReasonCode', 'ShipmentState',
        'Weight', 'ConsigneeName', 'Remark', 'SAPOrderNr', 'SAPInvoiceNr', 'extra',
    ]);

    $event = $batch->events[0];
    $values = get_object_vars($event);
    $values['EventTimestamp'] = $event->EventTimestamp->format('Y-m-d\TH:i:s.vP e');

    expect($values)->toBe([
        'ParcelEventId' => 1000000001,
        'IdentCode' => '00000000000001',
        'ReferenceIdentCode' => '00000000000001',
        'ReferencedParcelIdentCode' => '00000000000099',
        'ColliRefNr' => '0000000000000042',
        'CustomerNumber' => '0000000',
        'CustomerShipmentNr' => '000000000000001',
        'ShpRefNr' => 'ORDER-0001',
        'CostCenterRefNr' => 'CC-01',
        'AlternativeRefNr' => 'ALT-01',
        'EventTimestamp' => '2026-02-27T20:50:38.000+01:00 Europe/Vienna',
        'EventCountry' => 'AT',
        'EventPostalCode' => '1010',
        'EventCity' => 'Wien',
        'BranchKey' => '0000001',
        'ParcelEventTypeCode' => 'ZUS',
        'ParcelEventReasonCode' => 'ZN',
        'ShipmentState' => 'ZU',
        'Weight' => '2.050',
        'ConsigneeName' => 'Test Recipient',
        'Remark' => 'Test remark',
        'SAPOrderNr' => '0000000001',
        'SAPInvoiceNr' => '0000000002',
    ])->and($event->extra())->toBe([]);
});

it('reads empty and whitespace-only elements, and missing optional ones, as null', function (): void {
    $event = parseFeed(Feed::contents())->batches[0]->events[1];

    expect($event->ParcelEventId)->toBeNull()
        ->and($event->ColliRefNr)->toBeNull()
        ->and($event->EventPostalCode)->toBeNull()
        ->and($event->Remark)->toBeNull()
        ->and($event->Weight)->toBeNull()
        ->and($event->EventCountry)->toBeNull()
        ->and($event->IdentCode)->toBe('00000000000002');
});

it('keeps step codes and reason codes apart, as sent', function (): void {
    $event = parseFeed(Feed::contents())->batches[0]->events[2];

    expect($event->ParcelEventReasonCode)->toBe('AV')
        ->and($event->ShipmentState)->toBe('ZU')
        ->and($event->Weight)->toBe('0.5');
});

it('reads a file without events as an empty file', function (): void {
    $file = parseFeed(Feed::contents(Feed::EMPTY_FILE));

    expect($file->isEmpty())->toBeTrue()
        ->and($file->events())->toBe([])
        ->and($file->batches[0]->EventCount)->toBe(0);
});

it('reads the real empty file of the live feed, with its byte order mark and empty DebitorPayer', function (): void {
    $xml = Feed::contents(Feed::LIVE_EMPTY_FILE);

    expect(strlen($xml))->toBe(332)
        ->and(str_starts_with($xml, "\xEF\xBB\xBF<ns0:TrackingData "))->toBeTrue();

    $file = parseFeed($xml);

    expect($file->isEmpty())->toBeTrue()
        ->and($file->events())->toBe([])
        ->and($file->batches)->toHaveCount(1);

    $batch = $file->batches[0];

    expect($batch->DebitorPayer)->toBeNull()
        ->and($batch->Customer)->toBeNull()
        ->and($batch->CreationDate->format('Y-m-d\TH:i:s.vP e'))->toBe('2026-12-15T10:40:08.000+01:00 Europe/Vienna')
        ->and($batch->EventCount)->toBe(0)
        ->and($batch->TrackingVersion)->toBe('2')
        ->and($batch->events)->toBe([])
        ->and($batch->extra())->toBe([]);
});

it('accepts an empty DebitorPayer in any batch, also one with events', function (string $empty): void {
    $xml = Feed::file([
        Feed::batch([Feed::event(['IdentCode' => '00000000000001'])]),
        Feed::batch([Feed::event(['IdentCode' => '00000000000002'])], ['DebitorPayer' => '0000000001']),
    ]);
    $xml = str_replace('<DebitorPayer>0000000000</DebitorPayer>', $empty, $xml);
    $file = parseFeed($xml);

    expect(array_map(static fn (TrackingFeedBatch $batch): ?string => $batch->DebitorPayer, $file->batches))->toBe([null, '0000000001'])
        ->and(array_map(static fn (TrackingFeedEvent $event): string => $event->IdentCode, $file->events()))->toBe(['00000000000001', '00000000000002']);
})->with([
    'start and end tag' => ['<DebitorPayer></DebitorPayer>'],
    'self-closing' => ['<DebitorPayer/>'],
    'only spaces' => ['<DebitorPayer>  </DebitorPayer>'],
]);

it('returns the events of all batches in file order', function (): void {
    $file = parseFeed(Feed::file([
        Feed::batch([Feed::event(['IdentCode' => '00000000000001']), Feed::event(['IdentCode' => '00000000000002'])]),
        Feed::batch([], ['DebitorPayer' => '0000000001']),
        Feed::batch([Feed::event(['IdentCode' => '00000000000003'])], ['DebitorPayer' => '0000000002']),
    ]));

    expect($file->batches)->toHaveCount(3)
        ->and(array_map(static fn (TrackingFeedBatch $batch): ?string => $batch->DebitorPayer, $file->batches))->toBe(['0000000000', '0000000001', '0000000002'])
        ->and(array_map(static fn (TrackingFeedEvent $event): string => $event->IdentCode, $file->events()))->toBe(['00000000000001', '00000000000002', '00000000000003'])
        ->and($file->isEmpty())->toBeFalse();
});

it('reads the encoding from the byte order mark and the XML declaration', function (string $encoding, string $bom, string $declared): void {
    $xml = str_replace('encoding="utf-8"', "encoding=\"{$declared}\"", Feed::contents());
    $file = parseFeed($bom.mb_convert_encoding($xml, $encoding, 'UTF-8'));

    expect($file->events())->toHaveCount(3)
        ->and($file->batches[0]->Customer)->toBe('Test Customer GmbH & Co KG')
        ->and($file->events()[0]->EventCity)->toBe('Wien');
})->with([
    'UTF-8' => ['UTF-8', '', 'utf-8'],
    'UTF-8 with a byte order mark' => ['UTF-8', "\xEF\xBB\xBF", 'utf-8'],
    'UTF-16 little-endian with a byte order mark' => ['UTF-16LE', "\xFF\xFE", 'utf-16'],
    'UTF-16 big-endian with a byte order mark' => ['UTF-16BE', "\xFE\xFF", 'utf-16'],
]);

it('reads text outside ASCII in UTF-16', function (): void {
    $xml = Feed::file([Feed::batch([Feed::event(['EventCity' => 'Gänserndorf', 'Remark' => 'Zustellung über Nachbarin'])])], declaration: '<?xml version="1.0" encoding="utf-16"?>');
    $event = parseFeed("\xFF\xFE".mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8'))->events()[0];

    expect($event->EventCity)->toBe('Gänserndorf')
        ->and($event->Remark)->toBe('Zustellung über Nachbarin');
});

it('reads elements by their local name, with any prefix or none', function (string $xml): void {
    expect(parseFeed($xml)->events()[0]->IdentCode)->toBe('00000000000001');
})->with([
    'no namespace' => [Feed::file([Feed::batch([Feed::event()])], root: 'TrackingData')],
    'a default namespace on every element' => [str_replace('<TrackingData>', '<TrackingData xmlns="'.Feed::NAMESPACE.'">', Feed::file([Feed::batch([Feed::event()])], root: 'TrackingData'))],
    'prefixed child elements' => [str_replace(['<Event>', '</Event>', '<IdentCode>', '</IdentCode>'], ['<ns0:Event>', '</ns0:Event>', '<ns0:IdentCode>', '</ns0:IdentCode>'], Feed::file([Feed::batch([Feed::event()])]))],
]);

it('reads the root of the outdated schema, with or without TrackingEvents blocks', function (): void {
    $blocks = Feed::file([Feed::batch([Feed::event()])], root: 'ns0:TrackingEvent');
    $flat = str_replace(['<TrackingEvents>', '</TrackingEvents>'], '', $blocks);

    expect(parseFeed($blocks)->events())->toHaveCount(1)
        ->and(parseFeed($flat)->events())->toHaveCount(1)
        ->and(parseFeed($flat)->batches[0]->DebitorPayer)->toBe('0000000000');
});

it('fails an old-style file without TrackingVersion on the missing version', function (): void {
    $xml = str_replace(['<TrackingEvents>', '</TrackingEvents>'], '', Feed::file([Feed::batch([Feed::event()], ['TrackingVersion' => ''])], root: 'ns0:TrackingEvent'));

    expectInvalidFeed($xml, 'The tracking feed file cannot be read: batch 1: missing TrackingVersion.', 1);
});

it('keeps elements the schema does not list, without failing', function (): void {
    $file = parseFeed(Feed::file([Feed::batch(
        [Feed::event(['InsertDate' => '2026-03-02T10:00:00.000', 'OriginCustomerNumber' => '0000000', 'ReferenceIdentcode' => '00000000000001']).'<Unknown>ignored block</Unknown>'],
        ['Region' => 'Ost'],
    )]));
    $xml = str_replace('</Event>', '<Note>first</Note><Note/><Note>third</Note></Event>', Feed::file([Feed::batch([Feed::event()])]));

    expect($file->events()[0]->extra())->toBe([
        'InsertDate' => '2026-03-02T10:00:00.000',
        'OriginCustomerNumber' => '0000000',
        'ReferenceIdentcode' => '00000000000001',
    ])->and($file->events()[0]->ReferenceIdentCode)->toBeNull()
        ->and($file->batches[0]->extra())->toBe(['Region' => 'Ost'])
        ->and(parseFeed($xml)->events()[0]->extra())->toBe(['Note' => 'first', 'Note[2]' => null, 'Note[3]' => 'third']);
});

it('keys an event by its ParcelEventId, or by a hash of its identifying elements', function (): void {
    $events = parseFeed(Feed::contents())->events();

    expect($events[0]->dedupeKey())->toBe('1000000001')
        ->and($events[1]->dedupeKey())->toBe(hash('sha256', "00000000000002\n2026-03-01T09:15:00.000000\nAVI\nSE"))
        ->and($events[1]->dedupeKey())->toMatch('/^[0-9a-f]{64}$/');
});

it('gives two copies of an event without an ID the same key, also when the time is written differently', function (): void {
    $first = parseFeed(Feed::file([Feed::batch([Feed::event()])]))->events()[0];
    $copy = parseFeed(Feed::file([Feed::batch([Feed::event(['EventTimestamp' => '2026-02-27T20:50:38', 'ConsigneeName' => ''])])]))->events()[0];

    config()->set('post-plc.timezone', 'UTC');
    $otherZone = parseFeed(Feed::file([Feed::batch([Feed::event()])]))->events()[0];

    expect($copy->dedupeKey())->toBe($first->dedupeKey())
        ->and($otherZone->dedupeKey())->toBe($first->dedupeKey());
});

it('gives events that differ in an identifying element different keys', function (array $elements): void {
    $key = parseFeed(Feed::file([Feed::batch([Feed::event()])]))->events()[0]->dedupeKey();

    expect(parseFeed(Feed::file([Feed::batch([Feed::event($elements)])]))->events()[0]->dedupeKey())->not->toBe($key);
})->with([
    'IdentCode' => [['IdentCode' => '00000000000002']],
    'EventTimestamp' => [['EventTimestamp' => '2026-02-27T20:50:38.001']],
    'ParcelEventTypeCode' => [['ParcelEventTypeCode' => 'AVI']],
    'ParcelEventReasonCode' => [['ParcelEventReasonCode' => 'ZP']],
]);

it('reads ParcelEventId as a whole number, with leading zeros', function (): void {
    expect(parseFeed(Feed::file([Feed::batch([Feed::event(['ParcelEventId' => '0002000000001'])])]))->events()[0]->ParcelEventId)->toBe(2000000001)
        ->and(parseFeed(Feed::file([Feed::batch([Feed::event(['ParcelEventId' => '9223372036854775807'])])]))->events()[0]->ParcelEventId)->toBe(PHP_INT_MAX);
});

it('rejects a document with a DOCTYPE before reading any entity', function (string $doctype): void {
    $secret = tempnam(sys_get_temp_dir(), 'feed');
    file_put_contents($secret, 'secret-file-content');
    $xml = str_replace('<?xml version="1.0" encoding="utf-8"?>', '<?xml version="1.0" encoding="utf-8"?>'.str_replace('SECRET', 'file:///'.str_replace('\\', '/', $secret), $doctype), Feed::file([Feed::batch([Feed::event(['Remark' => '&xxe;'])])]));
    $xml = str_replace('&amp;xxe;', '&xxe;', $xml);

    try {
        expectInvalidFeed($xml, 'The tracking feed file cannot be read: it has a DOCTYPE, which a tracking feed file never has.');
    } finally {
        unlink($secret);
    }
})->with([
    'an external entity' => ['<!DOCTYPE TrackingData [<!ENTITY xxe SYSTEM "SECRET">]>'],
    'a network entity' => ['<!DOCTYPE TrackingData [<!ENTITY xxe SYSTEM "http://127.0.0.1:9/feed">]>'],
    'nested entities' => ['<!DOCTYPE TrackingData [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;"><!ENTITY xxe "&b;&b;&b;&b;&b;&b;&b;&b;&b;&b;">]>'],
    'an external DTD' => ['<!DOCTYPE TrackingData SYSTEM "SECRET">'],
]);

it('fails when EventCount does not match the events, as in an incomplete download', function (int $declared, int $actual): void {
    $events = array_fill(0, $actual, Feed::event());

    expectInvalidFeed(
        Feed::file([Feed::batch([Feed::event()]), Feed::batch($events, eventCount: $declared)]),
        "The tracking feed file cannot be read: batch 2: the Header gives EventCount {$declared}, but the batch has {$actual} events; the file may be incomplete.",
        2,
    );
})->with([
    'fewer events' => [3, 2],
    'more events' => [1, 2],
    'events in a header-only file' => [0, 1],
]);

it('fails on a file that ends early, naming the position', function (): void {
    $xml = Feed::contents();
    $cut = substr($xml, 0, strpos($xml, '<IdentCode>00000000000002') + 15);

    expectInvalidFeed($cut, 'The tracking feed file cannot be read: batch 1: the XML is not well-formed after event 1 (line 37).', 1);
});

it('fails on malformed XML', function (string $xml, string $message): void {
    expectInvalidFeed($xml, $message);
})->with([
    'empty' => ['', 'The tracking feed file cannot be read: it is empty.'],
    'not XML' => ['Test Recipient', 'The tracking feed file cannot be read: it is not well-formed XML (line 1).'],
    'mismatched tags' => ['<TrackingData><TrackingEvents></TrackingData>', 'The tracking feed file cannot be read: it is not well-formed XML (line 1).'],
    'content after the root' => [Feed::contents(Feed::EMPTY_FILE).'<Event/>', 'The tracking feed file cannot be read: it is not well-formed XML (line 13).'],
]);

it('fails on a root or structure the schema does not have', function (string $xml, string $message): void {
    expectInvalidFeed($xml, $message);
})->with([
    'another root' => ['<Shipments><TrackingEvents/></Shipments>', 'The tracking feed file cannot be read: the root element is Shipments, not TrackingData.'],
    'no TrackingEvents' => ['<TrackingData/>', 'The tracking feed file cannot be read: it has no TrackingEvents.'],
    'only other elements' => ['<TrackingData><Other>x</Other></TrackingData>', 'The tracking feed file cannot be read: it has no TrackingEvents.'],
    'blocks and a loose header' => [Feed::file([Feed::batch([]), '<Header/>']), 'The tracking feed file cannot be read: it has TrackingEvents next to a Header or Event outside them.'],
]);

it('fails on a batch without a header or with two', function (): void {
    expectInvalidFeed(Feed::file(['<TrackingEvents/>']), 'The tracking feed file cannot be read: batch 1: missing Header.', 1);
    expectInvalidFeed(Feed::file(['<TrackingEvents>'.Feed::event().'</TrackingEvents>']), 'The tracking feed file cannot be read: batch 1: missing Header.', 1);

    $batch = Feed::batch([]);
    $header = substr($batch, strpos($batch, '<Header>'), strpos($batch, '</Header>') + 9 - strpos($batch, '<Header>'));
    $twoHeaders = Feed::file([str_replace($header, $header.$header, $batch)]);

    expectInvalidFeed($twoHeaders, 'The tracking feed file cannot be read: batch 1: it has more than one Header.', 1);
});

it('fails on a missing or empty required event element, naming the position but not the event', function (string $name): void {
    $missing = Feed::file([Feed::batch([Feed::event(), Feed::event([$name => ''])])]);
    $empty = Feed::file([Feed::batch([Feed::event(), Feed::event([$name => ''])])]);
    $empty = str_replace('<ConsigneeName>Test Recipient</ConsigneeName></Event></TrackingEvents>', "<ConsigneeName>Test Recipient</ConsigneeName><{$name}> </{$name}></Event></TrackingEvents>", $empty);

    expectInvalidFeed($missing, "The tracking feed file cannot be read: batch 1, event 2: missing {$name}.", 1, 2);
    expectInvalidFeed($empty, "The tracking feed file cannot be read: batch 1, event 2: missing {$name}.", 1, 2);
})->with(['IdentCode', 'EventTimestamp', 'ParcelEventTypeCode', 'ParcelEventReasonCode']);

it('fails on a missing required header element', function (string $name): void {
    expectInvalidFeed(Feed::file([Feed::batch([], [$name => ''])]), "The tracking feed file cannot be read: batch 1: missing {$name}.", 1);
})->with(['DebitorPayer', 'CreationDate', 'EventCount', 'TrackingVersion']);

it('fails on an empty required header element other than DebitorPayer', function (string $name): void {
    expectInvalidFeed(Feed::file([Feed::batch([], [$name => ' '])]), "The tracking feed file cannot be read: batch 1: missing {$name}.", 1);
})->with(['CreationDate', 'EventCount', 'TrackingVersion']);

it('allows a header without Customer', function (): void {
    expect(parseFeed(Feed::file([Feed::batch([])]))->batches[0]->Customer)->toBeNull();
});

it('fails on another TrackingVersion, naming it', function (string $version): void {
    expectInvalidFeed(
        Feed::file([Feed::batch([Feed::event()], ['TrackingVersion' => $version])]),
        "The tracking feed file cannot be read: batch 1: TrackingVersion is [{$version}], but only version 2 can be read.",
        1,
    );
})->with(['1', '3', '2.0']);

it('fails on a value that does not have its schema type', function (array $elements, string $problem): void {
    expectInvalidFeed(Feed::file([Feed::batch([Feed::event(), Feed::event($elements)])]), "The tracking feed file cannot be read: batch 1, event 2: {$problem}.", 1, 2);
})->with([
    'ParcelEventId with letters' => [['ParcelEventId' => 'A1'], 'ParcelEventId is not a whole number'],
    'ParcelEventId with a fraction' => [['ParcelEventId' => '1.0'], 'ParcelEventId is not a whole number'],
    'ParcelEventId beyond xs:long' => [['ParcelEventId' => '9223372036854775808'], 'ParcelEventId is not a whole number'],
    'Weight with a comma' => [['Weight' => '2,050'], 'Weight is not a decimal number'],
    'Weight with an exponent' => [['Weight' => '2e3'], 'Weight is not a decimal number'],
    'EventTimestamp' => [['EventTimestamp' => '27.02.2026 20:50'], 'EventTimestamp is not a date'],
    'an impossible EventTimestamp' => [['EventTimestamp' => '2026-02-30T20:50:38.000'], 'EventTimestamp is not a date'],
]);

it('fails on an element of the schema that occurs twice', function (): void {
    $xml = str_replace('</Event></TrackingEvents>', '<IdentCode>00000000000002</IdentCode></Event></TrackingEvents>', Feed::file([Feed::batch([Feed::event(), Feed::event()])]));

    expectInvalidFeed($xml, 'The tracking feed file cannot be read: batch 1, event 2: IdentCode occurs more than once.', 1, 2);
});

it('fails on a header value that does not have its schema type', function (array $header, string $problem): void {
    expectInvalidFeed(Feed::file([Feed::batch([], $header)]), "The tracking feed file cannot be read: batch 1: {$problem}.", 1);
})->with([
    'EventCount' => [['EventCount' => 'zero'], 'EventCount is not a whole number'],
    'a negative EventCount' => [['EventCount' => '-1'], 'EventCount is not a whole number'],
    'CreationDate' => [['CreationDate' => 'today'], 'Header: CreationDate is not a date'],
]);

it('reads a file with 20,000 events', function (): void {
    $events = str_repeat(Feed::event(['ParcelEventId' => '1000000001', 'Weight' => '2.050', 'EventCity' => 'Wien']), 20000);
    $xml = str_replace('</Header>', '</Header>'.$events, Feed::file([Feed::batch([], eventCount: 20000)]));

    expect(parseFeed($xml)->events())->toHaveCount(20000);
});
