<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Configuration;

use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;

/**
 * Reads a configuration value after checking that it is a scalar. An array or
 * object, and a scalar that does not parse as the expected kind, throw
 * InvalidPlcConfiguration naming the key, instead of a PHP warning, an error
 * or a silent cast; the message never contains the value, which may be a
 * credential.
 *
 * For int() and bool(), a string that is empty after trimming (a key listed
 * in .env without a value) is not set, like null: the caller's default
 * applies. "0" and "false" are not blank.
 *
 * @internal
 */
final class ConfigValue
{
    /** The hosts on which plain http is allowed: this machine, for local test servers and proxies. */
    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * @return string|null null stays null, so that callers can fall back to another key
     *
     * @throws InvalidPlcConfiguration when the value is an array or object
     */
    public static function string(string $key, mixed $value): ?string
    {
        return $value === null ? null : (string) self::scalar($key, $value, 'a string');
    }

    /**
     * A whole number: an integer, a float without a fraction, or a string of
     * decimal digits with an optional sign, surrounded by optional whitespace
     * ("60", " 60", "+60", "-5"). A leading zero ("060"), a decimal point
     * ("60.0"), an exponent and booleans are refused.
     *
     * @param  int  $default  returned for null and for a blank string
     *
     * @throws InvalidPlcConfiguration when the value is an array or object, is not a whole number, or is below $minimum
     */
    public static function int(string $key, mixed $value, int $default, int $minimum = PHP_INT_MIN): int
    {
        $expected = $minimum === PHP_INT_MIN ? 'a whole number' : sprintf('a whole number of at least %d', $minimum);
        $scalar = self::scalar($key, $value, $expected);

        if ($scalar === null || self::isBlank($scalar)) {
            return $default;
        }

        $int = is_bool($scalar) ? false : filter_var($scalar, FILTER_VALIDATE_INT);

        if ($int === false || $int < $minimum) {
            throw InvalidPlcConfiguration::unreadableValue($key, $expected);
        }

        return $int;
    }

    /**
     * A boolean: true or false, 1 or 0, or one of the strings "1", "true", "on",
     * "yes", "0", "false", "off" and "no" (case-insensitive, surrounding
     * whitespace ignored).
     *
     * @param  bool  $default  returned for null and for a blank string
     *
     * @throws InvalidPlcConfiguration when the value is an array or object, or is none of these
     */
    public static function bool(string $key, mixed $value, bool $default): bool
    {
        $scalar = self::scalar($key, $value, 'true or false');

        if ($scalar === null || self::isBlank($scalar)) {
            return $default;
        }

        $bool = filter_var($scalar, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        if ($bool === null) {
            throw InvalidPlcConfiguration::unreadableValue($key, 'true or false', 'Use true, false, 1, 0, "true", "false", "on", "off", "yes" or "no".');
        }

        return $bool;
    }

    /** Whether a value counts as not set: null, or a string that is empty after trimming. */
    public static function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    /**
     * Requests to Post carry credentials and personal data: an address must use
     * https. Plain http is allowed only for a loopback host.
     *
     * @throws InvalidPlcConfiguration when the URL uses another scheme, or http on another host
     */
    public static function assertHttps(string $key, string $url): void
    {
        $scheme = parse_url(trim($url), PHP_URL_SCHEME);
        $host = parse_url(trim($url), PHP_URL_HOST);
        $scheme = is_string($scheme) ? strtolower($scheme) : null;
        $host = is_string($host) ? strtolower($host) : null;

        if ($scheme === 'https' || ($scheme === 'http' && in_array($host, self::LOOPBACK_HOSTS, true))) {
            return;
        }

        throw InvalidPlcConfiguration::insecureUrl($key);
    }

    /**
     * @throws InvalidPlcConfiguration when the value is an array or object
     */
    private static function scalar(string $key, mixed $value, string $expected): string|int|float|bool|null
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        throw InvalidPlcConfiguration::invalidType($key, $expected, get_debug_type($value));
    }
}
