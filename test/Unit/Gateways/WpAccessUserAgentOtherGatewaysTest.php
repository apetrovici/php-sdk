<?php

namespace GlobalPayments\Api\Tests\Unit\Gateways;

use GlobalPayments\Api\Gateways\Gateway;
use GlobalPayments\Api\Gateways\GatewayResponse;
use GlobalPayments\Api\Gateways\GpApiConnector;
use GlobalPayments\Api\Gateways\RestGateway;
use GlobalPayments\Api\ServiceConfigs\Gateways\GpApiConfig;
use GlobalPayments\Api\Utils\ReleaseVersionUtils;
use PHPUnit\Framework\TestCase;

/**
 * PLUG-3916 D1 / D23 baseline: the WP Access User-Agent work must not change
 * the SDK identification or header handling of other gateways.
 *
 * These checks are offline. TransactionApiConnector headers are only set
 * during a network authentication step and Portico's SDKNameVersion is only
 * produced inside a full transaction request, so neither is covered here;
 * for those gateways D1 rests on the unchanged shared files.
 */
class WpAccessUserAgentOtherGatewaysTest extends TestCase
{
    public function testGpApiConnectorKeepsItsSdkHeadersAndSendsNoUserAgent(): void
    {
        $connector = new GpApiConnector(new GpApiConfig());

        $this->assertSame(
            'php;version=' . ReleaseVersionUtils::getReleaseVersion(),
            $connector->headers['x-gp-sdk']
        );
        $this->assertSame(GpApiConnector::GP_API_VERSION, $connector->headers['X-GP-Version']);
        $this->assertSame('application/json', $connector->headers['Accept']);
        foreach (array_keys($connector->headers) as $name) {
            $this->assertNotSame('user-agent', strtolower((string) $name));
        }
    }

    public function testNonWpAccessRestGatewayPassesDynamicUserAgentHeadersThrough(): void
    {
        $gateway = new UserAgentBaselineRestGateway();
        $gateway->dynamicHeaders['User-Agent'] = 'synthetic-client/1.0';
        $gateway->dynamicHeaders['user-agent'] = 'synthetic-client/2.0';

        $gateway->send();

        $this->assertSame('synthetic-client/1.0', $gateway->capturedDynamicHeaders['User-Agent']);
        $this->assertSame('synthetic-client/2.0', $gateway->capturedDynamicHeaders['user-agent']);
        $this->assertSame(
            ['User-Agent' => 'synthetic-client/1.0', 'user-agent' => 'synthetic-client/2.0'],
            $gateway->dynamicHeaders
        );

        $prepare = new \ReflectionMethod(Gateway::class, 'prepareHeaders');
        if (PHP_VERSION_ID < 80100) {
            $prepare->setAccessible(true);
        }
        $lines = $prepare->invoke($gateway, '{}');

        $this->assertContains('User-Agent: synthetic-client/1.0', $lines);
        $this->assertContains('user-agent: synthetic-client/2.0', $lines);
    }
}

class UserAgentBaselineRestGateway extends RestGateway
{
    public array $capturedHeaders = [];
    public array $capturedDynamicHeaders = [];

    public function send(): void
    {
        $this->doTransaction('POST', '/test', '{}');
    }

    protected function sendRequest($verb, $endpoint, $data = null, ?array $queryStringParams = null)
    {
        $this->capturedHeaders = $this->headers;
        $this->capturedDynamicHeaders = $this->dynamicHeaders;
        $response = new GatewayResponse();
        $response->statusCode = 200;
        $response->rawResponse = '{}';
        $response->header = '';
        return $response;
    }
}
