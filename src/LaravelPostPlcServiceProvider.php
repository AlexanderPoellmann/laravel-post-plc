<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc;

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Contracts\CustomsRequirementResolver;
use AlexanderPoellmann\LaravelPostPlc\Contracts\PlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Policies\ServicePolicy;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServicesResolver;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\EuCustomsRequirementResolver;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnLabelService;
use AlexanderPoellmann\LaravelPostPlc\Returns\ReturnShipmentFactory;
use AlexanderPoellmann\LaravelPostPlc\Shipping\PostPlcShippingAdapter;
use AlexanderPoellmann\LaravelPostPlc\Transport\DefaultSoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\Transport\SoapPlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Validation\PickupOrderValidator;
use AlexanderPoellmann\LaravelPostPlc\Validation\ShipmentValidator;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class LaravelPostPlcServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-post-plc')
            ->hasConfigFile('post-plc');
    }

    public function registeringPackage(): void
    {
        $this->app->bind(SoapClientFactory::class, fn (): SoapClientFactory => DefaultSoapClientFactory::fromConfig());
        $this->app->singleton(PlcTransport::class, fn ($app): PlcTransport => SoapPlcTransport::fromConfig($app->make(SoapClientFactory::class)));
        $this->app->singleton(CustomsRequirementResolver::class, EuCustomsRequirementResolver::class);

        $this->app->scoped(LaravelPostPlc::class, fn ($app): LaravelPostPlc => new LaravelPostPlc(
            configuration: PlcConfiguration::fromConfig(),
            transport: $app->make(PlcTransport::class),
        ));

        $this->app->singleton(PickupOrderValidator::class);

        $this->app->singleton(ShipmentValidator::class);
        $this->app->scoped(ServicePolicy::class, fn (): ServicePolicy => ServicePolicy::fromConfig());
        $this->app->scoped(AllowedServicesResolver::class);
        $this->app->scoped(ReturnShipmentFactory::class);
        $this->app->scoped(ReturnLabelService::class);
        $this->app->scoped(PostPlcShippingAdapter::class);
        $this->app->tag([PostPlcShippingAdapter::class], 'shipping.adapters');
    }
}
