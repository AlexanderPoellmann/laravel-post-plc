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
     * @throws InvalidPlcConfiguration when a non-empty credential or the identifier has the wrong format, or an endpoint is empty, not an http(s) URL with a host, a WSDL or XSD address (…?wsdl), or a plain http URL on a host other than localhost, 127.0.0.1 or [::1]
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
        self::assertServiceAddress('production', $productionEndpoint, self::endpointKey('production', $profile));
        self::assertServiceAddress('sandbox', $sandboxEndpoint, self::endpointKey('sandbox', $profile));
    }

    /**
     * Without a profile (and without post-plc.default_profile), the top-level
     * settings, each falling back to the legacy services.post-plc key.
     *
     * A profile must define client_id, org_unit_id and org_unit_guid itself;
     * they are never inherited. sandbox, endpoints and identifier fall back to
     * the top-level values when the profile leaves them unset or blank.
     *
     * @throws InvalidPlcConfiguration when the profile name contains a dot, the profile does not exist or lacks a credential, or a value has the wrong format or type (an array or object where a string, number or boolean belongs, or a post-plc.default_profile that is not a string)
     */
    public static function fromConfig(?string $profile = null): self
    {
        if ($profile === null) {
            $profile = config('post-plc.default_profile');

            if ($profile !== null && ! is_string($profile)) {
                throw InvalidPlcConfiguration::invalidType('post-plc.default_profile', 'a string', get_debug_type($profile));
            }
        }

        if ($profile === null || $profile === '') {
            return new self(
                identifier: self::firstFilled([
                    'post-plc.identifier' => config('post-plc.identifier'),
                    'services.post-plc.identifier' => config('services.post-plc.identifier'),
                ]),
                clientId: self::topLevelString('post-plc.client_id', 'services.post-plc.client-id'),
                orgUnitId: self::topLevelString('post-plc.org_unit_id', 'services.post-plc.org-unit-id'),
                orgUnitGuid: self::topLevelString('post-plc.org_unit_guid', 'services.post-plc.org-unit-guid'),
                sandbox: self::topLevelSandbox(),
                productionEndpoint: self::topLevelEndpoint('production', self::PRODUCTION_ENDPOINT),
                sandboxEndpoint: self::topLevelEndpoint('sandbox', self::SANDBOX_ENDPOINT),
            );
        }

        if (str_contains($profile, '.')) {
            throw InvalidPlcConfiguration::profileNameWithDot($profile);
        }

        $values = config("post-plc.profiles.{$profile}");

        if (! is_array($values)) {
            throw InvalidPlcConfiguration::unknownProfile($profile);
        }

        $key = static fn (string $name): string => "post-plc.profiles.{$profile}.{$name}";

        $credentials = [];

        foreach (self::CREDENTIAL_KEYS as $name) {
            $credentials[$name] = ConfigValue::string($key($name), $values[$name] ?? null) ?? '';
        }

        $missing = array_keys(array_filter($credentials, static fn (string $value): bool => trim($value) === ''));

        if ($missing !== []) {
            throw InvalidPlcConfiguration::incompleteProfile($profile, $missing);
        }

        $endpoints = $values['endpoints'] ?? [];

        if (! is_array($endpoints)) {
            throw InvalidPlcConfiguration::invalidType($key('endpoints'), 'an array', get_debug_type($endpoints));
        }

        return new self(
            identifier: self::firstFilled([
                $key('identifier') => $values['identifier'] ?? null,
                'post-plc.identifier' => config('post-plc.identifier'),
                'services.post-plc.identifier' => config('services.post-plc.identifier'),
            ]),
            clientId: $credentials['client_id'],
            orgUnitId: $credentials['org_unit_id'],
            orgUnitGuid: $credentials['org_unit_guid'],
            sandbox: ConfigValue::isBlank($values['sandbox'] ?? null)
                ? self::topLevelSandbox()
                : ConfigValue::bool($key('sandbox'), $values['sandbox'], false),
            productionEndpoint: self::optionalEndpoint('production', $key('endpoints.production'), $endpoints['production'] ?? null)
                ?? self::topLevelEndpoint('production', self::PRODUCTION_ENDPOINT),
            sandboxEndpoint: self::optionalEndpoint('sandbox', $key('endpoints.sandbox'), $endpoints['sandbox'] ?? null)
                ?? self::topLevelEndpoint('sandbox', self::SANDBOX_ENDPOINT),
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

    /** post-plc.sandbox; when it is unset or blank, the legacy services.post-plc.sandbox, then false. */
    private static function topLevelSandbox(): bool
    {
        $value = config('post-plc.sandbox');

        return ConfigValue::isBlank($value)
            ? ConfigValue::bool('services.post-plc.sandbox', config('services.post-plc.sandbox', false), false)
            : ConfigValue::bool('post-plc.sandbox', $value, false);
    }

    /** The key's value, falling back to the legacy key, or an empty string. */
    private static function topLevelString(string $key, string $legacyKey): string
    {
        return ConfigValue::string($key, config($key))
            ?? ConfigValue::string($legacyKey, config($legacyKey))
            ?? '';
    }

    /** post-plc.endpoints.{$environment}; when it is unset or blank, Post's service address. */
    private static function topLevelEndpoint(string $environment, string $default): string
    {
        $key = "post-plc.endpoints.{$environment}";

        return self::optionalEndpoint($environment, $key, config($key)) ?? $default;
    }

    /**
     * The endpoint under $key, checked where it is read, so that an error names
     * the key that holds it; null when it is not set.
     *
     * @throws InvalidPlcConfiguration when the value is not a scalar or not a valid service address
     */
    private static function configuredEndpoint(string $environment, string $key, mixed $value): ?string
    {
        $endpoint = ConfigValue::string($key, $value);

        if ($endpoint !== null) {
            self::assertServiceAddress($environment, $endpoint, $key);
        }

        return $endpoint;
    }

    /**
     * The endpoint under $key; null when it is not set or blank, so that the
     * next setting applies: the top-level endpoint for a profile, Post's
     * service address for the top level.
     *
     * @throws InvalidPlcConfiguration when the value is not a scalar or not a valid service address
     */
    private static function optionalEndpoint(string $environment, string $key, mixed $value): ?string
    {
        return ConfigValue::isBlank($value) ? null : self::configuredEndpoint($environment, $key, $value);
    }

    /** The key an endpoint of a directly constructed configuration is reported under. */
    private static function endpointKey(string $environment, ?string $profile): string
    {
        return $profile === null ? "post-plc.endpoints.{$environment}" : "post-plc.profiles.{$profile}.endpoints.{$environment}";
    }

    /**
     * The first value that is set and not blank, or null.
     *
     * @param  array<string, mixed>  $values  the values by configuration key
     */
    private static function firstFilled(array $values): ?string
    {
        foreach ($values as $key => $value) {
            $string = ConfigValue::string($key, $value);

            if ($string !== null && trim($string) !== '') {
                return $string;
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

    private static function assertServiceAddress(string $environment, string $endpoint, string $key): void
    {
        $example = $environment === 'sandbox' ? self::SANDBOX_ENDPOINT : self::PRODUCTION_ENDPOINT;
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

        ConfigValue::assertHttps($key, $address);
    }
}
