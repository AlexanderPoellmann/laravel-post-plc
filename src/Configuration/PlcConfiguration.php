<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Configuration;

use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use InvalidArgumentException;

final readonly class PlcConfiguration
{
    public const string PRODUCTION_ENDPOINT = 'https://plc.post.at/Post.Webservice/ShippingService.svc/secure';

    public const string SANDBOX_ENDPOINT = 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure';

    /**
     * @param  string  $productionEndpoint  the production service address, sent as SoapClient's location
     * @param  string  $sandboxEndpoint  the sandbox service address, sent as SoapClient's location
     *
     * @throws InvalidPlcConfiguration when an endpoint is empty, not an http(s) URL with a host, or a WSDL or XSD address (…?wsdl)
     */
    public function __construct(
        public string $identifier,
        public string $clientId,
        public string $orgUnitId,
        public string $orgUnitGuid,
        public bool $sandbox,
        public string $productionEndpoint,
        public string $sandboxEndpoint,
        public ?string $profile = null,
    ) {
        self::assertServiceAddress('production', $productionEndpoint, self::PRODUCTION_ENDPOINT);
        self::assertServiceAddress('sandbox', $sandboxEndpoint, self::SANDBOX_ENDPOINT);
    }

    public static function fromConfig(?string $profile = null): self
    {
        $profile ??= config('post-plc.default_profile');
        $values = [];

        if (is_string($profile) && $profile !== '') {
            $values = config("post-plc.profiles.{$profile}");

            if (! is_array($values)) {
                throw new InvalidArgumentException(sprintf('PLC profile [%s] is not configured.', $profile));
            }
        }

        return new self(
            identifier: (string) ($values['identifier'] ?? config('post-plc.identifier') ?? config('services.post-plc.identifier') ?? config('app.name', 'Laravel-Post-PLC')),
            clientId: (string) ($values['client_id'] ?? config('post-plc.client_id') ?? config('services.post-plc.client-id', '')),
            orgUnitId: (string) ($values['org_unit_id'] ?? config('post-plc.org_unit_id') ?? config('services.post-plc.org-unit-id', '')),
            orgUnitGuid: (string) ($values['org_unit_guid'] ?? config('post-plc.org_unit_guid') ?? config('services.post-plc.org-unit-guid', '')),
            sandbox: (bool) ($values['sandbox'] ?? config('post-plc.sandbox') ?? config('services.post-plc.sandbox', false)),
            productionEndpoint: (string) ($values['endpoints']['production'] ?? config('post-plc.endpoints.production') ?? self::PRODUCTION_ENDPOINT),
            sandboxEndpoint: (string) ($values['endpoints']['sandbox'] ?? config('post-plc.endpoints.sandbox') ?? self::SANDBOX_ENDPOINT),
            profile: is_string($profile) && $profile !== '' ? $profile : null,
        );
    }

    /** The service address of the selected environment. */
    public function endpoint(): string
    {
        return $this->sandbox ? $this->sandboxEndpoint : $this->productionEndpoint;
    }

    /** @return array{clientID: string, orgUnitID: string, orgUnitGuid: string} */
    public function credentials(): array
    {
        return [
            'clientID' => $this->clientId,
            'orgUnitID' => $this->orgUnitId,
            'orgUnitGuid' => $this->orgUnitGuid,
        ];
    }

    public function isConfigured(): bool
    {
        return $this->clientId !== ''
            && $this->orgUnitId !== ''
            && $this->orgUnitGuid !== '';
    }

    public function cacheIdentity(): string
    {
        return hash('sha256', implode('|', [
            $this->endpoint(),
            $this->clientId,
            $this->orgUnitId,
            $this->orgUnitGuid,
        ]));
    }

    private static function assertServiceAddress(string $environment, string $endpoint, string $example): void
    {
        $address = trim($endpoint);

        if ($address === '') {
            throw InvalidPlcConfiguration::invalidEndpoint($environment, $endpoint, $example);
        }

        if (preg_match('/[?&](?:single)?wsdl|[?&]xsd=/i', $address) === 1) {
            throw InvalidPlcConfiguration::wsdlEndpoint($environment, $endpoint, $example);
        }

        $scheme = parse_url($address, PHP_URL_SCHEME);
        $host = parse_url($address, PHP_URL_HOST);

        if (! is_string($scheme) || ! in_array(strtolower($scheme), ['http', 'https'], true) || ! is_string($host) || $host === '') {
            throw InvalidPlcConfiguration::invalidEndpoint($environment, $endpoint, $example);
        }
    }
}
