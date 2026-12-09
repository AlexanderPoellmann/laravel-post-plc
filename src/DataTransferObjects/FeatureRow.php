<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\DataTransferObjects;

use AlexanderPoellmann\LaravelPostPlc\Casts\FeatureCodeCast;
use AlexanderPoellmann\LaravelPostPlc\Enums\Features;
use AlexanderPoellmann\LaravelPostPlc\Transformers\FeatureCodeTransformer;
use AlexanderPoellmann\LaravelPostPlc\ValueObjects\FeatureCode;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;

/** @phpstan-consistent-constructor */
class FeatureRow extends Data
{
    public function __construct(
        #[WithTransformer(FeatureCodeTransformer::class)]
        #[WithCast(FeatureCodeCast::class)]
        public readonly Features|FeatureCode|string $ThirdPartyID,
        public readonly ?string $Value1 = null,
        public readonly ?string $Value2 = null,
        public readonly ?string $Value3 = null,
        public readonly ?string $Value4 = null,
        public readonly ?string $Name = null,
        /** AdditionalInformationRow.Value5; for PostPay (201) the order date, e.g. 2025-01-31. */
        public readonly ?string $Value5 = null,
    ) {}

    public static function make(
        Features|FeatureCode|string $feature,
        int|float|string|null $value1 = null,
        int|float|string|null $value2 = null,
        int|float|string|null $value3 = null,
        int|float|string|null $value4 = null,
        int|float|string|null $value5 = null,
    ): static {
        return new static(
            ThirdPartyID: $feature,
            Value1: self::stringValue($value1),
            Value2: self::stringValue($value2),
            Value3: self::stringValue($value3),
            Value4: self::stringValue($value4),
            Value5: self::stringValue($value5),
        );
    }

    public function code(): FeatureCode
    {
        return FeatureCode::from($this->ThirdPartyID);
    }

    public static function cashOnDelivery(int|float|string $amount, string $currency, string $iban, string $bic, string $accountHolder, string $paymentReference): static
    {
        return self::make(Features::CashOnDelivery, $amount, strtoupper($currency), "$iban|$bic|$accountHolder", $paymentReference);
    }

    public static function cashOnDeliveryInternational(int|float|string $amount, string $currency, string $iban, string $bic, string $accountHolder, string $paymentReference): static
    {
        return self::make(Features::CashOnDeliveryInternational, $amount, strtoupper($currency), "$iban|$bic|$accountHolder", $paymentReference);
    }

    public static function valueShipment(int|float|string $amount, string $currency): static
    {
        return self::make(Features::ValueShipment, $amount, strtoupper($currency));
    }

    public static function preferredPickupBranch(int|string|null $branchCode = null): static
    {
        return self::make(Features::PreferredPickupBranch, $branchCode);
    }

    public static function preferredPickupStation(int|string|null $stationCode = null): static
    {
        return self::make(Features::PreferredPickupStation, $stationCode);
    }

    public static function senderNotification(string $emailOrPhone): static
    {
        return self::make(Features::SenderNotification, $emailOrPhone);
    }

    public static function additionalInsurance(int|float|string $amount, ?string $currency = null): static
    {
        return self::make(Features::AdditionalInsurance, $amount, $currency === null ? null : strtoupper($currency));
    }

    public static function posteRestante(int|string|null $branchCode = null): static
    {
        return self::make(Features::PosteRestante, $branchCode);
    }

    public static function postBox(int|string $branchCode, string $postBoxCode): static
    {
        return self::make(Features::POBox, $branchCode, $postBoxCode);
    }

    public static function preferredNeighbor(string $name, string $streetAndStreetNumber): static
    {
        return self::make(Features::PreferredNeighbor, $name, $streetAndStreetNumber);
    }

    public static function preferredDropLocation(string $location): static
    {
        return self::make(Features::PreferredDropLocation, $location);
    }

    public static function fragile(): static
    {
        return self::make(Features::Fragile);
    }

    public static function twentyFourHourService(): static
    {
        return self::make(Features::TwentyFourHourService);
    }

    public static function deliveryBy10Am(): static
    {
        return self::make(Features::DeliveryBy10Am);
    }

    public static function fragileInternational(): static
    {
        return self::make(Features::FragileInternational);
    }

    public static function saturdayDelivery(): static
    {
        return self::make(Features::SaturdayDelivery);
    }

    public static function freeToPlaceOfUse(): static
    {
        return self::make(Features::FreeToPlaceOfUse);
    }

    public static function personalDelivery(): static
    {
        return self::make(Features::PersonalDelivery);
    }

    public static function noPartialDelivery(): static
    {
        return self::make(Features::NoPartialDelivery);
    }

    public static function pallet(): static
    {
        return self::make(Features::Pallet);
    }

    public static function parcelInternationalFast(): static
    {
        return self::make(Features::ParcelInternationalFast);
    }

    public static function shortStoragePeriod(int $days): static
    {
        return self::make(Features::ShortStoragePeriod, $days);
    }

    public static function limitedQuantityDangerousGoods(): static
    {
        return self::make(Features::LimitedQuantityDangerousGoods);
    }

    public static function reusableBoxSmall(): static
    {
        return self::make(Features::ReusableBoxSmall);
    }

    public static function reusableBoxMedium(): static
    {
        return self::make(Features::ReusableBoxMedium);
    }

    public static function reusableBoxLarge(): static
    {
        return self::make(Features::ReusableBoxLarge);
    }

    public static function fresh(): static
    {
        return self::make(Features::Fresh);
    }

    public static function lateDelivery(): static
    {
        return self::make(Features::LateDelivery);
    }

    /**
     * Rückschein (009). Post's changelog 1.7 calls it discontinued as of
     * 01.10.2021, but the current mapping file and GetAllowedServicesForCountry
     * still offer it.
     */
    public static function returnReceipt(): static
    {
        return self::make(Features::ReturnReceipt);
    }

    public static function saturdayExpress(): static
    {
        return self::make(Features::SaturdayExpress);
    }

    public static function middayExpress(): static
    {
        return self::make(Features::MiddayExpress);
    }

    public static function preferredTimeWindow(string $timeWindow): static
    {
        return self::make(Features::PreferredTimeWindow, $timeWindow);
    }

    public static function registeredMail(): static
    {
        return self::make(Features::RegisteredMail);
    }

    public static function preferredDay(): static
    {
        return self::make(Features::PreferredDay);
    }

    public static function businessParcelStamp(): static
    {
        return self::make(Features::BusinessParcelStamp);
    }

    public static function signatureRequired(): static
    {
        return self::make(Features::SignatureRequired);
    }

    public static function eco(): static
    {
        return self::make(Features::Eco);
    }

    public static function immediateReturn(): static
    {
        return self::make(Features::ImmediateReturn);
    }

    private static function stringValue(int|float|string|null $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
