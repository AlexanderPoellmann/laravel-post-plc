<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Transformers;

use DateTimeInterface;
use InvalidArgumentException;
use Spatie\LaravelData\Support\DataProperty;
use Spatie\LaravelData\Support\Transformation\TransformationContext;
use Spatie\LaravelData\Transformers\Transformer;

/**
 * Writes a date as ISO 8601 with its offset, independent of data.date_format,
 * so that TrackingDateTimeCast reads the same date back from a cached result.
 */
final class TrackingDateTimeTransformer implements Transformer
{
    public function transform(DataProperty $property, mixed $value, TransformationContext $context): string
    {
        if (! $value instanceof DateTimeInterface) {
            throw new InvalidArgumentException('Expected a date.');
        }

        return $value->format($value->format('u') === '000000' ? DateTimeInterface::ATOM : 'Y-m-d\TH:i:s.uP');
    }
}
