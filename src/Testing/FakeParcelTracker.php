<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Testing;

use AlexanderPoellmann\LaravelPostPlc\Tracking\ParcelTracker;
use AlexanderPoellmann\LaravelPostPlc\Tracking\ShipmentTracking;
use Closure;
use DateTimeInterface;
use PHPUnit\Framework\Assert;

/**
 * A ParcelTracker for application tests: it records every lookup and returns
 * the configured response. It needs no credentials, sends nothing to Austrian
 * Post, and has no cache and no rate limit.
 */
final class FakeParcelTracker extends ParcelTracker
{
    /** @var list<array{parcelNumber: string, since: ?DateTimeInterface, fresh: bool}> */
    public array $lookups = [];

    /** @var Closure(string, ?DateTimeInterface, bool): (array<string, mixed>|ShipmentTracking|null) */
    private Closure $responder;

    /**
     * @param  array<string, mixed>|ShipmentTracking|(callable(string, ?DateTimeInterface, bool): (array<string, mixed>|ShipmentTracking|null))|null  $response  see ParcelTracker::fake()
     */
    public function __construct(array|ShipmentTracking|callable|null $response = null)
    {
        $this->responder = is_callable($response) && ! is_array($response)
            ? Closure::fromCallable($response)
            : static fn (): array|ShipmentTracking|null => $response;
    }

    /** Always true, so that code that checks it looks parcels up. */
    public function isConfigured(): bool
    {
        return true;
    }

    public function find(string $parcelNumber, ?DateTimeInterface $since = null, bool $fresh = false): ?ShipmentTracking
    {
        $parcelNumber = self::normalizeParcelNumber($parcelNumber);
        $this->lookups[] = ['parcelNumber' => $parcelNumber, 'since' => $since, 'fresh' => $fresh];

        $response = ($this->responder)($parcelNumber, $since, $fresh);

        return is_array($response) ? ShipmentTracking::from($response) : $response;
    }

    /** Assert that this parcel was looked up, or, without a parcel number, any parcel. */
    public function assertLookedUp(?string $parcelNumber = null): void
    {
        $parcelNumbers = array_column($this->lookups, 'parcelNumber');

        if ($parcelNumber === null) {
            Assert::assertNotEmpty($parcelNumbers, 'No parcel was looked up.');

            return;
        }

        Assert::assertContains($parcelNumber, $parcelNumbers, sprintf('Parcel %s was not looked up.', $parcelNumber));
    }

    public function assertNothingLookedUp(): void
    {
        Assert::assertSame([], $this->lookups, sprintf('Expected no parcel lookups, %d were made.', count($this->lookups)));
    }
}
