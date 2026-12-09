<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests;

use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlcServiceProvider;
use LogicException;
use Orchestra\Testbench\TestCase as Orchestra;
use SoapClient;
use Spatie\LaravelData\LaravelDataServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            LaravelDataServiceProvider::class,
            LaravelPostPlcServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('post-plc.client_id', '123456');
        $app['config']->set('post-plc.org_unit_id', '654321');
        $app['config']->set('post-plc.org_unit_guid', '00000000-0000-0000-0000-000000000001');
        $app['config']->set('post-plc.identifier', 'PLC Tests');
        $app['config']->set('post-plc.sandbox', true);

        // The default transport would send real requests to Post's sandbox.
        $app->instance(SoapClientFactory::class, new class implements SoapClientFactory
        {
            public function make(string $wsdl, string $location): SoapClient
            {
                throw new LogicException('Tests must fake the PLC transport (PlcSoapFake::install() or LaravelPostPlc::fake()).');
            }
        });
    }
}
