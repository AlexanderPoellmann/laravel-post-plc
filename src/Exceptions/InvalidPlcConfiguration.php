<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Exceptions;

use InvalidArgumentException;

final class InvalidPlcConfiguration extends InvalidArgumentException
{
    public static function missingCredentials(): self
    {
        return new self('Austrian Post PLC credentials are incomplete. Configure client_id, org_unit_id and org_unit_guid.');
    }

    public static function unknownProfile(string $profile): self
    {
        return new self(sprintf('PLC profile [%s] is not configured. Define it under post-plc.profiles.', $profile));
    }

    /** @param  non-empty-list<string>  $keys */
    public static function incompleteProfile(string $profile, array $keys): self
    {
        return new self(sprintf(
            'PLC profile [%s] does not define %s. A profile must define client_id, org_unit_id and org_unit_guid itself, all three non-empty: credentials are never taken from the top-level configuration.',
            $profile,
            self::listKeys($keys),
        ));
    }

    /**
     * The message names the key and the profile, never the value: the
     * value may be a credential.
     */
    public static function invalidNumericId(string $key, ?string $profile): self
    {
        return new self(sprintf(
            'The PLC %s of %s is not valid. PLC expects a whole number from 1 to 2147483647, written with digits only.',
            $key,
            self::source($profile),
        ));
    }

    /**
     * The message names the key and the profile, never the value: the
     * value is a credential.
     */
    public static function invalidOrgUnitGuid(?string $profile): self
    {
        return new self(sprintf(
            'The PLC org_unit_guid of %s is not valid. PLC expects a GUID such as 00000000-0000-0000-0000-000000000000 (hexadecimal digits in groups of 8, 4, 4, 4 and 12).',
            self::source($profile),
        ));
    }

    public static function identifierTooLong(?string $profile): self
    {
        return new self(sprintf(
            'The PLC identifier of %s is longer than 15 characters. Post sends it as CustomerProduct, which allows at most 15 characters. Shorten it, such as "Shop AT", or leave it unset.',
            self::source($profile),
        ));
    }

    public static function wsdlEndpoint(string $environment, string $endpoint, string $example): self
    {
        return new self(sprintf(
            'The PLC %1$s endpoint "%2$s" is a WSDL address. post-plc.endpoints.%1$s (%3$s) and a profile\'s endpoints.%1$s expect the service address, such as %4$s. The WSDL is bundled with the package; set post-plc.soap.wsdl (PLC_WSDL) only to use another copy.',
            $environment,
            $endpoint,
            $environment === 'sandbox' ? 'PLC_SANDBOX_ENDPOINT' : 'PLC_ENDPOINT',
            $example,
        ));
    }

    public static function invalidEndpoint(string $environment, string $endpoint, string $example): self
    {
        return new self(sprintf(
            'The PLC %1$s endpoint "%2$s" is not a service address. post-plc.endpoints.%1$s (%3$s) and a profile\'s endpoints.%1$s expect an http or https URL with a host, such as %4$s.',
            $environment,
            $endpoint,
            $environment === 'sandbox' ? 'PLC_SANDBOX_ENDPOINT' : 'PLC_ENDPOINT',
            $example,
        ));
    }

    public static function invalidTimezone(string $timezone): self
    {
        return new self(sprintf('"%s" is not a known time zone identifier. Set post-plc.timezone (PLC_TIMEZONE) to an identifier such as Europe/Vienna.', $timezone));
    }

    private static function source(?string $profile): string
    {
        return $profile === null
            ? 'the top-level configuration'
            : sprintf('profile [%s]', $profile);
    }

    /** @param  non-empty-list<string>  $keys */
    private static function listKeys(array $keys): string
    {
        $last = array_pop($keys);

        return $keys === [] ? $last : implode(', ', $keys).' and '.$last;
    }
}
