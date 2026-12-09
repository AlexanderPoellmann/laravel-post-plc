<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Shipping;

use AlexanderPoellmann\LaravelPostPlc\Classes\Collo;
use AlexanderPoellmann\LaravelPostPlc\Classes\Shipment as PostShipment;
use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\AddressRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\Enums\LabelSizes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PaperLayouts;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterEncoding;
use AlexanderPoellmann\LaravelPostPlc\Enums\PrinterLanguages;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Validation\ShipmentValidator;
use AlexanderPoellmann\LaravelPostPlc\ValueObjects\ProductCode;
use AlexanderPoellmann\Shipping\Contracts\Carrier;
use AlexanderPoellmann\Shipping\Contracts\CreatesShipments;
use AlexanderPoellmann\Shipping\Data\Address;
use AlexanderPoellmann\Shipping\Data\Label;
use AlexanderPoellmann\Shipping\Data\Parcel;
use AlexanderPoellmann\Shipping\Data\Shipment;
use AlexanderPoellmann\Shipping\Data\ShipmentResult;
use AlexanderPoellmann\Shipping\Data\TrackingNumber;
use InvalidArgumentException;
use LogicException;
use UnexpectedValueException;

final readonly class PostPlcShippingAdapter implements Carrier, CreatesShipments
{
    /** The NumberTypeID of Post's own parcel number, the barcode on Post's labels. */
    private const int POST_PARCEL_NUMBER_TYPE = 213;

    private ?ProductCode $product;

    private ShipmentValidator $validator;

    public function __construct(
        private LaravelPostPlc $client,
        PostProductCodes|ProductCode|string|null $product = null,
        private PrinterLanguages $printerLanguage = PrinterLanguages::PDF,
        private LabelSizes $labelSize = LabelSizes::LONG,
        private PaperLayouts $paperLayout = PaperLayouts::A5T,
        private PrinterEncoding $encoding = PrinterEncoding::UTF,
        ?ShipmentValidator $validator = null,
    ) {
        if (! in_array($printerLanguage, [PrinterLanguages::PDF, PrinterLanguages::ZPL2, PrinterLanguages::None], true)) {
            throw new InvalidArgumentException('The shipping adapter supports PDF, ZPL2 and None. Use the native ImportShipmentReturnImage operation for image labels.');
        }

        $this->product = $product === null ? null : ProductCode::from($product);
        $this->validator = $validator ?? app(ShipmentValidator::class);
    }

    public function carrier(): string
    {
        return 'post-plc';
    }

    /**
     * An adapter that sends with this profile's credentials, to its endpoint.
     * The product, printer settings and validator are kept.
     */
    public function forProfile(string|PlcConfiguration $profile): static
    {
        return new self(
            $this->client->forProfile($profile),
            $this->product,
            $this->printerLanguage,
            $this->labelSize,
            $this->paperLayout,
            $this->encoding,
            $this->validator,
        );
    }

    public function forProduct(PostProductCodes|ProductCode|string $product): self
    {
        return new self(
            $this->client,
            $product,
            $this->printerLanguage,
            $this->labelSize,
            $this->paperLayout,
            $this->encoding,
            $this->validator,
        );
    }

    public function withPrinter(
        PrinterLanguages $language = PrinterLanguages::PDF,
        LabelSizes $labelSize = LabelSizes::LONG,
        PaperLayouts $paperLayout = PaperLayouts::A5T,
        PrinterEncoding $encoding = PrinterEncoding::UTF,
    ): self {
        return new self($this->client, $this->product, $language, $labelSize, $paperLayout, $encoding, $this->validator);
    }

    /**
     * @throws PlcRequestException when Post rejects the shipment or the call fails; check $outcome or mayHaveCreatedShipment() before resending
     * @throws PlcResponseException when Post created the shipment but its response cannot be read, or Post's answer carries no tracking code
     */
    public function createShipment(Shipment $shipment): ShipmentResult
    {
        if ($this->product === null) {
            throw new LogicException('Configure an Austrian Post product with forProduct() before creating a shipment.');
        }

        // Post's answer carries no shipment number: the reference, sent as Number,
        // is the only handle for cancelling or looking up the shipment later.
        $validation = $this->validator->validateReference($shipment->reference);

        $native = (new PostShipment($this->client->configuration()))
            ->using($this->product)
            ->withPrinter($this->printerLanguage, $this->labelSize, $this->paperLayout, $this->encoding)
            ->from($this->address($shipment->sender))
            ->to($this->address($shipment->recipient))
            ->parcels(array_map($this->parcel(...), $shipment->parcels));

        if ($validation->isValid() && $shipment->reference !== null) {
            $native->withNumber($shipment->reference)->shipperReferences($shipment->reference);
        }

        if ($shipment->shippingDate !== null) {
            $native->shippingWindow($shipment->shippingDate);
        }

        $row = $native->get();
        $validation->merge($this->validator->validate($row))->throwIfInvalid();

        $response = $this->client->request(ServiceMethods::ImportShipment, $row, asRow: true);
        $result = $this->client->toData(ImportShipmentResult::class);

        if ($result->errorCode !== null && $result->errorCode !== '') {
            // Rejected, or Unknown when the answer also carries tracking codes or documents.
            throw PlcRequestException::fromErrorAnswer($response, $result->errorCode, $result->errorMessage);
        }

        // From here on the shipment may exist at Post: nothing may lose the response.
        return PlcResponseException::guard($response, function () use ($result): ShipmentResult {
            $trackingNumbers = $this->trackingNumbers($result);

            // An answer without a tracking code is not a created shipment, but it may stand for one.
            if ($trackingNumbers === []) {
                throw new UnexpectedValueException('Post answered without a tracking code.');
            }

            return new ShipmentResult($trackingNumbers, $this->labels($result, $trackingNumbers));
        });
    }

    private function address(Address $address): AddressRow
    {
        return new AddressRow(
            ThirdPartyID: null,
            VatId: null,
            Name1: $address->name,
            Name2: $address->name2,
            Name3: $address->contactPerson,
            Name4: null,
            AddressLine1: $address->street,
            HouseNumber: $address->houseNumber,
            AddressLine2: $address->additional,
            PostalCode: $address->postalCode,
            CountryID: strtoupper($address->countryCode),
            City: $address->city,
            Tel1: $address->phone,
            Tel2: null,
            Fax: null,
            Email: $address->email,
            Homepage: null,
            EORINumber: null,
            PersonalTaxNumber: null,
        );
    }

    private function parcel(Parcel $parcel): ColloRow
    {
        $native = new Collo;

        if ($parcel->weightInGrams !== null) {
            $native->weight($parcel->weightInGrams / 1000);
        }

        if ($parcel->lengthInMillimeters !== null) {
            $native
                ->length((int) ceil($parcel->lengthInMillimeters / 10))
                ->width((int) ceil($parcel->widthInMillimeters / 10))
                ->height((int) ceil($parcel->heightInMillimeters / 10));
        }

        return $native->get();
    }

    /**
     * One tracking number per parcel that has at least one code. Its value is
     * Post's own parcel number (NumberTypeID 213); every other non-empty code
     * of the parcel becomes an alias, in response order. Without a 213 code,
     * the first non-empty code is the value.
     *
     * @return list<TrackingNumber>
     */
    private function trackingNumbers(ImportShipmentResult $result): array
    {
        $trackingNumbers = [];

        foreach ($result->ImportShipmentResult ?? [] as $collo) {
            $codes = [];
            $postParcelNumber = null;

            foreach ($collo->ColloCodeList ?? [] as $code) {
                $value = trim((string) $code->Code);

                if ($value === '') {
                    continue;
                }

                $codes[] = $value;

                if ($postParcelNumber === null && (int) $code->NumberTypeID === self::POST_PARCEL_NUMBER_TYPE) {
                    $postParcelNumber = $value;
                }
            }

            if ($codes === []) {
                continue;
            }

            $value = $postParcelNumber ?? $codes[0];
            $trackingNumbers[] = new TrackingNumber($value, array_values(array_diff($codes, [$value])));
        }

        return $trackingNumbers;
    }

    /**
     * @param  list<TrackingNumber>  $trackingNumbers
     * @return list<Label>
     */
    private function labels(ImportShipmentResult $result, array $trackingNumbers): array
    {
        // PDF and ZPL are shipment-level documents and may cover several parcels.
        $trackingNumber = count($result->ImportShipmentResult ?? []) === 1 && count($trackingNumbers) === 1
            ? $trackingNumbers[0]
            : null;
        $labels = [];

        if ($result->pdfData !== null && $result->pdfData !== '') {
            $contents = base64_decode($result->pdfData, true);

            if ($contents === false || $contents === '') {
                throw new UnexpectedValueException('PLC returned invalid base64 PDF label data.');
            }

            $labels[] = new Label(
                trackingNumber: $trackingNumber,
                contents: $contents,
                mimeType: 'application/pdf',
                format: 'pdf',
            );
        }

        if ($result->zplLabelData !== null && $result->zplLabelData !== '') {
            $labels[] = new Label(
                trackingNumber: $trackingNumber,
                contents: $result->zplLabelData,
                mimeType: 'application/zpl',
                format: 'zpl',
            );
        }

        return $labels;
    }
}
