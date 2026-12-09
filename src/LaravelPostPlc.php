<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc;

use AlexanderPoellmann\LaravelPostPlc\Configuration\PlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Contracts\PlcTransport;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\BuildGroupageShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\CancelPickupOrderResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\CancelShipmentsResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\CompleteGroupageShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\GetAllowedServicesForCountryResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\GetAvailableTimeWindowsForPickupOrderResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportAddressResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportPickupOrderBusinessResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentAndGenerateBarcodeResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentForceResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\ImportShipmentReturnImageResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PerformEndOfDayResult;
use AlexanderPoellmann\LaravelPostPlc\DataTransferObjects\PerformEndOfDaySelectResult;
use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
use AlexanderPoellmann\LaravelPostPlc\Support\PayloadNormalizer;
use AlexanderPoellmann\LaravelPostPlc\Testing\FakePlcTransport;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;
use Illuminate\Support\Collection;
use LogicException;
use Spatie\LaravelData\Data;

class LaravelPostPlc
{
    protected ?ServiceMethods $method = null;

    protected ?PlcResponse $response = null;

    protected PlcConfiguration $configuration;

    /**
     * @param  PlcConfiguration|null  $configuration  null reads the default profile from post-plc
     * @param  PlcTransport|null  $transport  null resolves the container's transport for each call
     */
    public function __construct(
        ?PlcConfiguration $configuration = null,
        protected ?PlcTransport $transport = null,
    ) {
        $this->configuration = $configuration ?? PlcConfiguration::fromConfig();
    }

    /** The service address requests are sent to. */
    public function endpoint(): string
    {
        return $this->configuration->endpoint();
    }

    public function configuration(): PlcConfiguration
    {
        return $this->configuration;
    }

    public function forProfile(string|PlcConfiguration $profile): self
    {
        $configuration = $profile instanceof PlcConfiguration
            ? $profile
            : PlcConfiguration::fromConfig($profile);

        return new self($configuration, $this->transport);
    }

    /**
     * Sent as CustomerProduct; null when no identifier is configured. The get*()
     * accessors keep their names from 0.2.x for compatibility.
     */
    public function getIdentifier(): ?string
    {
        return $this->configuration->identifier;
    }

    public function getClientId(): string
    {
        return $this->configuration->clientId;
    }

    public function getOrgUnitId(): string
    {
        return $this->configuration->orgUnitId;
    }

    public function getOrgUnitGuid(): string
    {
        return $this->configuration->orgUnitGuid;
    }

    public function isConfigured(): bool
    {
        return $this->configuration->isConfigured();
    }

    public function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw InvalidPlcConfiguration::missingCredentials();
        }
    }

    /**
     * @param  Data|array<string, mixed>  $data
     *
     * @throws InvalidPlcConfiguration when client_id, org_unit_id or org_unit_guid is empty; nothing is sent. Not checked under LaravelPostPlc::fake(), where nothing reaches Post
     * @throws PlcRequestException when the call fails or Post answered an operation that creates no shipment with an empty body; its outcome says whether Post may have carried it out
     * @throws PlcResponseException when Post answered a shipment-creating call, but the answer could not be decoded or was empty
     */
    public function request(ServiceMethods $method, Data|array $data, bool $asRow = false): PlcResponse
    {
        $this->method = $method;
        $this->response = null;

        $transport = $this->transport();

        if (! $transport instanceof FakePlcTransport) {
            $this->assertConfigured();
        }

        $payload = PayloadNormalizer::request($data);
        $payload = $asRow ? ['row' => $payload] : $payload;

        $this->response = $transport->call($this->endpoint(), $method, $payload);

        return $this->response;
    }

    /**
     * Backward-compatible wrapper. New code can use request() when the
     * response is useful immediately.
     *
     * @param  Data|array<string, mixed>  $data
     * @param  bool  $as_row  named as in 0.2.x for compatibility; request() calls it $asRow
     *
     * @throws InvalidPlcConfiguration when client_id, org_unit_id or org_unit_guid is empty; not checked under LaravelPostPlc::fake()
     */
    public function call(ServiceMethods $method, Data|array $data, bool $as_row = false): void
    {
        $this->request($method, $data, $as_row);
    }

    /** Named as in 0.2.x for compatibility. */
    public function getResponse(): ?PlcResponse
    {
        return $this->response;
    }

    public function lastMethod(): ?ServiceMethods
    {
        return $this->method;
    }

    /**
     * The raw answer, normalised to arrays. It is not hydrated: if you hydrate
     * it yourself, keep getResponse() until you are done, or use toObject().
     *
     * @return array<string, mixed>
     *
     * @throws PlcResponseException when the response of a shipment-creating call cannot be read
     */
    public function toArray(): array
    {
        $response = $this->response;

        if ($response === null) {
            return [];
        }

        return $this->readingShipmentResponse(static fn (): array => $response->toArray());
    }

    /** @return Collection<string, mixed> */
    public function toCollection(): Collection
    {
        return collect($this->toArray());
    }

    /**
     * @template T of Data
     *
     * @param  class-string<T>  $dataClass
     * @return T
     *
     * @throws PlcResponseException when the response of a shipment-creating call cannot be hydrated
     */
    public function toData(string $dataClass): Data
    {
        return $this->readingShipmentResponse(fn (): Data => $dataClass::from($this->toArray()));
    }

    /**
     * The answer hydrated into the operation's `…Result` DTO. Like toData(),
     * this is a raw accessor: it does not throw on Post's `errorCode`. Check
     * `errorCode` yourself, or pass the response to
     * PlcRequestException::fromErrorResponse() for the package's classification.
     *
     * @throws PlcResponseException when the response of a shipment-creating call cannot be hydrated
     */
    public function toObject(): Data
    {
        if ($this->response === null) {
            throw new LogicException('No successful PLC response is available.');
        }

        $dataClass = match ($this->response->method) {
            ServiceMethods::ImportShipment => ImportShipmentResult::class,
            ServiceMethods::ImportShipmentAndGenerateBarcode => ImportShipmentAndGenerateBarcodeResult::class,
            ServiceMethods::ImportShipmentReturnImage => ImportShipmentReturnImageResult::class,
            ServiceMethods::ImportShipmentForce => ImportShipmentForceResult::class,
            ServiceMethods::ImportAddress => ImportAddressResult::class,
            ServiceMethods::PerformEndOfDay => PerformEndOfDayResult::class,
            ServiceMethods::PerformEndOfDaySelect => PerformEndOfDaySelectResult::class,
            ServiceMethods::CancelShipments => CancelShipmentsResult::class,
            ServiceMethods::GetAllowedServicesForCountry => GetAllowedServicesForCountryResult::class,
            ServiceMethods::GetAvailableTimeWindowsForPickupOrder => GetAvailableTimeWindowsForPickupOrderResult::class,
            ServiceMethods::ImportPickupOrderBusiness => ImportPickupOrderBusinessResult::class,
            ServiceMethods::CancelPickupOrder => CancelPickupOrderResult::class,
            ServiceMethods::BuildGroupageShipment => BuildGroupageShipmentResult::class,
            ServiceMethods::CompleteGroupageShipment => CompleteGroupageShipmentResult::class,
        };

        return $this->readingShipmentResponse(fn (): Data => $dataClass::from($this->toArray()));
    }

    /**
     * The transport bound in the container when the call is made, unless one
     * was passed to the constructor. Resolving it late lets
     * LaravelPostPlc::fake() reach clients that already exist.
     */
    private function transport(): PlcTransport
    {
        return $this->transport ?? app(PlcTransport::class);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    private function readingShipmentResponse(callable $read): mixed
    {
        return $this->response === null ? $read() : PlcResponseException::guard($this->response, $read);
    }
}
