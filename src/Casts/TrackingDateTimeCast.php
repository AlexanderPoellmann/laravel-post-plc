<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Casts;

use AlexanderPoellmann\LaravelPostPlc\Support\PlcDateTime;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Spatie\LaravelData\Casts\Cast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Creation\CreationContext;
use Spatie\LaravelData\Support\DataProperty;
use UnexpectedValueException;

/**
 * Reads a date of a tracking response: without an offset, it is Austrian local
 * time in post-plc.timezone. Anything that is not a date fails hydration.
 */
final class TrackingDateTimeCast implements Cast
{
    /**
     * @param  array<string, mixed>  $properties
     * @param  CreationContext<Data>  $context
     */
    public function cast(DataProperty $property, mixed $value, array $properties, CreationContext $context): CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        if (! is_string($value) || ! PlcDateTime::isValid($value)) {
            throw new UnexpectedValueException(sprintf('%s is not a date.', $property->name));
        }

        return PlcDateTime::read($value);
    }
}
