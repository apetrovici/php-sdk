<?php

namespace GlobalPayments\Api\Entities\WpAccess;

class WpAccessPaymentQueryPage
{
    /** @var WpAccessTransactionSummary[] */
    public array $payments = [];
    public ?array $links = null;
    public ?string $nextLink = null;
    public array $providerData = [];
    public ?array $responseHeaders = null;
}
