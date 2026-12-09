<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Enums;

/**
 * The products, named after the current PLC mapping file. A code that is not
 * listed here can be sent through ProductCode.
 */
enum PostProductCodes: int
{
    /** Business Mail Int. */
    case BusinessMailInternational = 89;

    /** Business Mail Int. Select. */
    case BusinessMailInternationalSelect = 90;

    /** Combi-freight Int. Outbound. */
    case CombiFreightInternational = 49;

    /** Combi-freight Österreich. */
    case CombiFreightOesterreich = 47;

    /** Feldpostpaket. */
    case Feldpostpaket = 56;

    /** Kleinpaket (formerly "Kleinpaket 2000"). */
    case Kleinpaket2000 = 96;

    /** Kleinpaket Plus (formerly "Kleinpaket 2000 Plus"). */
    case Kleinpaket2000Plus = 16;

    /** Next Day. */
    case NextDay = 65;

    /** Paket Plus Int. Outbound (Paket International); in PLC responses "Paket Plus International". */
    case PaketPlusIntOutbound = 70;

    /** Paket Österreich (Paket Standard). */
    case PaketOesterreich = 10;

    /**
     * Paket Kompakt.
     *
     * Offered by PLC (GetAllowedServicesForCountry, AT), but not yet listed
     * in the PLC mapping file.
     */
    case PaketKompakt = 17;

    /** Paket Premium Int. Outbound B2B (Paket Premium International); in PLC responses "Premium Int. Outbound B2B". */
    case PaketPremiumInternational = 45;

    /** Paket Premium Österreich B2B (Paket Premium). */
    case PaketPremiumOesterreichB2B = 31;

    /** Paket Premium select Österreich. */
    case PremiumSelect = 30;

    /** Post Express Int. Outbound. */
    case PostExpressInternational = 46;

    /** Post Express Österreich. */
    case PostExpressOesterreich = 1;

    /** Retourpaket. */
    case Retourpaket = 28;

    /** Retourpaket International. */
    case RetourpaketInternational = 63;

    /** Retourpaket International Abgabe Ausland. */
    case RetourpaketInternationalAbgabeAusland = 4;

    /** Same Day. */
    case SameDay = 64;

    /** Wertpaket Premium. */
    case WertpaketPremium = 97;

    /** Zeitfensterzustellung. */
    case Zeitfensterzustellung = 15;

    /** Legacy product not listed in the PLC mapping file; kept for existing customer contracts. */
    case PremiumLight = 14;

    /**
     * Legacy product "Kleinpaket", not listed in the PLC mapping file; kept for
     * existing customer contracts. The current "Kleinpaket" is Kleinpaket2000 (96).
     */
    case KleinpaketLegacy = 12;

    /** Legacy product not listed in the PLC mapping file; kept for existing customer contracts. */
    case PaeckchenMMitSendungsverfolgung = 78;

    /** Legacy product not listed in the PLC mapping file; kept for existing customer contracts. */
    case PaketLightIntNonBoxableOutbound = 69;

    public function apiValue(): string
    {
        return match ($this) {
            self::PostExpressOesterreich => '01',
            self::RetourpaketInternationalAbgabeAusland => '04',
            default => (string) $this->value,
        };
    }

    public static function fromApiValue(string|int $value): ?self
    {
        $candidate = trim((string) $value);

        foreach (self::cases() as $case) {
            if ($case->apiValue() === $candidate || (string) $case->value === ltrim($candidate, '0')) {
                return $case;
            }
        }

        return null;
    }

    public function isLegacy(): bool
    {
        return in_array($this, [
            self::PremiumLight,
            self::KleinpaketLegacy,
            self::PaeckchenMMitSendungsverfolgung,
            self::PaketLightIntNonBoxableOutbound,
        ], true);
    }

    public function isReturnProduct(): bool
    {
        return in_array($this, [
            self::Retourpaket,
            self::RetourpaketInternational,
            self::RetourpaketInternationalAbgabeAusland,
        ], true);
    }

    public function isDomestic(): bool
    {
        return $this->destinationScope() === 'domestic';
    }

    public function isInternational(): bool
    {
        return $this->destinationScope() === 'international';
    }

    public function destinationScope(): ?string
    {
        return match ($this) {
            self::BusinessMailInternational,
            self::BusinessMailInternationalSelect,
            self::RetourpaketInternational,
            self::RetourpaketInternationalAbgabeAusland,
            self::PaketPremiumInternational,
            self::CombiFreightInternational,
            self::PostExpressInternational,
            self::PaketPlusIntOutbound,
            self::PaketLightIntNonBoxableOutbound,
            self::PaeckchenMMitSendungsverfolgung => 'international',

            self::PaketOesterreich,
            self::PaketKompakt,
            self::CombiFreightOesterreich,
            self::PaketPremiumOesterreichB2B,
            self::PremiumSelect,
            self::PostExpressOesterreich,
            self::Retourpaket,
            self::Feldpostpaket,
            self::SameDay,
            self::WertpaketPremium,
            self::Zeitfensterzustellung => 'domestic',

            default => null,
        };
    }

    public function isAvailableForDestination(string $countryCode): bool
    {
        return $this->isAvailableForRoute('AT', $countryCode);
    }

    public function isAvailableForRoute(string $originCountryCode, string $destinationCountryCode): bool
    {
        $origin = strtoupper($originCountryCode);
        $destination = strtoupper($destinationCountryCode);
        $isDomesticRoute = $origin === 'AT' && $destination === 'AT';
        $isInternationalRoute = ($origin === 'AT') !== ($destination === 'AT');

        return match ($this->destinationScope()) {
            'domestic' => $isDomesticRoute,
            'international' => $isInternationalRoute,
            default => true,
        };
    }

    public function requiresWeight(): bool
    {
        return match ($this) {
            self::RetourpaketInternational,
            self::RetourpaketInternationalAbgabeAusland,
            self::PaketPlusIntOutbound,
            self::PaketPremiumInternational => true,
            default => false,
        };
    }

    public function forBusinessOnly(): bool
    {
        return in_array($this, [
            self::PaketPremiumOesterreichB2B,
            self::BusinessMailInternational,
            self::BusinessMailInternationalSelect,
        ], true);
    }
}
