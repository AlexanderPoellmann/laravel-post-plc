<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Exceptions;

use InvalidArgumentException;

/**
 * The PLC configuration is incomplete or invalid. A message names the
 * configuration key and, for a profile, the profile, but never the value of a
 * credential or an endpoint: a credential is secret, and an address can carry
 * credentials in its user information.
 */
final class InvalidPlcConfiguration extends InvalidArgumentException
{
    public static function missingCredentials(): self
    {
        return new self('The PLC credentials are incomplete. Configure client_id, org_unit_id and org_unit_guid.');
    }

    /** @param  non-empty-list<string>  $keys  the missing keys under post-plc.tracking */
    public static function missingTrackingCredentials(array $keys): self
    {
        return new self(sprintf('Tracking is not configured. Set %s.', self::listKeys(self::trackingKeys($keys))));
    }

    /** Austrian Post responded to a tracking request with status 401. */
    public static function trackingCredentialsRefused(): self
    {
        return new self(sprintf(
            'Austrian Post refused the tracking credentials (status 401). Check %s.',
            self::listKeys(self::trackingKeys(['username', 'password'])),
        ));
    }

    public static function unknownProfile(string $profile): self
    {
        return new self(sprintf('PLC profile [%s] is not configured. Define it under post-plc.profiles.', $profile));
    }

    public static function profileNameWithDot(string $profile): self
    {
        return new self(sprintf(
            'PLC profile names cannot contain a dot, but [%s] does. config() reads a dot as a nested key, so post-plc.profiles.%s would not find the profile. Rename it, such as [%s].',
            $profile,
            $profile,
            str_replace('.', '-', $profile),
        ));
    }

    public static function invalidType(string $key, string $expected, string $type): self
    {
        return new self(sprintf(
            'The PLC configuration value %s must be %s, but it is of type %s.',
            $key,
            $expected,
            $type,
        ));
    }

    public static function unreadableValue(string $key, string $expected, ?string $hint = null): self
    {
        return new self(rtrim(sprintf(
            'The PLC configuration value %s must be %s, but its value cannot be read as such. %s',
            $key,
            $expected,
            $hint ?? '',
        )));
    }

    public static function insecureUrl(string $key): self
    {
        return new self(sprintf(
            'The PLC configuration value %s must be an https URL. Requests to PLC carry credentials and personal data, so plain http is allowed only for localhost, 127.0.0.1 and [::1].',
            $key,
        ));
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

    public static function invalidNumericId(string $key, ?string $profile): self
    {
        return new self(sprintf(
            'The PLC %s of %s is not valid. PLC expects a whole number from 1 to 2147483647, written with digits only.',
            $key,
            self::source($profile),
        ));
    }

    public static function invalidOrgUnitGuid(?string $profile): self
    {
        return new self(sprintf(
            'The PLC org_unit_guid of %s is not valid. PLC expects a GUID such as 00000000-0000-0000-0000-000000000000 (hexadecimal digits in groups of 8, 4, 4, 4 and 12).',
            self::source($profile),
        ));
    }

    public static function identifierTooLong(?string $profile, int $maxLength): self
    {
        return new self(sprintf(
            'The PLC identifier of %1$s is longer than %2$d characters. The package sends it as CustomerProduct, which allows at most %2$d characters. Shorten it, such as [Shop AT], or leave it unset.',
            self::source($profile),
            $maxLength,
        ));
    }

    public static function wsdlEndpoint(string $key, string $example): self
    {
        return new self(sprintf(
            'The PLC configuration value %s%s is a WSDL address, but it must be the service address, such as %s. The WSDL is bundled with the package; set post-plc.soap.wsdl (PLC_WSDL) only to use another copy.',
            $key,
            self::environmentVariable($key),
            $example,
        ));
    }

    public static function invalidEndpoint(string $key, string $example): self
    {
        return new self(sprintf(
            'The PLC configuration value %s%s must be an https URL with a host, such as %s.',
            $key,
            self::environmentVariable($key),
            $example,
        ));
    }

    public static function ipAddressAsHost(string $key, string $example): self
    {
        return new self(sprintf(
            'The PLC configuration value %s%s must be a host name, such as %s, not an IP address. Austrian Post requires the DNS name.',
            $key,
            self::environmentVariable($key),
            $example,
        ));
    }

    public static function invalidHostKeyFingerprint(string $key): self
    {
        return new self(sprintf(
            'The PLC configuration value %s%s must be the SHA256 fingerprint of the server\'s host key, as ssh-keygen -lf prints it: SHA256: followed by 43 characters.',
            $key,
            self::environmentVariable($key),
        ));
    }

    public static function invalidTimezone(string $timezone): self
    {
        return new self(sprintf('The time zone [%s] is not a known time zone identifier. Set post-plc.timezone (PLC_TIMEZONE) to an identifier such as Europe/Vienna.', $timezone));
    }

    private static function source(?string $profile): string
    {
        return $profile === null
            ? 'the top-level configuration'
            : sprintf('profile [%s]', $profile);
    }

    /**
     * The full keys with their environment variables.
     *
     * @param  non-empty-list<string>  $keys
     * @return non-empty-list<string>
     */
    private static function trackingKeys(array $keys): array
    {
        return array_map(
            static fn (string $key): string => sprintf('post-plc.tracking.%s (PLC_TRACKING_%s)', $key, strtoupper($key)),
            $keys,
        );
    }

    /** The environment variable that sets an endpoint outside the profiles, in parentheses; empty for other keys. */
    private static function environmentVariable(string $key): string
    {
        return match ($key) {
            'post-plc.endpoints.production' => ' (PLC_ENDPOINT)',
            'post-plc.endpoints.sandbox' => ' (PLC_SANDBOX_ENDPOINT)',
            'post-plc.tracking.endpoint' => ' (PLC_TRACKING_ENDPOINT)',
            'post-plc.tracking_feed.host' => ' (PLC_TRACKING_FEED_HOST)',
            'post-plc.tracking_feed.host_key_fingerprint' => ' (PLC_TRACKING_FEED_HOST_KEY_FINGERPRINT)',
            default => '',
        };
    }

    /** @param  non-empty-list<string>  $keys */
    private static function listKeys(array $keys): string
    {
        $last = array_pop($keys);

        return $keys === [] ? $last : implode(', ', $keys).' and '.$last;
    }
}
