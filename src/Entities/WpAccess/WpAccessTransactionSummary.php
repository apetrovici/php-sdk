<?php

namespace GlobalPayments\Api\Entities\WpAccess;

use GlobalPayments\Api\Entities\Reporting\TransactionSummary;

class WpAccessTransactionSummary extends TransactionSummary
{
    public ?string $lastEvent = null;
    public ?array $events = null;
    public ?array $links = null;
    public array $providerData = [];
    public ?int $amountMinorUnits = null;
}
