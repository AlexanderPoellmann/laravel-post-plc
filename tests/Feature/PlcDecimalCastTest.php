<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloArticleRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport;

/** @return array<string, mixed> */
function decimalArticle(mixed $quantity = null, mixed $value = null, mixed $weight = null): array
{
    return [
        'ArticleName' => 'Musterartikel',
        'Quantity' => $quantity,
        'ValueOfGoodsPerUnit' => $value,
        'ConsumerUnitNetWeight' => $weight,
        'CustomsOptionID' => 1,
    ];
}

it('reads the xs:decimal strings SoapClient returns as floats', function (string $decimal, float $expected): void {
    $parcel = ColloRow::from(['Weight' => $decimal]);
    $article = ColloArticleRow::from(decimalArticle($decimal, $decimal, $decimal));

    expect($parcel->Weight)->toBe($expected)
        ->and($article->ValueOfGoodsPerUnit)->toBe($expected)
        ->and($article->ConsumerUnitNetWeight)->toBe($expected);
})->with([
    'four decimals from PLC' => ['1.2000', 1.2],
    'no fraction' => ['3', 3.0],
    'zero' => ['0.0000', 0.0],
    'negative' => ['-0.5', -0.5],
    'leading point' => ['.5', 0.5],
    'trailing point' => ['5.', 5.0],
    'plus sign' => ['+12.25', 12.25],
    'surrounding whitespace' => [" 1.2000\n", 1.2],
]);

it('reads Quantity as an int when it has no fraction, because the property accepts int', function (mixed $quantity, int|float $expected): void {
    expect(ColloArticleRow::from(decimalArticle($quantity))->Quantity)->toBe($expected);
})->with([
    'integer string' => ['2', 2],
    'decimal string' => ['2.0000', 2.0],
    'fraction' => ['1.5000', 1.5],
    'int' => [2, 2],
    'float' => [1.5, 1.5],
]);

it('keeps numbers, and turns an int into a float for float-only properties', function (): void {
    expect(ColloRow::from(['Weight' => 2])->Weight)->toBe(2.0)
        ->and(ColloRow::from(['Weight' => 1.25])->Weight)->toBe(1.25)
        ->and(ColloRow::from(['Weight' => null])->Weight)->toBeNull()
        ->and(ColloRow::from([])->Weight)->toBeNull();
});

it('fails hydration for a value that is not an xs:decimal', function (mixed $value): void {
    expect(fn () => ColloRow::from(['Weight' => $value]))->toThrow(UnexpectedValueException::class, 'Weight is not an xs:decimal');
})->with([
    'decimal comma' => ['1,2'],
    'exponent' => ['1.2E3'],
    'empty' => [''],
    'text' => ['abc'],
    'two points' => ['1.2.3'],
    'infinity' => ['INF'],
    'bool' => [true],
    'array' => [['1.2']],
]);

it('turns an invalid decimal in the response of a created shipment into PlcResponseException', function (): void {
    $client = new LaravelPostPlc(transport: new FakePlcTransport([
        'ImportShipmentResult' => (object) ['ColloRow' => [(object) [
            'Weight' => '1,2000',
            'ColloCodeList' => (object) ['ColloCodeRow' => [(object) ['Code' => '1000000000000010110300', 'NumberTypeID' => 213]]],
        ]]],
        'pdfData' => 'JVBERi0xLjQK',
    ]));
    $client->request(ServiceMethods::ImportShipment, []);

    expect(fn () => $client->toObject())->toThrow(
        fn (PlcResponseException $exception) => expect($exception->trackingCodes)->toBe(['1000000000000010110300'])
            ->and($exception->getPrevious())->toBeInstanceOf(UnexpectedValueException::class),
    )
        ->and(fn () => $client->toData(ImportShipmentResult::class))->toThrow(PlcResponseException::class);
});
