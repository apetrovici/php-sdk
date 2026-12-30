<?php

namespace GlobalPayments\Api\Tests\Unit\Builders\RequestBuilder\WpAccess;

use GlobalPayments\Api\Builders\RequestBuilder\RequestBuilderFactory;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessTokenRequestBuilder;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Enums\GatewayProvider;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Gateways\WpAccessConnector;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Services\WpAccessPaymentQueryService;
use GlobalPayments\Api\Services\WpAccessTokenService;
use PHPUnit\Framework\TestCase;

class WpAccessTokenRequestBuilderTest extends TestCase
{
    private WpAccessConfig $config;

    protected function setUp(): void
    {
        $this->config = new WpAccessConfig();
        $this->config->environment = Environment::TEST;
    }

    public function testListRequest(): void
    {
        $request = (new WpAccessTokenRequestBuilder())
            ->buildRequest(WpAccessTokenService::listByNamespace('ns-1'), $this->config);
        $this->assertSame('GET', $request->httpVerb);
        $this->assertSame('/tokens', $request->endpoint);
        $this->assertNull($request->requestBody);
        $this->assertSame(['namespace' => 'ns-1'], $request->queryParams);
        $this->assertSame(['Accept' => 'application/vnd.worldpay.tokens-v3.hal+json'], $request->headers);
    }

    public function testRetrieveAndDeleteRequests(): void
    {
        $builder = new WpAccessTokenRequestBuilder();
        $cases = [
            ['GET', WpAccessTokenService::retrieve('https://try.access.worldpay.com/tokens/syntheticA')],
            ['GET', WpAccessTokenService::retrieveByLinkData('syntheticA')],
            ['DELETE', WpAccessTokenService::delete('/tokens/syntheticA')],
            ['DELETE', WpAccessTokenService::deleteByLinkData('syntheticA')],
        ];
        foreach ($cases as [$verb, $tokenBuilder]) {
            $request = $builder->buildRequest($tokenBuilder, $this->config);
            $this->assertSame($verb, $request->httpVerb);
            $this->assertSame('/tokens/syntheticA', $request->endpoint);
            $this->assertNull($request->requestBody);
            $this->assertNull($request->queryParams);
            $this->assertSame(['Accept' => WpAccessTokenRequestBuilder::MEDIA_TYPE], $request->headers);
        }
    }

    public function testUnsafeReferenceAndWrongBuilderAreRejected(): void
    {
        try {
            (new WpAccessTokenRequestBuilder())
                ->buildRequest(WpAccessTokenService::retrieve('https://evil.example/tokens/a'), $this->config);
            $this->fail('Expected rejection.');
        } catch (ArgumentException $exception) {
            $this->assertStringContainsString('token link', $exception->getMessage());
        }
        $this->expectException(ArgumentException::class);
        (new WpAccessTokenRequestBuilder())->buildRequest(WpAccessPaymentQueryService::byReference('r'), $this->config);
    }

    public function testJsonBuildingUnsupported(): void
    {
        $this->expectException(UnsupportedTransactionException::class);
        (new WpAccessTokenRequestBuilder())->buildRequestFromJson('{}', $this->config);
    }

    public function testFactoryRoutesTokenBuilders(): void
    {
        $factory = new RequestBuilderFactory();
        $this->assertInstanceOf(
            WpAccessTokenRequestBuilder::class,
            $factory->getRequestBuilder(WpAccessTokenService::deleteByLinkData('a'), GatewayProvider::WP_ACCESS)
        );
        $this->assertFalse(WpAccessTokenRequestBuilder::canProcess(WpAccessPaymentQueryService::byReference('r')));
    }

    public function testNamespaceQueryEncoding(): void
    {
        $connector = new TokenQueryStringConnector($this->config);
        $this->assertSame('?namespace=a%2Fb', $connector->query(['namespace' => 'a/b']));
        $this->assertSame('?namespace=0', $connector->query(['namespace' => '0']));
    }
}

class TokenQueryStringConnector extends WpAccessConnector
{
    public function query(array $params): string
    {
        return $this->buildQueryString($params);
    }
}
