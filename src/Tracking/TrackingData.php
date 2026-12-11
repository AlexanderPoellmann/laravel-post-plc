<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking;

use Spatie\LaravelData\Data;

/**
 * The base of the tracking DTOs. Austrian Post sends a missing value as null
 * or as an empty string; both are read as null, or as an empty list for the
 * lists in OPTIONAL_LISTS.
 *
 * @internal
 */
abstract class TrackingData extends Data
{
    /** @var list<string> the properties for which null means an empty list */
    protected const array OPTIONAL_LISTS = [];

    /**
     * @param  array<array-key, mixed>  $properties
     * @return array<array-key, mixed>
     */
    public static function prepareForPipeline(array $properties): array
    {
        $properties = array_map(static fn (mixed $value): mixed => $value === '' ? null : $value, $properties);

        foreach (static::OPTIONAL_LISTS as $name) {
            $properties[$name] ??= [];
        }

        return $properties;
    }
}
