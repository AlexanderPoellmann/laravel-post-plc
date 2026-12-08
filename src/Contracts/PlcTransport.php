<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Contracts;

use AlexanderPoellmann\LaravelPostPlc\Enums\ServiceMethods;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\PlcRequestException;
use AlexanderPoellmann\LaravelPostPlc\Transport\PlcResponse;

interface PlcTransport
{
    /**
     * Call a PLC operation at a service address.
     *
     * @param  string  $location  the service address, such as https://plc.post.at/Post.Webservice/ShippingService.svc/secure
     * @param  array<string, mixed>  $payload
     *
     * @throws PlcRequestException when the call fails (for example a SoapFault)
     */
    public function call(string $location, ServiceMethods $method, array $payload): PlcResponse;
}
