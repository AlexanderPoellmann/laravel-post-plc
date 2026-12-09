<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Enums;

/**
 * The additional services ("Zusatzleistungen"), named after the current PLC
 * mapping file. A code that is not listed here can be sent through FeatureCode.
 */
enum Features: string
{
    /** Zerbrechlich. */
    case Fragile = '004';

    /** Nachnahme: Value1 amount, Value2 currency, Value3 IBAN|BIC|holder, Value4 payment reference. */
    case CashOnDelivery = '006';

    /** 24-Stundenpaket. */
    case TwentyFourHourService = '007';

    /**
     * Rückschein (in PLC responses "Rückschein/Übernahmeschein").
     *
     * The PLC changelog 1.7 marks it discontinued as of 2021-10-01, but the
     * current mapping file still lists it, and GetAllowedServicesForCountry
     * still offers it (in the sandbox for products 01, 10, 31 and 70).
     */
    case ReturnReceipt = '009';

    /** Wert: Value1 amount, Value2 currency. */
    case ValueShipment = '011';

    /** Zustellung bis 10 Uhr. */
    case DeliveryBy10Am = '019';

    /** Nachnahme COD International: values as for CashOnDelivery. */
    case CashOnDeliveryInternational = '022';

    /** Zerbrechlich International. */
    case FragileInternational = '024';

    /** Saturday Express. */
    case SaturdayExpress = '025';

    /** Samstagszustellung. */
    case SaturdayDelivery = '027';

    /** Midday Express. */
    case MiddayExpress = '028';

    /** Frei Verwendungsstelle. */
    case FreeToPlaceOfUse = '029';

    /** Persönlich. */
    case PersonalDelivery = '045';

    /** Wunsch-Postfiliale: Value1 branch key. */
    case PreferredPickupBranch = '052';

    /** Wunsch-Abholstation (in PLC responses "Wunsch-Poststation"): Value1 branch key. */
    case PreferredPickupStation = '053';

    /** Absender-Info: Value1 email address or phone number. */
    case SenderNotification = '054';

    /** Keine Teillieferung. */
    case NoPartialDelivery = '061';

    /** Palette. */
    case Pallet = '062';

    /** Höherversicherung: Value1 amount. */
    case AdditionalInsurance = '063';

    /** Postlagernd: Value1 branch key (none for Germany). */
    case PosteRestante = '065';

    /** Postfach: Value1 branch key, Value2 PO box. */
    case POBox = '066';

    /** Paket International schnell. */
    case ParcelInternationalFast = '071';

    /** Lagerfrist kurz: Value1 days. */
    case ShortStoragePeriod = '072';

    /** Gefahrgut - begrenzte Menge (LQ): no values. */
    case LimitedQuantityDangerousGoods = '074';

    /** Mehrwegbox klein. */
    case ReusableBoxSmall = '081';

    /** Mehrwegbox mittel. */
    case ReusableBoxMedium = '082';

    /** Mehrwegbox gross. */
    case ReusableBoxLarge = '083';

    /** Fresh. */
    case Fresh = '116';

    /** Nachmittagszustellung (afternoon delivery). */
    case LateDelivery = '117';

    /** Wunsch-Zeitfenster: Value1 time window. */
    case PreferredTimeWindow = '118';

    /** Einschreiben. */
    case RegisteredMail = '121';

    /** Wunsch-Nachbar: Value1 name, Value2 street and house number. */
    case PreferredNeighbor = '122';

    /** Wunsch-Abstellung: Value1 location. */
    case PreferredDropLocation = '123';

    /** Sofortretoure. */
    case ImmediateReturn = '142';

    /** Wunsch-Tag. */
    case PreferredDay = '143';

    /** Eigenhändig. */
    case PersonalDeliveryRegistered = '149';

    /** Einschreiben Einfach. */
    case RegisteredMailSimple = '152';

    /** Format P. */
    case FormatP = '153';

    /** Format B. */
    case FormatB = '154';

    /** Business Paketmarke. */
    case BusinessParcelStamp = '179';

    /** Benachrichtigung ohne ZV. */
    case NotificationWithoutDeliveryAttempt = '186';

    /** Abgabe nur mit Unterschrift. */
    case SignatureRequired = '187';

    /** Verzollung DDP im DL. */
    case CustomsClearanceDdp = '194';

    /** Einzel-Ausfuhranmeldung. */
    case IndividualExportDeclaration = '195';

    /** Ausfuhranmeldung im DL. */
    case ExportDeclaration = '199';

    /** Einzel-Importanmeldung. */
    case IndividualImportDeclaration = '200';

    /**
     * PostPay: Value1 amount (decimal), Value2 currency (ISO code, such as EUR),
     * Value3 merchant name, Value4 order number, Value5 order date (such as 2025-01-31).
     */
    case PostPay = '201';

    /** Eco. */
    case Eco = '202';

    /** Direkt Zustellung: Value1 locker ID (from the Austrian Post Site API). */
    case DirectDelivery = '204';

    /** Sonntagszustellung. */
    case SundayDelivery = '205';

    /** Anonymisiertes Label. */
    case AnonymizedLabel = '206';

    /** Verzollung PDDP im DL. */
    case CustomsClearancePddp = '207';

    /** Umleitungssperre Poststation (in PLC responses "Sperre Poststation"). */
    case PickupStationRedirectionBlock = '209';
}
