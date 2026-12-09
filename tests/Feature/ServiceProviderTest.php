<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Contracts\CustomsRequirementResolver;
use AlexanderPoellmann\LaravelPostPlc\Contracts\PlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Facades\LaravelPostPlc as PlcFacade;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlcServiceProvider;
use AlexanderPoellmann\LaravelPostPlc\Policies\ServicePolicy;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServicesResolver;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnLabelService;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnShipmentFactory;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Transport\DefaultSoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Validation\PickupOrderValidator;
use AlexanderPoellmann\LaravelPostPlc\Validation\ShipmentValidator;

it('shares the client within a scope and discards response state between scopes', function (): void {
    app()->instance(PlcTransport::class, new FakePlcTransport(['pdfData' => 'private-label']));
    $client = app(LaravelPostPlc::class);
    $resolver = app(AllowedServicesResolver::class);
    $policy = app(ServicePolicy::class);

    PlcFacade::request(ServiceMethods::ImportShipment, []);

    expect(PlcFacade::getResponse())->toBe($client->getResponse())
        ->and(app(LaravelPostPlc::class))->toBe($client);

    app()->forgetScopedInstances();

    expect(app(LaravelPostPlc::class))->not->toBe($client)
        ->and(app(AllowedServicesResolver::class))->not->toBe($resolver)
        ->and(app(ServicePolicy::class))->not->toBe($policy)
        ->and(PlcFacade::getResponse())->toBeNull()
        ->and(PlcFacade::lastMethod())->toBeNull();
});

it('loads package config and registers package services', function (): void {
    // The test case replaces the SoapClientFactory with one that refuses to build clients.
    expect(app(SoapClientFactory::class))->not->toBeInstanceOf(DefaultSoapClientFactory::class);
    app()->register(LaravelPostPlcServiceProvider::class, force: true);

    expect(config('post-plc.endpoints.production'))->toBe('https://plc.post.at/Post.Webservice/ShippingService.svc/secure')
        ->and(config('post-plc.soap'))->toBe(['wsdl' => null, 'connect_timeout' => 10, 'timeout' => 60, 'trace' => false])
        ->and(app(SoapClientFactory::class))->toBeInstanceOf(DefaultSoapClientFactory::class)
        ->and(app(LaravelPostPlc::class))->toBeInstanceOf(LaravelPostPlc::class)
        ->and(app(PlcTransport::class))->toBeInstanceOf(PlcTransport::class)
        ->and(app(CustomsRequirementResolver::class))->toBeInstanceOf(CustomsRequirementResolver::class)
        ->and(app(ShipmentValidator::class))->toBeInstanceOf(ShipmentValidator::class)
        ->and(app(PickupOrderValidator::class))->toBeInstanceOf(PickupOrderValidator::class)
        ->and(app(AllowedServicesResolver::class))->toBeInstanceOf(AllowedServicesResolver::class)
        ->and(app(ServicePolicy::class))->toBeInstanceOf(ServicePolicy::class)
        ->and(app(ReturnShipmentFactory::class))->toBeInstanceOf(ReturnShipmentFactory::class)
        ->and(app(ReturnLabelService::class))->toBeInstanceOf(ReturnLabelService::class);
});

it('refuses to build a real SoapClient in tests that do not fake the transport', function (): void {
    expect(fn () => app(LaravelPostPlc::class)->request(ServiceMethods::PerformEndOfDay, []))
        ->toThrow(LogicException::class, 'Tests must fake the PLC transport');
});

it('keeps the legacy services configuration as a fallback', function (): void {
    config()->set('post-plc.client_id', null);
    config()->set('post-plc.org_unit_id', null);
    config()->set('post-plc.org_unit_guid', null);
    config()->set('post-plc.identifier', null);
    config()->set('post-plc.sandbox', null);
    config()->set('services.post-plc.client-id', '423456');
    config()->set('services.post-plc.org-unit-id', '854321');
    config()->set('services.post-plc.org-unit-guid', '00000000-0000-0000-0000-000000000004');
    config()->set('services.post-plc.identifier', 'legacy-app');
    config()->set('services.post-plc.sandbox', true);

    $configuration = PlcConfiguration::fromConfig();

    expect($configuration->clientId)->toBe('423456')
        ->and($configuration->orgUnitId)->toBe('854321')
        ->and($configuration->orgUnitGuid)->toBe('00000000-0000-0000-0000-000000000004')
        ->and($configuration->isConfigured())->toBeTrue()
        ->and($configuration->identifier)->toBe('legacy-app')
        ->and($configuration->sandbox)->toBeTrue()
        ->and($configuration->endpoint())->toBe('https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure');
});

it('identifies cached capabilities by the service address', function (): void {
    $configuration = PlcConfiguration::fromConfig();

    expect($configuration->cacheIdentity())->toBe(hash('sha256', implode('|', [
        'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure',
        '123456',
        '654321',
        '00000000-0000-0000-0000-000000000001',
    ])));
});
