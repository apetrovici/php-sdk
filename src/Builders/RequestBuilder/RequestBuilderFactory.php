<?php

namespace GlobalPayments\Api\Builders\RequestBuilder;

use GlobalPayments\Api\Builders\BaseBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\GpApi\GpApiAuthorizationRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\GpApi\GpApiFileProcessingRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\GpApi\GpApiManagementRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\GpApi\GpApiMiCRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\GpApi\GpApiPayFacRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\GpApi\GpApiRecurringRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\GpApi\GpApiReportRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\GpApi\GpApiSecureRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\GpEcom\GpEcomAuthorizationRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\GpEcom\GpEcomManagementRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\GpEcom\GpEcomRecurringRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\GpEcom\GpEcomReportRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\TransactionApi\TransactionApiReportRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\TransactionApi\TransactionApiManagementRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\TransactionApi\TransactionApiAuthorizationRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\AccessHppCreateTransactionRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessCancelRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessCaptureRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessPaymentQueryRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessRefundRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessTokenRequestBuilder;

use GlobalPayments\Api\Entities\Enums\GatewayProvider;

class RequestBuilderFactory
{
    private static $processes = [
        GatewayProvider::GP_ECOM => [
            GpEcomRecurringRequestBuilder::class,
            GpEcomAuthorizationRequestBuilder::class,
            GpEcomReportRequestBuilder::class,
            GpEcomManagementRequestBuilder::class,
        ],
        GatewayProvider::GP_API => [
            GpApiAuthorizationRequestBuilder::class,
            GpApiManagementRequestBuilder::class,
            GpApiReportRequestBuilder::class,
            GpApiSecureRequestBuilder::class,
            GpApiPayFacRequestBuilder::class,
            GpApiMiCRequestBuilder::class,
            GpApiFileProcessingRequestBuilder::class,
            GpApiRecurringRequestBuilder::class,
        ],
        GatewayProvider::TRANSACTION_API => [
            TransactionApiReportRequestBuilder::class,
            TransactionApiManagementRequestBuilder::class,
            TransactionApiAuthorizationRequestBuilder::class
        ],
        GatewayProvider::WP_ACCESS => [
            AccessHppCreateTransactionRequestBuilder::class,
            WpAccessCancelRequestBuilder::class,
            WpAccessCaptureRequestBuilder::class,
            WpAccessPaymentQueryRequestBuilder::class,
            WpAccessRefundRequestBuilder::class,
            WpAccessTokenRequestBuilder::class,
        ]
    ];

    public function getRequestBuilder(BaseBuilder $builder, string $gatewayProvider): ?object
    {
        if (!isset(self::$processes[$gatewayProvider])) {
            return null;
        }
        foreach (self::$processes[$gatewayProvider] as $gateway => $processName) {
            if (call_user_func(array($processName, 'canProcess'), $builder)) {
                return new $processName;
            }
        }

        return null;
    }
}
