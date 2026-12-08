<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\CapturingSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\WsdlDocumentSet;

it('matches the WSDL and XSD documents Post currently serves', function (): void {
    $committed = WsdlDocumentSet::fromDirectory(CapturingSoapClient::fixtures().'/wsdl')->withNormalisedHost();
    $downloaded = WsdlDocumentSet::download('https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl')->withNormalisedHost();

    $differences = $committed->differencesTo($downloaded);

    expect($differences)->toBe([], "Post's PLC WSDL differs from tests/Fixtures/plc/wsdl. Review the changes and refresh the fixtures (see tests/Fixtures/plc/README.md):\n\n".implode("\n\n", $differences));
})->group('live');
