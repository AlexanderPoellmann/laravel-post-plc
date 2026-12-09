<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Validation;

use AlexanderPoellmann\LaravelPostPlc\Casts\PlcDecimalCast;
use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Contracts\CustomsRequirementResolver;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloArticleRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\FeatureRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ShipmentRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\CustomsOptions;
use AlexanderPoellmann\LaravelPostPlc\Enums\Features;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\ReturnOptions;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServices;
use AlexanderPoellmann\LaravelPostPlc\Support\PlcDateTime;
use DateTimeImmutable;

final readonly class ShipmentValidator
{
    /** Number, CostCenterThirdPartyID, MovementReferenceNumber and a document's Number. */
    private const int REFERENCE_MAX_LENGTH = 50;

    /** OUShipperReference1 and OUShipperReference2. */
    private const int SHIPPER_REFERENCE_MAX_LENGTH = 100;

    /** DeliveryInstruction and CustomsDescription. */
    private const int DESCRIPTION_MAX_LENGTH = 512;

    private const int REF_BARCODE_TYPE_MAX_LENGTH = 1;

    /** A Code in ColloCodeList. */
    private const int COLLO_CODE_MAX_LENGTH = 50;

    private const int ARTICLE_NAME_MAX_LENGTH = 100;

    private const int ARTICLE_NUMBER_MAX_LENGTH = 20;

    /** Value1 to Value5 of a feature. */
    private const int FEATURE_VALUE_MAX_LENGTH = 50;

    /** SN#10038: "Nachnahmesendungen sind mit EUR 25.000,00 begrenzt." */
    private const float CASH_ON_DELIVERY_MAX_EUR = 25000.00;

    /** SN#10039: "Wertsendungen sind mit EUR 10.000,00 begrenzt." */
    private const float VALUE_SHIPMENT_MAX_EUR = 10000.00;

    /** SN#10098: "Das Versandprodukt "97" erlaubt maximal 1 Packstück." */
    private const int WERTPAKET_PREMIUM_MAX_PARCELS = 1;

    public function __construct(
        private CustomsRequirementResolver $customsRequirementResolver,
        private AddressValidator $addressValidator = new AddressValidator,
    ) {}

    public function validate(ShipmentRow $shipment, ?AllowedServices $allowedServices = null): ValidationResult
    {
        $result = new ValidationResult;

        $this->validateCredentials($shipment, $result);
        $result->merge($this->addressValidator->validate($shipment->OURecipientAddress, 'OURecipientAddress'));
        $this->validateShipmentFields($shipment, $result);

        if ($shipment->OUShipperAddress !== null) {
            $result->merge($this->addressValidator->validate($shipment->OUShipperAddress, 'OUShipperAddress'));
        }

        if ($shipment->AlternativeReturnOrgUnitAddress !== null) {
            $result->merge($this->addressValidator->validate($shipment->AlternativeReturnOrgUnitAddress, 'AlternativeReturnOrgUnitAddress'));
        }

        if ($shipment->OUImporterAddress !== null) {
            $result->merge($this->addressValidator->validate($shipment->OUImporterAddress, 'OUImporterAddress'));
        }

        $this->validateProduct($shipment, $allowedServices, $result);
        $this->validateFeatures($shipment, $allowedServices, $result);
        $this->validateShippingWindow($shipment, $result);
        $this->validateReturnOptions($shipment, $result);
        $this->validateWeightRequirements($shipment, $result);
        $this->validateCustoms($shipment, $result);

        return $result;
    }

    /**
     * The shared shipment reference that PostPlcShippingAdapter sends as Number
     * and OUShipperReference1. Post's answer carries no shipment number, so the
     * reference is the only way to cancel or look up the shipment later: it is
     * required, and limited to the 50 characters of Number.
     */
    public function validateReference(?string $reference): ValidationResult
    {
        $result = new ValidationResult;

        if ($reference === null || trim($reference) === '') {
            $result->add('shipment.reference_required', 'reference', 'A shipment reference is required: it is sent as Number, which is needed to cancel the shipment or look it up in PLC.');
        } elseif (mb_strlen($reference) > self::REFERENCE_MAX_LENGTH) {
            $result->add('shipment.reference_length', 'reference', sprintf('The shipment reference may not exceed %d characters, the limit of Number.', self::REFERENCE_MAX_LENGTH));
        }

        return $result;
    }

    private function validateCredentials(ShipmentRow $shipment, ValidationResult $result): void
    {
        foreach ([
            'ClientID' => $shipment->ClientID,
            'OrgUnitID' => $shipment->OrgUnitID,
            'OrgUnitGuid' => $shipment->OrgUnitGuid,
        ] as $path => $value) {
            if (trim($value) === '') {
                $result->add('configuration.missing', $path, sprintf('%s must be configured.', $path));
            }
        }
    }

    private function validateShipmentFields(ShipmentRow $shipment, ValidationResult $result): void
    {
        $values = [
            'CostCenterThirdPartyID' => [$shipment->CostCenterThirdPartyID, self::REFERENCE_MAX_LENGTH],
            'Number' => [$shipment->Number, self::REFERENCE_MAX_LENGTH],
            'OUShipperReference1' => [$shipment->OUShipperReference1, self::SHIPPER_REFERENCE_MAX_LENGTH],
            'OUShipperReference2' => [$shipment->OUShipperReference2, self::SHIPPER_REFERENCE_MAX_LENGTH],
            'DeliveryInstruction' => [$shipment->DeliveryInstruction, self::DESCRIPTION_MAX_LENGTH],
            'MovementReferenceNumber' => [$shipment->MovementReferenceNumber, self::REFERENCE_MAX_LENGTH],
            'CustomsDescription' => [$shipment->CustomsDescription, self::DESCRIPTION_MAX_LENGTH],
            'CustomerProduct' => [$shipment->CustomerProduct, PlcConfiguration::IDENTIFIER_MAX_LENGTH],
            'RefBarcodeType' => [$shipment->RefBarcodeType, self::REF_BARCODE_TYPE_MAX_LENGTH],
        ];

        foreach ($values as $field => [$value, $limit]) {
            if ($value !== null && mb_strlen($value) > $limit) {
                $result->add('shipment.max_length', $field, sprintf('%s may not exceed %d characters.', $field, $limit));
            }
        }

        if ($shipment->ShipmentDocumentEntryList !== null) {
            foreach ($shipment->ShipmentDocumentEntryList as $index => $document) {
                if ($document->Quantity <= 0) {
                    $result->add('shipment.document_quantity', sprintf('ShipmentDocumentEntryList.%s.Quantity', $index), 'Document quantity must be greater than zero.');
                }

                if ($document->Number !== null && mb_strlen($document->Number) > self::REFERENCE_MAX_LENGTH) {
                    $result->add('shipment.max_length', sprintf('ShipmentDocumentEntryList.%s.Number', $index), sprintf('Document number may not exceed %d characters.', self::REFERENCE_MAX_LENGTH));
                }

                $this->validateDateTime($document->DocumentDate, sprintf('ShipmentDocumentEntryList.%s.DocumentDate', $index), $result);
            }
        }

        if ($shipment->ColloList !== null) {
            foreach ($shipment->ColloList as $colloIndex => $collo) {
                foreach (['Weight' => $collo->Weight, 'Length' => $collo->Length, 'Width' => $collo->Width, 'Height' => $collo->Height] as $field => $value) {
                    if ($value !== null && $value < 0) {
                        $result->add('collo.non_negative', sprintf('ColloList.%s.%s', $colloIndex, $field), $field.' may not be negative.');
                    }
                }

                if ($collo->ColloCodeList !== null) {
                    foreach ($collo->ColloCodeList as $codeIndex => $code) {
                        $codePath = sprintf('ColloList.%s.ColloCodeList.%s.Code', $colloIndex, $codeIndex);

                        // ColloCodeRow is shared with Post's answers, where Code may be nil; a request needs it.
                        if (! $this->hasValue($code->Code)) {
                            $result->add('10008', $codePath, 'A tracking code in ColloCodeList requires a Code.');
                        } elseif (mb_strlen((string) $code->Code) > self::COLLO_CODE_MAX_LENGTH) {
                            $result->add('collo.code_too_long', $codePath, sprintf('A tracking code may not exceed %d characters.', self::COLLO_CODE_MAX_LENGTH));
                        }
                    }
                }

                if ($collo->ColloArticleList !== null) {
                    foreach ($collo->ColloArticleList as $articleIndex => $article) {
                        $base = sprintf('ColloList.%s.ColloArticleList.%s', $colloIndex, $articleIndex);

                        // The schema allows both to be nil in Post's answers, but a request needs them.
                        if ($article->ArticleName === null) {
                            $result->add('article.required', $base.'.ArticleName', 'ArticleName is required.');
                        } elseif (mb_strlen($article->ArticleName) > self::ARTICLE_NAME_MAX_LENGTH) {
                            $result->add('article.max_length', $base.'.ArticleName', sprintf('ArticleName may not exceed %d characters.', self::ARTICLE_NAME_MAX_LENGTH));
                        }

                        if ($article->CustomsOptionID === null) {
                            $result->add('article.required', $base.'.CustomsOptionID', 'CustomsOptionID is required.');
                        }

                        if ($article->ArticleNumber !== null && mb_strlen($article->ArticleNumber) > self::ARTICLE_NUMBER_MAX_LENGTH) {
                            $result->add('article.max_length', $base.'.ArticleNumber', sprintf('ArticleNumber may not exceed %d characters.', self::ARTICLE_NUMBER_MAX_LENGTH));
                        }
                    }
                }
            }
        }
    }

    private function validateProduct(ShipmentRow $shipment, ?AllowedServices $allowedServices, ValidationResult $result): void
    {
        $productCode = $shipment->productCode();
        $knownProduct = $productCode->known();
        $destination = $shipment->OURecipientAddress->countryCode();
        $origin = $shipment->OUShipperAddress?->countryCode() ?? 'AT';

        if ($origin !== 'AT' && $destination !== 'AT') {
            $result->add('10044', 'OUShipperAddress', 'At least the sender or recipient must be located in Austria.');
        }

        if ($knownProduct !== null && ! $knownProduct->isAvailableForRoute($origin, $destination)) {
            $result->add(
                '10056',
                'DeliveryServiceThirdPartyID',
                sprintf('Product [%s] is not valid for the route from [%s] to [%s].', $productCode->value, $origin, $destination),
            );
        }

        if ($allowedServices !== null && ! $allowedServices->allowsProduct($productCode)) {
            $result->add(
                '10056',
                'DeliveryServiceThirdPartyID',
                sprintf('Product [%s] is not returned by GetAllowedServicesForCountry for this destination.', $productCode->value),
            );
        }
    }

    private function validateFeatures(ShipmentRow $shipment, ?AllowedServices $allowedServices, ValidationResult $result): void
    {
        if ($shipment->knownProduct() === PostProductCodes::NextDay
            && (! $shipment->OURecipientAddress->hasPhone() || ! $shipment->OURecipientAddress->hasEmail())) {
            $result->add('10070', 'OURecipientAddress', 'Next Day requires both a recipient phone number and email address.');
        }

        if ($shipment->knownProduct() === PostProductCodes::WertpaketPremium) {
            if ($shipment->ColloList !== null && count($shipment->ColloList) > self::WERTPAKET_PREMIUM_MAX_PARCELS) {
                $result->add('10098', 'ColloList', sprintf('The number of parcels of Wertpaket Premium (97) may not exceed %d.', self::WERTPAKET_PREMIUM_MAX_PARCELS));
            }

            if (! $shipment->OURecipientAddress->hasEmail()) {
                $result->add('10099', 'OURecipientAddress.Email', 'Wertpaket Premium (97) requires a recipient email address.');
            }
        }

        if ($shipment->FeatureList === null) {
            return;
        }

        // A list, not a map: codes such as '118' would become integer array keys.
        $codes = [];

        foreach ($shipment->FeatureList as $index => $feature) {
            $featureCode = $feature->code();
            $code = $featureCode->value;
            $path = sprintf('FeatureList.%s', $index);

            if (in_array($code, $codes, true)) {
                $result->add('feature.duplicate', $path.'.ThirdPartyID', sprintf('Feature [%s] may only be supplied once.', $code));
            }

            $codes[] = $code;
            $this->validateFeatureValues($feature, $shipment, $path, $result);

            if ($allowedServices !== null
                && $allowedServices->allowsProduct($shipment->productCode())
                && ! $allowedServices->allowsFeature($shipment->productCode(), $featureCode)) {
                $result->add(
                    '10081',
                    $path.'.ThirdPartyID',
                    sprintf('Feature [%s] is not allowed for product [%s].', $code, $shipment->productCode()->value),
                );
            }
        }

        $has = static fn (Features $feature): bool => in_array($feature->value, $codes, true);

        if ($has(Features::PreferredPickupStation) && $has(Features::PersonalDelivery)) {
            $result->add('10051', 'FeatureList', 'Personal delivery cannot be combined with delivery to a pickup station.');
        }

        if ($has(Features::PreferredPickupStation)
            && ($has(Features::CashOnDelivery) || $has(Features::CashOnDeliveryInternational))) {
            $result->add('10052', 'FeatureList', 'Cash on delivery cannot be combined with delivery to a pickup station.');
        }

        if ($has(Features::PreferredTimeWindow) && ! $has(Features::PreferredDay)) {
            $result->add('10048', 'FeatureList', 'A preferred time window (118) requires a preferred day (143).');
        }

        if ($shipment->knownProduct() === PostProductCodes::SameDay
            && $has(Features::Fresh)
            && (! $shipment->OURecipientAddress->hasPhone() || ! $shipment->OURecipientAddress->hasEmail())) {
            $result->add('10071', 'OURecipientAddress', 'Same Day with Fresh (116) requires both a recipient phone number and email address.');
        }
    }

    private function validateFeatureValues(
        FeatureRow $feature,
        ShipmentRow $shipment,
        string $path,
        ValidationResult $result,
    ): void {
        foreach ([
            'Value1' => $feature->Value1,
            'Value2' => $feature->Value2,
            'Value3' => $feature->Value3,
            'Value4' => $feature->Value4,
            'Value5' => $feature->Value5,
        ] as $property => $value) {
            if ($value !== null && mb_strlen($value) > self::FEATURE_VALUE_MAX_LENGTH) {
                $result->add('feature.value_too_long', $path.'.'.$property, sprintf('%s may not exceed %d characters.', $property, self::FEATURE_VALUE_MAX_LENGTH));
            }
        }

        switch ($feature->code()->known()) {
            case Features::CashOnDelivery:
            case Features::CashOnDeliveryInternational:
                // SN#10038 covers both a missing or invalid amount and one above EUR 25,000.00.
                if ($this->requirePositiveAmount($feature->Value1, $path.'.Value1', $result, '10038')) {
                    $this->checkEuroAmount($feature, self::CASH_ON_DELIVERY_MAX_EUR, '10038', $path, 'Cash on delivery', $result);
                }
                $this->requireCurrency($feature->Value2, $path.'.Value2', $result);
                $this->requirePipeParts($feature->Value3, 3, $path.'.Value3', $result);
                $this->requireValue($feature->Value4, $path.'.Value4', $result);
                break;

            case Features::ValueShipment:
                if ($this->requirePositiveAmount($feature->Value1, $path.'.Value1', $result)) {
                    $this->checkEuroAmount($feature, self::VALUE_SHIPMENT_MAX_EUR, '10039', $path, 'A value shipment', $result);
                }
                $this->requireCurrency($feature->Value2, $path.'.Value2', $result);
                break;

            case Features::PostPay:
                $this->requirePositiveAmount($feature->Value1, $path.'.Value1', $result);
                $this->requireCurrency($feature->Value2, $path.'.Value2', $result);
                $this->requireValue($feature->Value3, $path.'.Value3', $result);
                $this->requireValue($feature->Value4, $path.'.Value4', $result);
                $this->requireDate($feature->Value5, $path.'.Value5', $result);
                break;

            case Features::AdditionalInsurance:
                $this->requirePositiveAmount($feature->Value1, $path.'.Value1', $result);
                if ($feature->Value2 !== null) {
                    $this->requireCurrency($feature->Value2, $path.'.Value2', $result);
                }
                break;

            case Features::PreferredPickupBranch:
            case Features::PreferredPickupStation:
            case Features::PosteRestante:
                if ($feature->code()->known() === Features::PosteRestante && $shipment->OURecipientAddress->countryCode() === 'DE') {
                    if ($this->hasValue($feature->Value1)) {
                        $result->add('feature.germany_branch_key', $path.'.Value1', 'For German poste-restante delivery only the feature ID must be sent; omit the branch key.');
                    }
                } else {
                    $this->requireNumericValue($feature->Value1, $path.'.Value1', $result);
                }

                if (in_array($feature->code()->known(), [Features::PreferredPickupBranch, Features::PreferredPickupStation], true)
                    && ! $shipment->OURecipientAddress->hasPhoneOrEmail()) {
                    $result->add(
                        $feature->code()->known() === Features::PreferredPickupBranch ? '10030' : '10032',
                        'OURecipientAddress',
                        'Preferred branch/station delivery requires a recipient phone number or email address.',
                    );
                }
                break;

            case Features::POBox:
                $this->requireNumericValue($feature->Value1, $path.'.Value1', $result);
                $this->requireValue($feature->Value2, $path.'.Value2', $result);
                break;

            case Features::DirectDelivery:
            case Features::SenderNotification:
            case Features::PreferredDropLocation:
            case Features::ShortStoragePeriod:
            case Features::PreferredTimeWindow:
                $this->requireValue($feature->Value1, $path.'.Value1', $result);
                break;

            case Features::PreferredNeighbor:
                $this->requireValue($feature->Value1, $path.'.Value1', $result);
                $this->requireValue($feature->Value2, $path.'.Value2', $result);
                break;

            default:
                break;
        }
    }

    private function validateShippingWindow(ShipmentRow $shipment, ValidationResult $result): void
    {
        $from = $shipment->ShippingDateTimeFrom;
        $to = $shipment->ShippingDateTimeTo;

        $fromValid = $this->validateDateTime($from, 'ShippingDateTimeFrom', $result);
        $toValid = $this->validateDateTime($to, 'ShippingDateTimeTo', $result);

        if ($to !== null && $from === null) {
            $result->add('shipment.shipping_window', 'ShippingDateTimeFrom', 'ShippingDateTimeFrom is required when ShippingDateTimeTo is supplied.');
        }

        // Both values are in the wire format, so they compare correctly as strings.
        if ($fromValid && $toValid && $from !== null && $to !== null && $to < $from) {
            $result->add('shipment.shipping_window', 'ShippingDateTimeTo', 'ShippingDateTimeTo may not be earlier than ShippingDateTimeFrom.');
        }
    }

    /** Report a date that is not in the PLC wire format; returns whether the value is present and valid. */
    private function validateDateTime(?string $value, string $path, ValidationResult $result): bool
    {
        if ($value === null) {
            return false;
        }

        if (! PlcDateTime::isWireFormat($value)) {
            $result->add('shipment.datetime_format', $path, sprintf('%s must be a date in the format Y-m-d\\TH:i:s, for example 2025-01-31T13:00:00.', $path));

            return false;
        }

        return true;
    }

    private function validateReturnOptions(ShipmentRow $shipment, ValidationResult $result): void
    {
        if ($shipment->ReturnOptionID === ReturnOptions::AfterDays->value
            && ($shipment->ReturnDays === null || $shipment->ReturnDays <= 0)) {
            $result->add('shipment.return_days', 'ReturnDays', 'ReturnDays must be greater than zero when ReturnOptionID is AfterDays.');
        }
    }

    private function validateWeightRequirements(ShipmentRow $shipment, ValidationResult $result): void
    {
        $product = $shipment->knownProduct();

        if ($product === null || ! $product->requiresWeight()) {
            return;
        }

        if ($shipment->ColloList === null || count($shipment->ColloList) === 0) {
            $result->add('shipment.weight_required', 'ColloList', 'This product requires at least one parcel with a weight.');

            return;
        }

        foreach ($shipment->ColloList as $index => $collo) {
            if ($collo->Weight === null || $collo->Weight <= 0) {
                $result->add('shipment.weight_required', sprintf('ColloList.%s.Weight', $index), 'A positive parcel weight is required for this product.');
            }
        }
    }

    private function validateCustoms(ShipmentRow $shipment, ValidationResult $result): void
    {
        if (! $this->customsRequirementResolver->requiresCustoms($shipment->OUShipperAddress, $shipment->OURecipientAddress)) {
            return;
        }

        if ($shipment->OUShipperAddress !== null && ! $shipment->OUShipperAddress->hasPhoneOrEmail()) {
            $result->add('10074', 'OUShipperAddress', 'Customs shipments require a sender phone number or email address.');
        }

        if (! $shipment->OURecipientAddress->hasPhoneOrEmail()) {
            $result->add('10075', 'OURecipientAddress', 'Customs shipments require a recipient phone number or email address.');
        }

        if ($shipment->ColloList === null || count($shipment->ColloList) === 0) {
            $result->add('10076', 'ColloList', 'Customs shipments require parcel article data.');

            return;
        }

        $currencies = [];

        foreach ($shipment->ColloList as $colloIndex => $collo) {
            if ($collo->ColloArticleList === null || count($collo->ColloArticleList) === 0) {
                $result->add('10076', sprintf('ColloList.%s.ColloArticleList', $colloIndex), 'Every parcel in a customs shipment requires at least one article.');

                continue;
            }

            foreach ($collo->ColloArticleList as $articleIndex => $article) {
                $path = sprintf('ColloList.%s.ColloArticleList.%s', $colloIndex, $articleIndex);
                $this->validateCustomsArticle($article, $path, $currencies, $result);
            }
        }

        if (count(array_unique($currencies)) > 1) {
            $result->add('10077', 'ColloList.*.ColloArticleList.*.CurrencyID', 'All customs articles in a shipment must use the same currency.');
        }
    }

    /** @param  list<string>  $currencies */
    private function validateCustomsArticle(ColloArticleRow $article, string $path, array &$currencies, ValidationResult $result): void
    {
        // A missing ArticleName is already reported as article.required.
        if ($article->ArticleName !== null) {
            $this->requireValue($article->ArticleName, $path.'.ArticleName', $result);
        }

        if ($article->CustomsOptionID === CustomsOptions::Dokumente) {
            return;
        }

        if ($article->Quantity === null || $article->Quantity <= 0) {
            $result->add('10076', $path.'.Quantity', 'Quantity must be greater than zero for non-document customs articles.');
        }

        if ($article->UnitID === null) {
            $result->add('10076', $path.'.UnitID', 'UnitID is required for non-document customs articles.');
        }

        $hsTariff = $article->HSTariffNumber === null ? '' : (string) $article->HSTariffNumber;

        if (preg_match('/^\d{6,10}$/', $hsTariff) !== 1) {
            $result->add('10079', $path.'.HSTariffNumber', 'HSTariffNumber must contain 6 to 10 digits.');
        }

        if (preg_match('/^[A-Z]{2}$/', strtoupper((string) $article->CountryOfOriginID)) !== 1) {
            $result->add('10076', $path.'.CountryOfOriginID', 'CountryOfOriginID must be a two-letter ISO country code.');
        }

        if ($article->ValueOfGoodsPerUnit === null) {
            $result->add('10076', $path.'.ValueOfGoodsPerUnit', 'ValueOfGoodsPerUnit is required for non-document customs articles.');
        } elseif ($article->ValueOfGoodsPerUnit <= 0) {
            $result->add('10097', $path.'.ValueOfGoodsPerUnit', 'ValueOfGoodsPerUnit must be greater than zero.');
        }

        if (preg_match('/^[A-Z]{3}$/', strtoupper((string) $article->CurrencyID)) !== 1) {
            $result->add('10076', $path.'.CurrencyID', 'CurrencyID must be a three-letter currency code.');
        } else {
            $currencies[] = strtoupper((string) $article->CurrencyID);
        }

        if ($article->ConsumerUnitNetWeight === null || $article->ConsumerUnitNetWeight <= 0) {
            $result->add('10076', $path.'.ConsumerUnitNetWeight', 'ConsumerUnitNetWeight must be greater than zero.');
        }
    }

    private function requireValue(?string $value, string $path, ValidationResult $result): void
    {
        if (! $this->hasValue($value)) {
            $result->add('feature.value_required', $path, 'A value is required.');
        }
    }

    private function requireNumericValue(?string $value, string $path, ValidationResult $result): void
    {
        if (! $this->hasValue($value) || ! ctype_digit((string) $value)) {
            $result->add('feature.numeric_value_required', $path, 'A numeric value is required.');
        }
    }

    /**
     * Report a missing, non-decimal or non-positive amount; returns whether the amount is valid.
     * Value1 is an xs:string in Post's schema: the format required here is the package's choice
     * of a decimal number as Post parses it. The amount is sent as written, so it must be one as
     * it stands: an optional sign, digits and an optional fraction after a dot, no exponent, no spaces.
     */
    private function requirePositiveAmount(?string $value, string $path, ValidationResult $result, string $code = 'feature.amount_required'): bool
    {
        if ($value === null || preg_match(PlcDecimalCast::DECIMAL_PATTERN, $value) !== 1 || (float) $value <= 0) {
            $result->add($code, $path, 'A positive amount is required.');

            return false;
        }

        return true;
    }

    /**
     * Post states these limits in EUR, so only an amount in EUR is compared with them, and
     * only an amount in EUR is held to cents: at most two fraction digits.
     */
    private function checkEuroAmount(FeatureRow $feature, float $max, string $code, string $path, string $subject, ValidationResult $result): void
    {
        if (strtoupper(trim((string) $feature->Value2)) !== 'EUR') {
            return;
        }

        if ((float) $feature->Value1 > $max) {
            $result->add($code, $path.'.Value1', sprintf('%s is limited to EUR %s.', $subject, number_format($max, 2, '.', ',')));
        }

        if (preg_match('/\.\d{3,}$/D', (string) $feature->Value1) === 1) {
            $result->add('feature.amount_precision', $path.'.Value1', 'An amount in EUR may have at most two fraction digits.');
        }
    }

    private function requireCurrency(?string $value, string $path, ValidationResult $result): void
    {
        if (preg_match('/^[A-Z]{3}$/', strtoupper((string) $value)) !== 1) {
            $result->add('feature.currency_required', $path, 'A three-letter currency code is required.');
        }
    }

    private function requireDate(?string $value, string $path, ValidationResult $result): void
    {
        if (! $this->hasValue($value)) {
            $result->add('feature.value_required', $path, 'A value is required.');

            return;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);

        if ($date === false || $date->format('Y-m-d') !== $value) {
            $result->add('feature.date_format', $path, 'A date in the format Y-m-d is required, for example 2025-01-31.');
        }
    }

    private function requirePipeParts(?string $value, int $parts, string $path, ValidationResult $result): void
    {
        $split = array_map('trim', explode('|', (string) $value));

        if (count($split) !== $parts || in_array('', $split, true)) {
            $result->add('10037', $path, sprintf('Value must contain %d non-empty pipe-separated parts.', $parts));
        }
    }

    private function hasValue(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }
}
