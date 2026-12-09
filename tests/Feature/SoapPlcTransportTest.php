<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Contracts\PlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Enums\PlcCallOutcome;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlcServiceProvider;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\RecordingSoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\ScriptedSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Transport\DefaultSoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcSoapClient;
use AlexanderPoellmann\LaravelPostPlc\Transport\SoapPlcTransport;

const TRANSPORT_TEST_LOCATION = 'https://plc.example.com/Post.Webservice/ShippingService.svc/secure';

it('calls the operation with the payload and returns a PlcResponse', function (): void {
    $result = (object) ['errorCode' => null, 'pdfData' => 'JVBERi0xLjQK'];
    $client = ScriptedSoapClient::returning($result);
    $factory = new RecordingSoapClientFactory($client);
    $payload = ['row' => ['CustomDataBit1' => false, 'ReturnDays' => 0]];

    $response = (new SoapPlcTransport($factory))->call(TRANSPORT_TEST_LOCATION, ServiceMethods::ImportShipment, $payload);

    expect($response)->toBeInstanceOf(PlcResponse::class)
        ->and($response->method)->toBe(ServiceMethods::ImportShipment)
        ->and($response->location)->toBe(TRANSPORT_TEST_LOCATION)
        ->and($response->result)->toBe($result)
        ->and($response->requestXml)->toBeNull()
        ->and($response->responseXml)->toBeNull()
        ->and($response->toArray())->toBe(['errorCode' => null, 'pdfData' => 'JVBERi0xLjQK'])
        ->and($client->calls)->toHaveCount(1)
        ->and($client->calls[0]['function'])->toBe('ImportShipment')
        ->and($client->calls[0]['arguments'])->toBe([$payload])
        ->and($factory->made)->toBe([['wsdl' => SoapPlcTransport::bundledWsdl(), 'location' => TRANSPORT_TEST_LOCATION]]);
});

it('uses the bundled WSDL unless another one is configured', function (?string $configured, ?string $expected): void {
    $factory = new RecordingSoapClientFactory(ScriptedSoapClient::returning(new stdClass));

    (new SoapPlcTransport($factory, wsdl: $configured))->call(TRANSPORT_TEST_LOCATION, ServiceMethods::PerformEndOfDay, []);

    expect($factory->made[0]['wsdl'])->toBe($expected ?? SoapPlcTransport::bundledWsdl())
        ->and(SoapPlcTransport::bundledWsdl())->toBeFile()
        ->and(str_replace('\\', '/', SoapPlcTransport::bundledWsdl()))->toEndWith('/resources/wsdl/ShippingService.wsdl');
})->with([
    'not configured' => [null, null],
    'empty' => ['', null],
    'remote' => ['https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl', 'https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl'],
]);

it('creates one client per WSDL and location for the lifetime of the transport', function (): void {
    $factory = new RecordingSoapClientFactory(ScriptedSoapClient::returning(new stdClass));
    $transport = new SoapPlcTransport($factory);

    $transport->call(TRANSPORT_TEST_LOCATION, ServiceMethods::PerformEndOfDay, []);
    $transport->call(TRANSPORT_TEST_LOCATION, ServiceMethods::CancelShipments, []);
    $transport->call('https://sandbox.example.com/ShippingService.svc/secure', ServiceMethods::PerformEndOfDay, []);

    expect(array_column($factory->made, 'location'))->toBe([
        TRANSPORT_TEST_LOCATION,
        'https://sandbox.example.com/ShippingService.svc/secure',
    ]);
});

it('applies the response timeout during the call and restores the previous value', function (bool $fails): void {
    $previous = ini_get('default_socket_timeout');
    ini_set('default_socket_timeout', '45');
    $client = new ScriptedSoapClient(static fn (): mixed => $fails ? throw new SoapFault('Server', 'Unavailable') : new stdClass);

    try {
        try {
            (new SoapPlcTransport(new RecordingSoapClientFactory($client), timeout: 7))->call(TRANSPORT_TEST_LOCATION, ServiceMethods::PerformEndOfDay, []);
        } catch (PlcRequestException) {
            // Checked below.
        }

        expect($client->calls[0]['socketTimeout'])->toBe('7')
            ->and(ini_get('default_socket_timeout'))->toBe('45');
    } finally {
        ini_set('default_socket_timeout', (string) $previous);
    }
})->with(['success' => false, 'fault' => true]);

it('converts a SoapFault into a PlcRequestException', function (bool $trace): void {
    $fault = new SoapFault('s:Server', 'Der Dienst ist nicht verfügbar.');
    $client = new ScriptedSoapClient(static fn (): never => throw $fault);
    $transport = new SoapPlcTransport(new RecordingSoapClientFactory($client), trace: $trace);

    try {
        $transport->call(TRANSPORT_TEST_LOCATION, ServiceMethods::ImportShipment, ['row' => []]);
        test()->fail('Expected a PlcRequestException.');
    } catch (PlcRequestException $exception) {
        expect($exception->method)->toBe(ServiceMethods::ImportShipment)
            ->and($exception->errorCode)->toBe('s:Server')
            ->and($exception->errorMessage)->toBe('Der Dienst ist nicht verfügbar.')
            ->and($exception->getPrevious())->toBe($fault)
            ->and($exception->response)->toBeNull()
            ->and($exception->outcome)->toBe(PlcCallOutcome::Unknown)
            ->and($exception->getMessage())->toBe('ImportShipment failed [s:Server]: Der Dienst ist nicht verfügbar.')
            ->and($exception->requestXml)->toBe($trace ? '<request>ImportShipment</request>' : null)
            ->and($exception->responseXml)->toBe($trace ? '<response>ImportShipment</response>' : null);
    }
})->with(['tracing' => true, 'not tracing' => false]);

it('converts a SoapFault raised while loading the WSDL', function (): void {
    $factory = Mockery::mock(SoapClientFactory::class);
    $factory->shouldReceive('make')->once()->andThrow(new SoapFault('WSDL', 'SOAP-ERROR: Parsing WSDL: Couldn\'t load'));

    expect(fn () => (new SoapPlcTransport($factory, trace: true))->call(TRANSPORT_TEST_LOCATION, ServiceMethods::ImportShipment, []))
        ->toThrow(PlcRequestException::class, 'ImportShipment failed [WSDL]: SOAP-ERROR: Parsing WSDL');
});

it('carries the request and response XML only when tracing is enabled', function (bool $trace): void {
    $factory = new RecordingSoapClientFactory(ScriptedSoapClient::returning((object) ['errorCode' => null]));

    $response = (new SoapPlcTransport($factory, trace: $trace))->call(TRANSPORT_TEST_LOCATION, ServiceMethods::PerformEndOfDay, []);

    expect($response->requestXml)->toBe($trace ? '<request>PerformEndOfDay</request>' : null)
        ->and($response->responseXml)->toBe($trace ? '<response>PerformEndOfDay</response>' : null);
})->with(['tracing' => true, 'not tracing' => false]);

it('lets exceptions other than SoapFault through unchanged', function (): void {
    $client = new ScriptedSoapClient(static fn (): never => throw new LogicException('no response queued'));

    expect(fn () => (new SoapPlcTransport(new RecordingSoapClientFactory($client)))->call(TRANSPORT_TEST_LOCATION, ServiceMethods::PerformEndOfDay, []))
        ->toThrow(LogicException::class, 'no response queued');
});

it('sets the documented SoapClient options from the configuration', function (bool $trace): void {
    config()->set('post-plc.soap.connect_timeout', 4);
    config()->set('post-plc.soap.trace', $trace);

    // The client always traces: the transport decides whether the XML is exposed.
    expect(DefaultSoapClientFactory::fromConfig()->options(TRANSPORT_TEST_LOCATION))->toBe([
        'location' => TRANSPORT_TEST_LOCATION,
        'soap_version' => SOAP_1_1,
        'exceptions' => true,
        'encoding' => 'UTF-8',
        'features' => SOAP_SINGLE_ELEMENT_ARRAYS,
        'cache_wsdl' => WSDL_CACHE_MEMORY,
        'connection_timeout' => 4,
        'keep_alive' => true,
        'trace' => true,
    ]);
})->with(['tracing' => true, 'not tracing' => false]);

it('caches only a configured WSDL on disk, never the bundled one', function (?string $wsdl, int $cache): void {
    expect((new DefaultSoapClientFactory)->options(TRANSPORT_TEST_LOCATION, $wsdl)['cache_wsdl'])->toBe($cache);
})->with([
    'bundled, implicit' => [null, WSDL_CACHE_MEMORY],
    'bundled' => [SoapPlcTransport::bundledWsdl(), WSDL_CACHE_MEMORY],
    'configured path' => ['/srv/plc/ShippingService.wsdl', WSDL_CACHE_BOTH],
    'configured URL' => ['https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl', WSDL_CACHE_BOTH],
]);

it('builds a PlcSoapClient on the bundled WSDL without network access', function (): void {
    $client = (new DefaultSoapClientFactory)->make(SoapPlcTransport::bundledWsdl(), TRANSPORT_TEST_LOCATION);

    expect($client)->toBeInstanceOf(PlcSoapClient::class)
        ->and(implode("\n", $client->__getFunctions()))->toContain('ImportShipmentResponse ImportShipment(ImportShipment $parameters)');
});

it('sends to the configured service address, not to the address in the WSDL', function (): void {
    $client = new class(SoapPlcTransport::bundledWsdl(), (new DefaultSoapClientFactory)->options(PlcConfiguration::SANDBOX_ENDPOINT)) extends PlcSoapClient
    {
        public ?string $sentTo = null;

        protected function send(string $request, string $location, string $action, int $version, bool $oneWay = false, ?string $uriParserClass = null): ?string
        {
            $this->sentTo = $location;

            throw new LogicException('Not sent.');
        }
    };

    expect(fn () => $client->__soapCall('PerformEndOfDay', [[]]))->toThrow(LogicException::class, 'Not sent.')
        ->and($client->sentTo)->toBe('https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure')
        ->and((string) file_get_contents(SoapPlcTransport::bundledWsdl()))->not->toContain('abn-plc.post.at');
});

it('resolves a relative PLC_WSDL against the application, not the working directory', function (string $configured, string $expected): void {
    config()->set('post-plc.soap.wsdl', $configured);

    expect(SoapPlcTransport::fromConfig()->wsdl())->toBe($expected === 'base_path' ? base_path($configured) : $expected);
})->with([
    'relative' => ['resources/plc/ShippingService.wsdl', 'base_path'],
    'absolute' => ['/srv/plc/ShippingService.wsdl', '/srv/plc/ShippingService.wsdl'],
    'absolute on Windows' => ['C:\\plc\\ShippingService.wsdl', 'C:\\plc\\ShippingService.wsdl'],
    'URL' => ['https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl', 'https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl'],
]);

it('trims PLC_WSDL once, and uses the bundled WSDL for a blank one', function (?string $configured, string $expected): void {
    config()->set('post-plc.soap.wsdl', $configured);

    expect(SoapPlcTransport::fromConfig()->wsdl())->toBe($expected === 'bundled' ? SoapPlcTransport::bundledWsdl() : $expected);
})->with([
    'null' => [null, 'bundled'],
    'empty' => ['', 'bundled'],
    'blank' => ["  \t", 'bundled'],
    'absolute path with spaces around it' => ['  /srv/plc/ShippingService.wsdl ', '/srv/plc/ShippingService.wsdl'],
    'URL with a leading space' => [' https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl', 'https://plc.post.at/Post.Webservice/ShippingService.svc?wsdl'],
]);

it('requires https for a WSDL loaded over the network, naming the key but not the value', function (string $wsdl): void {
    config()->set('post-plc.soap.wsdl', $wsdl);

    expect(fn () => SoapPlcTransport::fromConfig())->toThrow(
        fn (InvalidPlcConfiguration $exception) => expect($exception->getMessage())->toBe('The PLC configuration value post-plc.soap.wsdl must be an https URL. Requests to Post carry credentials and personal data, so plain http is allowed only for localhost, 127.0.0.1 and [::1].')
            ->and($exception->getMessage())->not->toContain('example.com'),
    );
})->with([
    'http' => ['http://plc-mirror.example.com/ShippingService.svc?wsdl'],
    'http in capitals' => ['HTTP://plc-mirror.example.com/ShippingService.svc?wsdl'],
    'ftp' => ['ftp://plc-mirror.example.com/ShippingService.wsdl'],
    'http with a leading space' => [' http://plc-mirror.example.com/ShippingService.svc?wsdl'],
]);

it('accepts a local WSDL, an https URL and plain http on a loopback host', function (string $wsdl): void {
    config()->set('post-plc.soap.wsdl', $wsdl);

    expect(SoapPlcTransport::fromConfig()->wsdl())->toEndWith(str_replace(['resources/plc/'], [''], $wsdl));
})->with([
    'relative path' => ['resources/plc/ShippingService.wsdl'],
    'absolute path' => ['/srv/plc/ShippingService.wsdl'],
    'Windows path' => ['C:\\plc\\ShippingService.wsdl'],
    'file URL' => ['file:///srv/plc/ShippingService.wsdl'],
    'https' => ['https://plc-mirror.example.com/ShippingService.svc?wsdl'],
    'localhost' => ['http://localhost:8080/ShippingService.svc?wsdl'],
    '127.0.0.1' => ['http://127.0.0.1:8080/ShippingService.svc?wsdl'],
    '[::1]' => ['http://[::1]:8080/ShippingService.svc?wsdl'],
]);

it('binds a replaceable SoapClientFactory and builds the transport from the configuration', function (): void {
    config()->set('post-plc.soap.wsdl', '/srv/plc/ShippingService.wsdl');
    config()->set('post-plc.soap.timeout', 5);
    $factory = new RecordingSoapClientFactory(ScriptedSoapClient::returning(new stdClass));

    // The test case replaces the factory with one that refuses to build clients; register the package's bindings again.
    app()->register(LaravelPostPlcServiceProvider::class, force: true);

    expect(app(SoapClientFactory::class))->toBeInstanceOf(DefaultSoapClientFactory::class);

    app()->instance(SoapClientFactory::class, $factory);
    app()->forgetInstance(PlcTransport::class);
    app(PlcTransport::class)->call(TRANSPORT_TEST_LOCATION, ServiceMethods::PerformEndOfDay, []);

    expect(app(PlcTransport::class))->toBeInstanceOf(SoapPlcTransport::class)
        ->and($factory->made)->toBe([['wsdl' => '/srv/plc/ShippingService.wsdl', 'location' => TRANSPORT_TEST_LOCATION]]);
});
