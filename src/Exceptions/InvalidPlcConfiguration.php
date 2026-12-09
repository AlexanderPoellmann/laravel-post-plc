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
}
