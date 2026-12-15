<?php

namespace GlobalPayments\Api\Services;

use GlobalPayments\Api\Builders\WpAccessPaymentQueryBuilder;

class WpAccessPaymentQueryService
{
    public static function byReference(string $transactionReference): WpAccessPaymentQueryBuilder
    {
        return new WpAccessPaymentQueryBuilder(WpAccessPaymentQueryBuilder::REFERENCE, $transactionReference);
    }

    public static function byPaymentId(string $paymentId): WpAccessPaymentQueryBuilder
    {
        return new WpAccessPaymentQueryBuilder(WpAccessPaymentQueryBuilder::PAYMENT_ID, $paymentId);
    }

    public static function archiveByReference(
        string $transactionReference,
        string $entityReference
    ): WpAccessPaymentQueryBuilder {
        return new WpAccessPaymentQueryBuilder(
            WpAccessPaymentQueryBuilder::ARCHIVE,
            $transactionReference,
            $entityReference
        );
    }

    public static function nextPage(string $nextLink): WpAccessPaymentQueryBuilder
    {
        return new WpAccessPaymentQueryBuilder(WpAccessPaymentQueryBuilder::NEXT, $nextLink);
    }
}
