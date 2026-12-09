<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Support\XmlDocument;

it('parses well-formed XML', function (): void {
    expect(XmlDocument::parse('<Code>1000000000000000000001</Code>')?->documentElement?->textContent)->toBe('1000000000000000000001');
});

it('returns null for an empty or malformed document and leaves no libxml errors behind', function (string $xml): void {
    expect(XmlDocument::parse($xml))->toBeNull()
        ->and(libxml_get_errors())->toBe([])
        ->and(libxml_use_internal_errors())->toBeFalse();
})->with(['empty' => [''], 'not XML' => ['Service Unavailable'], 'truncated' => ['<Code>1000']]);
