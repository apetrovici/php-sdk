<?php

namespace GlobalPayments\Api\Tests\Unit\Builders\RequestBuilder\WpAccess;

use GlobalPayments\Api\Builders\RequestBuilder\RequestBuilderFactory;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessCancelRequestBuilder;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Enums\GatewayProvider;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTransaction;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use PHPUnit\Framework\TestCase;

class WpAccessCancelRequestBuilderTest extends TestCase
{
    public function testDirectAndFactoryDispatchSerializeSelectedLinkAndOptionalReference(): void
    {
        $payment = new WpAccessTransaction();
        $payment->links = ['cardPayments:cancel' => [
            'href' => 'https://try.access.worldpay.com/payments/authorizations/cancellations/selected',
        ]];
        $config = new WpAccessConfig();
        $config->environment = Environment::TEST;
        $builder = $payment->void();
        $factoryBuilder = (new RequestBuilderFactory())->getRequestBuilder($builder, GatewayProvider::WP_ACCESS);
        $this->assertInstanceOf(WpAccessCancelRequestBuilder::class, $factoryBuilder);
        foreach ([new WpAccessCancelRequestBuilder(), $factoryBuilder] as $requestBuilder) {
            $request = $requestBuilder->buildRequest($builder, $config);
            $this->assertSame('POST', $request->httpVerb);
            $this->assertSame('/payments/authorizations/cancellations/selected', $request->endpoint);
            $this->assertSame('', $request->requestBody);
            $this->assertNull($request->queryParams);
            $this->assertSame(['Accept' => 'application/vnd.worldpay.payments-v7+json'], $request->headers);
            $request = $requestBuilder->buildRequest($builder->withReference('référence'), $config);
            $this->assertSame(['reference' => 'référence'], json_decode($request->requestBody, true));
            $builder->reference = null;
        }
    }
}
