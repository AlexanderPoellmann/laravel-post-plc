<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap;

use AlexanderPoellmann\LaravelPostPlc\Contracts\SoapClientFactory;
use SoapClient;

/**
 * Hands out a prepared SoapClient and records what it was asked to create.
 */
final class RecordingSoapClientFactory implements SoapClientFactory
{
    /** @var list<array{wsdl: string, location: string}> */
    public array $made = [];

    public function __construct(private readonly SoapClient $client) {}

    public function make(string $wsdl, string $location): SoapClient
    {
        $this->made[] = ['wsdl' => $wsdl, 'location' => $location];

        return $this->client;
    }
}
