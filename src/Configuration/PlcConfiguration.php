<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Configuration;

use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;

final readonly class PlcConfiguration
{
    public const string PRODUCTION_ENDPOINT = 'https://plc.post.at/Post.Webservice/ShippingService.svc/secure';

    public const string SANDBOX_ENDPOINT = 'https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure';

    /** Post's CustomerProduct ("Kunden System Information") allows at most 15 characters. */
    public const int IDENTIFIER_MAX_LENGTH = 15;

    /** The credentials a profile must define itself. */
    public const array CREDENTIAL_KEYS = ['client_id', 'org_unit_id', 'org_unit_guid'];

    /** The largest xs:int, the type of ClientID and OrgUnitID in Post's schema. */
    private const int MAX_ID = 2147483647;

    /** The ser:guid pattern of Post's schema (ShippingService.xsd1.xsd). */
    private const string GUID_PATTERN = '/^[\da-f]{8}-[\da-f]{4}-[\da-f]{4}-[\da-f]{4}-[\da-f]{12}$/Di';

    /** Sent as CustomerProduct when set; null or blank sends no CustomerProduct. */
    public ?string $identifier;

    /**
     * Empty credentials are allowed, so that isConfigured() can report an
     * unconfigured install. A non-empty credential must have PLC's format.
     *
     * @param  ?string  $identifier  at most 15 characters; null or blank sends no CustomerProduct
     * @param  string  $clientId  digits only, 1 to 2147483647, or empty
     * @param  string  $orgUnitId  digits only, 1 to 2147483647, or empty
     * @param  string  $orgUnitGuid  a GUID, or empty
     * @param  string  $productionEndpoint  the production service address, sent as SoapClient's location
     * @param  string  $sandboxEndpoint  the sandbox service address, sent as SoapClient's location
     *
     * @throws InvalidPlcConfiguration when a non-empty credential or the identifier has the wrong format, or an endpoint is empty, not an http(s) URL with a host, or a WSDL or XSD address (…?wsdl)
     */
    public function __construct(
        ?string $identifier,
        public string $clientId,
        public string $orgUnitId,
        public string $orgUnitGuid,
        public bool $sandbox,
        public string $productionEndpoint,
        public string $sandboxEndpoint,
        public ?string $profile = null,
    ) {
        $this->identifier = $identifier === null || trim($identifier) === '' ? null : $identifier;

        self::assertNumericId('client_id', $clientId, $profile);
        self::assertNumericId('org_unit_id', $orgUnitId, $profile);
        self::assertOrgUnitGuid($orgUnitGuid, $profile);
        self::assertIdentifier($this->identifier, $profile);
        self::assertServiceAddress('production', $productionEndpoint, self::PRODUCTION_ENDPOINT);
        self::assertServiceAddress('sandbox', $sandboxEndpoint, self::SANDBOX_ENDPOINT);
    }

    /**
     * Without a profile (and without post-plc.default_profile), the top-level
     * settings, each falling back to the legacy services.post-plc key.
     *
     * A profile must define client_id, org_unit_id and org_unit_guid itself;
     * they are never inherited. sandbox, endpoints and identifier fall back to
     * the top-level values.
     *
     * @throws InvalidPlcConfiguration when the profile does not exist, lacks a credential, or a value has the wrong format
     */
    public static function fromConfig(?string $profile = null): self
    {
        $profile ??= config('post-plc.default_profile');

        if (! is_string($profile) || $profile === '') {
            return new self(
                identifier: self::firstFilled(config('post-plc.identifier'), config('services.post-plc.identifier')),
                clientId: (string) (config('post-plc.client_id') ?? config('services.post-plc.client-id', '')),
                orgUnitId: (string) (config('post-plc.org_unit_id') ?? config('services.post-plc.org-unit-id', '')),
                orgUnitGuid: (string) (config('post-plc.org_unit_guid') ?? config('services.post-plc.org-unit-guid', '')),
                sandbox: self::topLevelSandbox(),
                productionEndpoint: (string) (config('post-plc.endpoints.production') ?? self::PRODUCTION_ENDPOINT),
                sandboxEndpoint: (string) (config('post-plc.endpoints.sandbox') ?? self::SANDBOX_ENDPOINT),
            );
        }

        $values = config("post-plc.profiles.{$profile}");

        if (! is_array($values)) {
            throw InvalidPlcConfiguration::unknownProfile($profile);
        }

        $missing = array_values(array_filter(
            self::CREDENTIAL_KEYS,
            static fn (string $key): bool => self::isBlank($values[$key] ?? null),
        ));

        if ($missing !== []) {
            throw InvalidPlcConfiguration::incompleteProfile($profile, $missing);
        }

        return new self(
            identifier: self::firstFilled($values['identifier'] ?? null, config('post-plc.identifier'), config('services.post-plc.identifier')),
            clientId: (string) $values['client_id'],
            orgUnitId: (string) $values['org_unit_id'],
            orgUnitGuid: (string) $values['org_unit_guid'],
            sandbox: isset($values['sandbox']) ? (bool) $values['sandbox'] : self::topLevelSandbox(),
            productionEndpoint: (string) ($values['endpoints']['production'] ?? config('post-plc.endpoints.production') ?? self::PRODUCTION_ENDPOINT),
            sandboxEndpoint: (string) ($values['endpoints']['sandbox'] ?? config('post-plc.endpoints.sandbox') ?? self::SANDBOX_ENDPOINT),
            profile: $profile,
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

    private static function topLevelSandbox(): bool
    {
        return (bool) (config('post-plc.sandbox') ?? config('services.post-plc.sandbox', false));
    }

    private static function isBlank(mixed $value): bool
    {
        return $value === null || trim((string) $value) === '';
    }

    /** The first value that is set and not blank, or null. */
    private static function firstFilled(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            if (! self::isBlank($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    private static function assertNumericId(string $key, string $value, ?string $profile): void
    {
        if ($value === '') {
            return;
        }

        $digits = ltrim($value, '0');

        if (preg_match('/^\d+$/D', $value) !== 1 || $digits === '' || strlen($digits) > 10 || (int) $digits > self::MAX_ID) {
            throw InvalidPlcConfiguration::invalidNumericId($key, $profile);
        }
    }

    private static function assertOrgUnitGuid(string $value, ?string $profile): void
    {
        if ($value !== '' && preg_match(self::GUID_PATTERN, $value) !== 1) {
            throw InvalidPlcConfiguration::invalidOrgUnitGuid($profile);
        }
    }

    private static function assertIdentifier(?string $identifier, ?string $profile): void
    {
        if ($identifier !== null && mb_strlen($identifier) > self::IDENTIFIER_MAX_LENGTH) {
            throw InvalidPlcConfiguration::identifierTooLong($profile);
        }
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
