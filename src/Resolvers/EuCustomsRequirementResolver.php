<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Resolvers;

use AlexanderPoellmann\LaravelPostPlc\Configuration\ConfigValue;
use AlexanderPoellmann\LaravelPostPlc\Contracts\CustomsRequirementResolver;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\AddressRow;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;

final class EuCustomsRequirementResolver implements CustomsRequirementResolver
{
    /** @var list<string> */
    private array $euCountryCodes;

    /**
     * @param  list<string>|null  $euCountryCodes  null reads post-plc.customs.eu_country_codes
     *
     * @throws InvalidPlcConfiguration when a configured country code is an array or object
     */
    public function __construct(?array $euCountryCodes = null)
    {
        $configured = $euCountryCodes ?? config('post-plc.customs.eu_country_codes', []);
        $configured = is_array($configured) ? $configured : [];

        $codes = [];
        foreach ($configured as $index => $country) {
            $codes[] = strtoupper(ConfigValue::string("post-plc.customs.eu_country_codes.{$index}", $country) ?? '');
        }

        $this->euCountryCodes = array_values(array_unique($codes));
    }

    public function requiresCustoms(?AddressRow $sender, AddressRow $recipient): bool
    {
        $origin = $sender?->countryCode() ?: 'AT';
        $destination = $recipient->countryCode();

        if ($origin === $destination) {
            return false;
        }

        return ! (in_array($origin, $this->euCountryCodes, true)
            && in_array($destination, $this->euCountryCodes, true));
    }
}
