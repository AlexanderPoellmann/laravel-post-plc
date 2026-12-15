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
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\CacheTrackingFeedState;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\PhpseclibSftpConnection;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\SftpConnection;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedFetcher;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedParser;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedState;
use AlexanderPoellmann\LaravelPostPlc\Tracking\ParcelTracker;
use AlexanderPoellmann\LaravelPostPlc\Transport\DefaultSoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Validation\PickupOrderValidator;
use AlexanderPoellmann\LaravelPostPlc\Validation\ShipmentValidator;
use Illuminate\Support\Facades\Artisan;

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
        ->and(app(ReturnLabelService::class))->toBeInstanceOf(ReturnLabelService::class)
        ->and(app(ParcelTracker::class))->toBeInstanceOf(ParcelTracker::class)
        ->and(app(TrackingFeedFetcher::class))->toBeInstanceOf(TrackingFeedFetcher::class)
        ->and(app(TrackingFeedParser::class))->toBeInstanceOf(TrackingFeedParser::class)
        ->and(app(TrackingFeedState::class))->toBeInstanceOf(CacheTrackingFeedState::class)
        ->and(app(SftpConnection::class))->toBeInstanceOf(PhpseclibSftpConnection::class)
        ->and(Artisan::all())->toHaveKey('post-plc:tracking-feed:unblock');
});

it('rejects building a real SoapClient in tests that do not fake the transport', function (): void {
    expect(fn () => app(LaravelPostPlc::class)->request(ServiceMethods::PerformEndOfDay, []))
        ->toThrow(LogicException::class, 'Tests must fake the PLC transport');
});

it('falls back to the legacy services configuration', function (): void {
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

it('reads the legacy credentials when the top-level ones are blank, as when they are unset', function (string $blank): void {
    config()->set('post-plc.client_id', $blank);
    config()->set('post-plc.org_unit_id', $blank);
    config()->set('post-plc.org_unit_guid', $blank);
    config()->set('services.post-plc.client-id', '423456');
    config()->set('services.post-plc.org-unit-id', '854321');
    config()->set('services.post-plc.org-unit-guid', '00000000-0000-0000-0000-000000000004');

    $configuration = PlcConfiguration::fromConfig();

    expect($configuration->clientId)->toBe('423456')
        ->and($configuration->orgUnitId)->toBe('854321')
        ->and($configuration->orgUnitGuid)->toBe('00000000-0000-0000-0000-000000000004')
        ->and($configuration->isConfigured())->toBeTrue();
})->with(['empty' => [''], 'blank' => ['   ']]);

it('treats blank top-level and legacy credentials as missing', function (string $blank): void {
    config()->set('post-plc.client_id', $blank);
    config()->set('post-plc.org_unit_id', $blank);
    config()->set('post-plc.org_unit_guid', $blank);
    config()->set('services.post-plc.client-id', $blank);
    config()->set('services.post-plc.org-unit-id', $blank);
    config()->set('services.post-plc.org-unit-guid', $blank);

    $configuration = PlcConfiguration::fromConfig();

    expect($configuration->credentials())->toBe(['clientID' => '', 'orgUnitID' => '', 'orgUnitGuid' => ''])
        ->and($configuration->isConfigured())->toBeFalse();
})->with(['empty' => [''], 'blank' => ['   ']]);

it('identifies cached capabilities by the service address', function (): void {
    $configuration = PlcConfiguration::fromConfig();

    expect($configuration->cacheIdentity())->toBe(hash('sha256', implode('|', [
        'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure',
        TEST_CLIENT_ID,
        TEST_ORG_UNIT_ID,
        TEST_ORG_UNIT_GUID,
    ])));
});
