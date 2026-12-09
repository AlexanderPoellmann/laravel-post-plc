<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Returns;

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ColloRow;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentAndGenerateBarcodeResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ShipmentRow;
use AlexanderPoellmann\LaravelPostPlc\Enums\Features;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\ShipmentValidationException;
use AlexanderPoellmann\LaravelPostPlc\LaravelPostPlc;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServices;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use AlexanderPoellmann\LaravelPostPlc\Validation\ShipmentValidator;
use AlexanderPoellmann\LaravelPostPlc\Validation\ValidationResult;
use InvalidArgumentException;
use Spatie\LaravelData\DataCollection;

final readonly class ReturnLabelService
{
    private ReturnShipmentFactory $factory;

    public function __construct(
        private LaravelPostPlc $client,
        private ShipmentValidator $validator,
    ) {
        $this->factory = new ReturnShipmentFactory($client);
    }

    /**
     * A service that sends with this profile's credentials, to its endpoint.
     * Its factory() switches with it, so the rows it builds and the endpoint
     * they are sent to come from the same profile.
     */
    public function forProfile(string|PlcConfiguration $profile): self
    {
        return new self($this->client->forProfile($profile), $this->validator);
    }

    /** Builds return rows with the credentials of the profile this service sends to. */
    public function factory(): ReturnShipmentFactory
    {
        return $this->factory;
    }

    /**
     * Validate and send a return shipment, and return the response with its label.
     *
     * @throws InvalidArgumentException when the product is known and is not a return product
     * @throws ShipmentValidationException before anything is sent
     * @throws PlcRequestException when PLC rejects the shipment or the call fails; check mayHaveCreatedShipment() before resending
     * @throws PlcResponseException when PLC responded but the response cannot be read or carries no tracking code; the shipment exists or may exist
     */
    public function createLabel(ShipmentRow $shipment, ?AllowedServices $allowedServices = null): ImportShipmentResult
    {
        $this->assertReturnShipment($shipment, $allowedServices);
        $response = $this->client->request(ServiceMethods::ImportShipment, $shipment, asRow: true);
        $result = $this->client->toData(ImportShipmentResult::class);

        $this->assertAccepted($response, $result->errorCode, $result->errorMessage, $result->ImportShipmentResult);

        return $result;
    }

    /**
     * Like createLabel(), with a QR code and a Code 128 barcode instead of a printable label.
     *
     * @throws InvalidArgumentException when the product is known and is neither Retourpaket nor sent with Business Paketmarke
     *
     * @see self::createLabel() for the other exceptions
     */
    public function createQr(ShipmentRow $shipment, ?AllowedServices $allowedServices = null): ImportShipmentAndGenerateBarcodeResult
    {
        $knownProduct = $shipment->knownProduct();
        $hasParcelStamp = false;

        foreach ($shipment->FeatureList ?? [] as $feature) {
            if ($feature->code()->equals(Features::BusinessParcelStamp)) {
                $hasParcelStamp = true;
                break;
            }
        }

        if ($knownProduct !== null && $knownProduct !== PostProductCodes::Retourpaket && ! $hasParcelStamp) {
            throw new InvalidArgumentException(sprintf(
                'The PLC mapping file lists QR-code generation only for Retourpaket (%s) and for Business Paketmarke (%s). Use createLabel() for other known return products.',
                PostProductCodes::Retourpaket->apiValue(),
                Features::BusinessParcelStamp->value,
            ));
        }

        $this->assertValidShipment($shipment, $allowedServices);
        $response = $this->client->request(ServiceMethods::ImportShipmentAndGenerateBarcode, $shipment, asRow: true);
        $result = $this->client->toData(ImportShipmentAndGenerateBarcodeResult::class);

        $this->assertAccepted($response, $result->errorCode, $result->errorMessage, $result->ImportShipmentAndGenerateBarcodeResult);

        return $result;
    }

    /** @param  DataCollection<int, ColloRow>|null  $colloRows */
    private function assertAccepted(PlcResponse $response, ?string $errorCode, ?string $errorMessage, ?DataCollection $colloRows): void
    {
        if ($errorCode !== null && $errorCode !== '') {
            throw PlcRequestException::fromErrorResponse($response, $errorCode, $errorMessage);
        }

        PlcResponseException::guard($response, static function () use ($response, $colloRows): void {
            foreach ($colloRows ?? [] as $collo) {
                foreach ($collo->ColloCodeList ?? [] as $code) {
                    if (trim((string) $code->Code) !== '') {
                        return;
                    }
                }
            }

            throw PlcResponseException::withoutTrackingCode($response);
        });
    }

    private function assertReturnShipment(ShipmentRow $shipment, ?AllowedServices $allowedServices): void
    {
        $knownProduct = $shipment->knownProduct();

        if ($knownProduct !== null && ! $knownProduct->isReturnProduct()) {
            throw new InvalidArgumentException(sprintf(
                'Product [%s] is not a documented PLC return product.',
                $shipment->productCode()->value,
            ));
        }

        $this->assertValidShipment($shipment, $allowedServices);
    }

    private function assertValidShipment(ShipmentRow $shipment, ?AllowedServices $allowedServices): void
    {
        $result = $this->validator->validate($shipment, $allowedServices)
            ->merge($this->credentialMismatches($shipment));

        if ($result->isInvalid()) {
            throw new ShipmentValidationException($result);
        }
    }

    /**
     * A row carries its own credentials, but it is sent to the endpoint of
     * this service's profile: they must belong together. The messages name
     * the field, never a credential value.
     */
    private function credentialMismatches(ShipmentRow $shipment): ValidationResult
    {
        $configuration = $this->client->configuration();
        $result = new ValidationResult;

        foreach ([
            'ClientID' => [$shipment->ClientID, $configuration->clientId],
            'OrgUnitID' => [$shipment->OrgUnitID, $configuration->orgUnitId],
            'OrgUnitGuid' => [strtolower($shipment->OrgUnitGuid), strtolower($configuration->orgUnitGuid)],
        ] as $field => [$supplied, $configured]) {
            if (trim($supplied) !== trim($configured)) {
                $result->add(
                    'shipment.credentials_mismatch',
                    $field,
                    sprintf('%s of the shipment does not match the profile this service sends with. Build the row with factory() of this service.', $field),
                );
            }
        }

        return $result;
    }
}
