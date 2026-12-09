<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Casts;

use AlexanderPoellmann\LaravelPostPlc\Support\PlcDateTime;
use DateTimeInterface;
use Spatie\LaravelData\Casts\Cast;
use Spatie\LaravelData\Casts\Uncastable;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Creation\CreationContext;
use Spatie\LaravelData\Support\DataProperty;

/**
 * Normalizes valid dates to the PLC wire format. Invalid strings are kept unchanged,
 * so that the validators can report them.
 */
final class PlcDateTimeCast implements Cast
{
    /**
     * @param  array<string, mixed>  $properties
     * @param  CreationContext<Data>  $context
     */
    public function cast(DataProperty $property, mixed $value, array $properties, CreationContext $context): mixed
    {
        if (! $value instanceof DateTimeInterface && ! is_string($value)) {
            return Uncastable::create();
        }

        if (! PlcDateTime::isValid($value)) {
            return $value;
        }

        return PlcDateTime::format($value);
    }
}
