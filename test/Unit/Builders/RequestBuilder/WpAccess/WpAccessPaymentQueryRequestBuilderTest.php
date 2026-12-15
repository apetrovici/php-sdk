<?php

namespace GlobalPayments\Api\Tests\Unit\Builders\RequestBuilder\WpAccess;

use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessPaymentQueryRequestBuilder;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Services\WpAccessPaymentQueryService;
use PHPUnit\Framework\TestCase;

class WpAccessPaymentQueryRequestBuilderTest extends TestCase
{
    public function testRequestsUseDistinctPathsAndParameters(): void
    {
        $config = new WpAccessConfig();
        $config->environment = Environment::TEST;
        $builder = new WpAccessPaymentQueryRequestBuilder();
        $reference = $builder->buildRequest(WpAccessPaymentQueryService::byReference('ref & value'), $config);
        $this->assertSame('GET', $reference->httpVerb);
        $this->assertSame('/paymentQueries/payments', $reference->endpoint);
        $this->assertSame(['transactionReference' => 'ref & value'], $reference->queryParams);
        $this->assertNull($reference->requestBody);
        $this->assertSame(WpAccessPaymentQueryRequestBuilder::MEDIA_TYPE, $reference->headers['Accept']);

        $detail = $builder->buildRequest(WpAccessPaymentQueryService::byPaymentId('id/part'), $config);
        $this->assertSame('/paymentQueries/payments/id%2Fpart', $detail->endpoint);
        $archive = $builder->buildRequest(WpAccessPaymentQueryService::archiveByReference('ref', 'entity'), $config);
        $this->assertSame('/paymentQueries/archivedPayments', $archive->endpoint);
        $this->assertSame(['transactionReference' => 'ref', 'entityReference' => 'entity'], $archive->queryParams);

        $next = $builder->buildRequest(
            WpAccessPaymentQueryService::nextPage('/paymentQueries/payments?cursor=a%2Bb%3D'),
            $config
        );
        $this->assertSame('/paymentQueries/payments?cursor=a%2Bb%3D', $next->endpoint);
        $this->assertNull($next->queryParams);
    }
}
