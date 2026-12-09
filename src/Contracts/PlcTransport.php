<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Contracts;

use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcResponseException;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;

interface PlcTransport
{
    /**
     * Call a PLC operation at a service address.
     *
     * @param  string  $location  the service address, such as https://plc.post.at/Post.Webservice/ShippingService.svc/secure
     * @param  array<string, mixed>  $payload
     *
     * @throws PlcRequestException when the call fails (for example a SoapFault); its PlcRequestException::$outcome says whether Post may have carried it out
     * @throws PlcResponseException when Post answered a shipment-creating call, but the answer could not be decoded
     */
    public function call(string $location, ServiceMethods $method, array $payload): PlcResponse;
}
