<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc;

use AlexanderPoellmann\LaravelPostPlc\Commands\UnblockTrackingFeedCommand;
use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Configuration\TrackingConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Configuration\TrackingFeedConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Contracts\CustomsRequirementResolver;
use AlexanderPoellmann\LaravelPostPlc\Contracts\PlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Policies\ServicePolicy;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServicesResolver;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\EuCustomsRequirementResolver;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnLabelService;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnShipmentFactory;
use AlexanderPoellmann\LaravelPostPlc\Shipping\PostPlcShippingAdapter;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\CacheTrackingFeedState;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\PhpseclibSftpConnection;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\SftpConnection;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedFetcher;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedParser;
use AlexanderPoellmann\LaravelPostPlc\Tracking\Feed\TrackingFeedState;
use AlexanderPoellmann\LaravelPostPlc\Tracking\ParcelTracker;
use AlexanderPoellmann\LaravelPostPlc\Transport\DefaultSoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Transport\SoapPlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Validation\PickupOrderValidator;
use AlexanderPoellmann\LaravelPostPlc\Validation\ShipmentValidator;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class LaravelPostPlcServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-post-plc')
            ->hasConfigFile('post-plc')
            ->hasCommand(UnblockTrackingFeedCommand::class);
    }

    public function registeringPackage(): void
    {
        $this->app->bind(SoapClientFactory::class, fn (): SoapClientFactory => DefaultSoapClientFactory::fromConfig());
        $this->app->singleton(PlcTransport::class, fn ($app): PlcTransport => SoapPlcTransport::fromConfig($app->make(SoapClientFactory::class)));
        $this->app->singleton(CustomsRequirementResolver::class, EuCustomsRequirementResolver::class);

        // No transport is passed: the client resolves PlcTransport for each call, so a
        // transport bound later (LaravelPostPlc::fake()) reaches clients that already exist.
        $this->app->scoped(LaravelPostPlc::class, fn (): LaravelPostPlc => new LaravelPostPlc(
            configuration: PlcConfiguration::fromConfig(),
        ));

        $this->app->singleton(PickupOrderValidator::class);

        $this->app->singleton(ShipmentValidator::class);
        $this->app->scoped(ServicePolicy::class, fn (): ServicePolicy => ServicePolicy::fromConfig());
        $this->app->scoped(AllowedServicesResolver::class);
        $this->app->scoped(ReturnShipmentFactory::class);
        $this->app->scoped(ReturnLabelService::class);
        $this->app->scoped(PostPlcShippingAdapter::class);
        $this->app->scoped(ParcelTracker::class, fn ($app): ParcelTracker => new ParcelTracker(
            configuration: TrackingConfiguration::fromConfig(),
            cache: $app->make(CacheRepository::class),
            limiter: $app->make(RateLimiter::class),
        ));
        $this->app->scoped(TrackingFeedConfiguration::class, fn (): TrackingFeedConfiguration => TrackingFeedConfiguration::fromConfig());
        $this->app->scoped(TrackingFeedState::class, fn ($app): TrackingFeedState => new CacheTrackingFeedState(
            cache: $app->make(CacheFactory::class)->store($app->make(TrackingFeedConfiguration::class)->cacheStore),
            identity: $app->make(TrackingFeedConfiguration::class)->stateIdentity(),
        ));
        // Not shared: each run needs a connection of its own.
        $this->app->bind(SftpConnection::class, PhpseclibSftpConnection::class);
        $this->app->singleton(TrackingFeedParser::class);
        $this->app->scoped(TrackingFeedFetcher::class, fn ($app): TrackingFeedFetcher => new TrackingFeedFetcher(
            configuration: $app->make(TrackingFeedConfiguration::class),
            state: $app->make(TrackingFeedState::class),
            connections: static fn (): SftpConnection => $app->make(SftpConnection::class),
        ));
        $this->app->tag([PostPlcShippingAdapter::class], 'shipping.adapters');
    }
}
