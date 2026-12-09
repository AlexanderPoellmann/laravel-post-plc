<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\WsdlDocumentSet;

it('matches the WSDL and XSD documents PLC serves', function (): void {
    $bundled = WsdlDocumentSet::bundled()->withNormalizedHost();
    $downloaded = WsdlDocumentSet::download('https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl')->withNormalizedHost();

    $differences = $bundled->differencesTo($downloaded);

    expect($differences)->toBe([], "The PLC WSDL differs from the bundled copy in resources/wsdl. Review the changes and refresh it (see resources/wsdl/README.md):\n\n".implode("\n\n", $differences));
})->group('live');
