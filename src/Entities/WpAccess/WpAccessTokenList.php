<?php

namespace GlobalPayments\Api\Entities\WpAccess;

class WpAccessTokenList
{
    /** @var WpAccessToken[] */
    public array $tokens = [];
    public ?array $responseHeaders = null;
}
