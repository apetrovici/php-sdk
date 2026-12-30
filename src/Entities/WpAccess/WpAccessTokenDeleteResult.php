<?php

namespace GlobalPayments\Api\Entities\WpAccess;

class WpAccessTokenDeleteResult
{
    public int $httpStatusCode;
    public ?array $responseHeaders = null;

    public function __construct(int $httpStatusCode, ?array $responseHeaders = null)
    {
        $this->httpStatusCode = $httpStatusCode;
        $this->responseHeaders = $responseHeaders;
    }
}
