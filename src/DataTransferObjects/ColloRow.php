<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\DataTransferObjects;

use AlexanderPoellmann\LaravelPostPlc\Casts\PlcDecimalCast;
use AlexanderPoellmann\LaravelPostPlc\Casts\SoapCollectionCast;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

class ColloRow extends Data
{
    /**
     * @param  DataCollection<int, ColloCodeRow>|null  $ColloCodeList
     * @param  DataCollection<int, ColloArticleRow>|null  $ColloArticleList
     */
    public function __construct(
        #[WithCast(PlcDecimalCast::class)]
        public readonly ?float $Weight,
        public readonly ?int $Length,
        public readonly ?int $Width,
        public readonly ?int $Height,
        #[WithCast(SoapCollectionCast::class, 'ColloCodeRow')]
        #[DataCollectionOf(ColloCodeRow::class)]
        public readonly ?DataCollection $ColloCodeList,
        #[WithCast(SoapCollectionCast::class, 'ColloArticleRow')]
        #[DataCollectionOf(ColloArticleRow::class)]
        public readonly ?DataCollection $ColloArticleList,
    ) {}
}
