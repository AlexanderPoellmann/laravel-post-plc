<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Contracts;

use SoapClient;

interface SoapClientFactory
{
    /**
     * @param  string  $wsdl  a local path or URL of the PLC WSDL
     * @param  string  $location  the service address the requests are sent to
     */
    public function make(string $wsdl, string $location): SoapClient;
}
