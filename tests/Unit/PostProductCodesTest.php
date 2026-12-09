<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;

it('preserves the leading zero of Post Express Austria', function (): void {
    expect(PostProductCodes::PostExpressOesterreich->apiValue())->toBe('01')
        ->and(PostProductCodes::fromApiValue('01'))->toBe(PostProductCodes::PostExpressOesterreich)
        ->and(PostProductCodes::fromApiValue(1))->toBe(PostProductCodes::PostExpressOesterreich);
});

it('applies only deterministic destination scopes locally', function (): void {
    expect(PostProductCodes::PaketOesterreich->isAvailableForDestination('AT'))->toBeTrue()
        ->and(PostProductCodes::PaketOesterreich->isAvailableForDestination('DE'))->toBeFalse()
        ->and(PostProductCodes::PaketPremiumInternational->isAvailableForDestination('DE'))->toBeTrue()
        ->and(PostProductCodes::PaketPremiumInternational->isAvailableForDestination('AT'))->toBeFalse()
        ->and(PostProductCodes::NextDay->destinationScope())->toBeNull();
});

it('classifies Paket Kompakt like Paket Österreich', function (): void {
    $kompakt = PostProductCodes::PaketKompakt;
    $oesterreich = PostProductCodes::PaketOesterreich;

    expect($kompakt->apiValue())->toBe('17')
        ->and(PostProductCodes::fromApiValue('17'))->toBe($kompakt)
        ->and($kompakt->destinationScope())->toBe($oesterreich->destinationScope())->toBe('domestic')
        ->and($kompakt->isAvailableForDestination('AT'))->toBeTrue()
        ->and($kompakt->isAvailableForDestination('DE'))->toBeFalse()
        ->and($kompakt->isReturnProduct())->toBe($oesterreich->isReturnProduct())->toBeFalse()
        ->and($kompakt->requiresWeight())->toBe($oesterreich->requiresWeight())
        ->and($kompakt->forBusinessOnly())->toBe($oesterreich->forBusinessOnly())
        ->and($kompakt->isLegacy())->toBeFalse();
});
