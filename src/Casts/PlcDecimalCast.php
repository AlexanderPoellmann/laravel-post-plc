<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Casts;

use Spatie\LaravelData\Casts\Cast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Creation\CreationContext;
use Spatie\LaravelData\Support\DataProperty;
use UnexpectedValueException;

/**
 * Reads an xs:decimal. SoapClient returns decimals as strings ("1.2000"); this
 * cast turns them into a float. A string without a fractional part becomes an
 * int when the property accepts int. Numbers are kept, ints become floats for
 * float-only properties. Anything else is not a decimal and fails hydration.
 */
final class PlcDecimalCast implements Cast
{
    /** The lexical space of xs:decimal: an optional sign, digits and an optional fraction, no exponent, no spaces. */
    public const string DECIMAL_PATTERN = '/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/D';

    /**
     * @param  array<string, mixed>  $properties
     * @param  CreationContext<Data>  $context
     */
    public function cast(DataProperty $property, mixed $value, array $properties, CreationContext $context): int|float
    {
        $acceptsInt = $property->type->acceptsType('int');

        if (is_int($value)) {
            return $acceptsInt ? $value : (float) $value;
        }

        if (is_float($value)) {
            return $value;
        }

        $decimal = is_string($value) ? trim($value) : null;

        if ($decimal === null || preg_match(self::DECIMAL_PATTERN, $decimal) !== 1) {
            throw new UnexpectedValueException(sprintf(
                '%s is not an xs:decimal (got %s).',
                $property->name,
                is_string($value) ? sprintf('[%s]', $value) : get_debug_type($value),
            ));
        }

        if ($acceptsInt && preg_match('/^[+-]?\d+$/D', $decimal) === 1 && filter_var($decimal, FILTER_VALIDATE_INT) !== false) {
            return (int) $decimal;
        }

        return (float) $decimal;
    }
}
