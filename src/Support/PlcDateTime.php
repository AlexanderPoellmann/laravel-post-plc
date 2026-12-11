<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Support;

use AlexanderPoellmann\LaravelPostPlc\Configuration\ConfigValue;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use InvalidArgumentException;

/**
 * Formats dates for PLC `xs:dateTime` fields, and reads the dates of tracking responses.
 *
 * PLC expects Austrian local time without an offset, for example `2025-01-31T13:00:00`.
 * A value with an offset would be converted by the service into its own local time.
 */
final class PlcDateTime
{
    public const string WIRE_FORMAT = 'Y-m-d\TH:i:s';

    /** Used when post-plc.timezone is unset or blank. */
    private const string DEFAULT_TIMEZONE = 'Europe/Vienna';

    /** WIRE_FORMAT as a pattern: no offset, no fractional seconds. */
    private const string WIRE_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/D';

    /** @var array<string, DateTimeZone> */
    private static array $zones = [];

    private const string PATTERN = '/^(?<date>\d{4}-\d{2}-\d{2})(?:[ T](?<time>\d{2}:\d{2})(?::(?<seconds>\d{2})(?:\.(?<fraction>\d+))?)?)?(?<offset>Z|[+-]\d{2}:\d{2})?$/D';

    /**
     * Format a date as PLC `xs:dateTime` in the configured time zone, without an offset.
     *
     * Strings without an offset are taken as local time and are not converted.
     * Strings ending in `Z` or `±HH:MM` and DateTimeInterface values are converted.
     *
     * @throws InvalidArgumentException when the value is not a supported date
     * @throws InvalidPlcConfiguration when the time zone is unknown
     */
    public static function format(DateTimeInterface|string $value, ?string $timezone = null): string
    {
        $zone = self::zone($timezone);

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTimezone($zone)->format(self::WIRE_FORMAT);
        }

        $parsed = self::parse($value);

        if ($parsed === null) {
            throw new InvalidArgumentException(sprintf(
                'The value [%s] is not a valid PLC date. Use Y-m-d, Y-m-d H:i[:s] or Y-m-d\TH:i[:s], optionally with fractional seconds and Z or ±HH:MM.',
                $value,
            ));
        }

        [$date, $hasOffset] = $parsed;

        return ($hasOffset ? $date->setTimezone($zone) : $date)->format(self::WIRE_FORMAT);
    }

    /**
     * Read a date in one of the string forms format() accepts, with its
     * fractional seconds (at most six digits).
     *
     * Without an offset, the string is local time in the configured time zone.
     * A string with an offset keeps its time and offset; when the configured
     * time zone has the same offset at that moment, the result is in that zone.
     *
     * @throws InvalidArgumentException when the string is not a supported date; the message does not contain it
     * @throws InvalidPlcConfiguration when the time zone is unknown
     */
    public static function read(string $value): CarbonImmutable
    {
        $zone = self::zone(null);
        $parsed = self::parse($value);

        if ($parsed === null) {
            throw new InvalidArgumentException('The value is not a date in a supported format.');
        }

        [$date, $hasOffset] = $parsed;

        if (! $hasOffset) {
            return new CarbonImmutable($date->format('Y-m-d H:i:s.u'), $zone);
        }

        $local = $date->setTimezone($zone);

        return CarbonImmutable::instance($local->getOffset() === $date->getOffset() ? $local : $date);
    }

    public static function isValid(DateTimeInterface|string|null $value): bool
    {
        if ($value instanceof DateTimeInterface) {
            return true;
        }

        return $value !== null && self::parse($value) !== null;
    }

    /** Whether the string is a valid date in WIRE_FORMAT, as PLC expects it in a request. */
    public static function isWireFormat(?string $value): bool
    {
        return $value !== null && preg_match(self::WIRE_PATTERN, $value) === 1 && self::isValid($value);
    }

    /**
     * @return array{DateTimeImmutable, bool}|null the parsed date, and whether the string carried an offset
     */
    private static function parse(string $value): ?array
    {
        if (preg_match(self::PATTERN, $value, $matches) !== 1) {
            return null;
        }

        $time = ($matches['time'] ?? '') === '' ? '00:00' : $matches['time'];
        $seconds = ($matches['seconds'] ?? '') === '' ? '00' : $matches['seconds'];
        $local = $matches['date'].' '.$time.':'.$seconds;
        $fraction = substr(str_pad($matches['fraction'] ?? '', 6, '0'), 0, 6);
        $offset = $matches['offset'] ?? '';

        if ($offset === '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $local.'.'.$fraction, new DateTimeZone('UTC'));

            return $date !== false && $date->format('Y-m-d H:i:s') === $local ? [$date, false] : null;
        }

        $offset = in_array($offset, ['Z', '-00:00'], true) ? '+00:00' : $offset;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.uP', $local.'.'.$fraction.$offset);

        if ($date === false || $date->format('Y-m-d H:i:sP') !== $local.$offset) {
            return null;
        }

        return [$date, true];
    }

    private static function zone(?string $timezone): DateTimeZone
    {
        $name = $timezone ?? config('post-plc.timezone');

        if ($timezone === null && ConfigValue::isBlank($name)) {
            $name = self::DEFAULT_TIMEZONE;
        }

        if (is_string($name) && isset(self::$zones[$name])) {
            return self::$zones[$name];
        }

        if (! is_string($name) || $name === '') {
            throw InvalidPlcConfiguration::invalidTimezone(is_scalar($name) ? (string) $name : get_debug_type($name));
        }

        try {
            $zone = new DateTimeZone($name);
        } catch (Exception) {
            throw InvalidPlcConfiguration::invalidTimezone($name);
        }

        if (! in_array($zone->getName(), DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw InvalidPlcConfiguration::invalidTimezone($name);
        }

        return self::$zones[$name] = $zone;
    }
}
