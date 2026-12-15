<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed;

use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * A weekly time in which Austrian Post's SFTP server must not be contacted,
 * in Vienna time. Austrian Post's own window is Sunday from 15:00 to 17:00.
 */
final readonly class MaintenanceWindow
{
    /** Austrian Post gives its windows in Vienna time. */
    public const string TIMEZONE = 'Europe/Vienna';

    private const array DAYS = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7];

    /**
     * @param  int  $day  the ISO day of the week: 1 for Monday to 7 for Sunday
     * @param  string  $from  the start, as HH:MM, inclusive
     * @param  string  $until  the end, as HH:MM, exclusive; later than $from on the same day
     */
    public function __construct(
        public int $day,
        public string $from,
        public string $until,
    ) {}

    /** Sunday from 15:00 to 17:00. */
    public static function default(): self
    {
        return new self(7, '15:00', '17:00');
    }

    /**
     * A window from the configuration: ['day' => 'sunday', 'from' => '15:00', 'until' => '17:00'].
     *
     * @throws InvalidPlcConfiguration
     */
    public static function fromConfig(string $key, mixed $window): self
    {
        $expected = "a window such as ['day' => 'sunday', 'from' => '15:00', 'until' => '17:00'], with from before until";

        if (! is_array($window) || ! is_string($window['day'] ?? null) || ! is_string($window['from'] ?? null) || ! is_string($window['until'] ?? null)) {
            throw InvalidPlcConfiguration::unreadableValue($key, $expected);
        }

        $day = self::DAYS[strtolower(trim($window['day']))] ?? null;
        $from = trim($window['from']);
        $until = trim($window['until']);
        $time = '/^(?:[01]\d|2[0-3]):[0-5]\d$/D';

        if ($day === null || preg_match($time, $from) !== 1 || (preg_match($time, $until) !== 1 && $until !== '24:00') || $from >= $until) {
            throw InvalidPlcConfiguration::unreadableValue($key, $expected);
        }

        return new self($day, $from, $until);
    }

    /** Whether the moment is in the window. */
    public function contains(DateTimeInterface $moment): bool
    {
        $local = CarbonImmutable::instance($moment)->setTimezone(self::TIMEZONE);
        $time = $local->format('H:i');

        return $local->dayOfWeekIso === $this->day && $time >= $this->from && $time < $this->until;
    }

    /** The end of the window that contains the moment. */
    public function endOf(DateTimeInterface $moment): CarbonImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $this->until));

        // Wall-clock time: Austrian clocks change on Sundays.
        return CarbonImmutable::instance($moment)->setTimezone(self::TIMEZONE)->setTime($hour, $minute);
    }
}
