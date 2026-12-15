<?php

namespace GlobalPayments\Api\Tests\Unit\Gateways;

use GlobalPayments\Api\Builders\AccessHppCreateTransactionBuilder;
use GlobalPayments\Api\ConfiguredServices;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Exceptions\GatewayException;
use GlobalPayments\Api\Entities\IRequestLogger;
use GlobalPayments\Api\Gateways\GatewayResponse;
use GlobalPayments\Api\Gateways\WpAccessConnector;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Services\WpAccessPaymentQueryService;
use GlobalPayments\Api\ServicesContainer;
use PHPUnit\Framework\TestCase;

class WpAccessPaymentQueryConnectorTest extends TestCase
{
    private WpAccessConfig $config;
    private QueryTestConnector $connector;

    protected function setUp(): void
    {
        $this->config = new WpAccessConfig();
        $this->config->username = 'synthetic-user';
        $this->config->password = 'synthetic-password';
        $this->config->environment = Environment::TEST;
        $this->connector = new QueryTestConnector($this->config);
        $this->connector->serviceUrl = 'https://try.access.worldpay.com';
    }

    public function testQueryUsesIsolatedHeadersAndPreservesResponseMetadata(): void
    {
        $this->connector->headers['WP-CorrelationId'] = 'old-hpp';
        $this->connector->dynamicHeaders['wp-correlationid'] = 'dynamic';
        $this->connector->dynamicHeaders['host'] = 'untrusted.invalid';
        $this->connector->nextResponse = $this->response(200, '{"_embedded":{"payments":[]}}', "WP-CorrelationId: example\r\n");
        $result = $this->connector->processBuilderRequest(WpAccessPaymentQueryService::byReference('ref'));
        $this->assertSame([], $result->payments);
        $this->assertSame('example', $result->responseHeaders['wp-correlationid']);
        $this->assertArrayNotHasKey('WP-CorrelationId', $this->connector->capturedHeaders);
        $this->assertArrayNotHasKey('wp-correlationid', $this->connector->capturedDynamicHeaders);
        $this->assertArrayNotHasKey('host', $this->connector->capturedDynamicHeaders);
        $this->assertSame('old-hpp', $this->connector->headers['WP-CorrelationId']);
        $this->assertSame('dynamic', $this->connector->dynamicHeaders['wp-correlationid']);
        $this->assertSame('application/vnd.worldpay.payment-queries-v1.hal+json', $this->connector->capturedContentType);
        $this->assertSame('application/vnd.worldpay.payment_pages-v1.hal+json', $this->connector->currentContentType());
        $this->assertTrue($this->connector->capturedSecure);
    }

    public function testBuilderExecutesThroughNamedConfiguration(): void
    {
        $name = 'offline-query-' . uniqid();
        $services = new ConfiguredServices();
        $services->gatewayConnector = $this->connector;
        $property = new \ReflectionProperty(ServicesContainer::class, 'configurations');
        $property->setAccessible(true);
        $configurations = $property->getValue();
        $configurations[$name] = $services;
        $property->setValue(null, $configurations);
        $this->connector->nextResponse = $this->response(200, '{"_embedded":{"payments":[]}}', '');
        try {
            $page = WpAccessPaymentQueryService::byReference('ref')->execute($name);
            $this->assertSame([], $page->payments);
            $this->assertSame('/paymentQueries/payments', $this->connector->capturedEndpoint);
        } finally {
            ServicesContainer::removeConfiguration($name);
        }
    }

    public function testHttpErrorRetainsStatusAndActualProviderDetails(): void
    {
        $this->connector->nextResponse = $this->response(
            400,
            '{"errorName":"entityIsNotConfigured","message":"not configured"}',
            "WP-CorrelationId: example\r\n"
        );
        try {
            $this->connector->processBuilderRequest(WpAccessPaymentQueryService::archiveByReference('ref', 'entity'));
            $this->fail('Expected gateway exception.');
        } catch (GatewayException $exception) {
            $this->assertSame(400, $exception->httpStatusCode);
            $this->assertSame('entityIsNotConfigured', $exception->errorCode);
            $this->assertSame('not configured', $exception->responseMessage);
            $this->assertSame('example', $exception->responseHeaders['wp-correlationid']);
            $this->assertSame('application/vnd.worldpay.payment_pages-v1.hal+json', $this->connector->currentContentType());
        }
    }

    public function testMalformedHttpErrorKeepsHttpException(): void
    {
        $this->connector->nextResponse = $this->response(503, 'invalid', '');
        try {
            $this->connector->processBuilderRequest(WpAccessPaymentQueryService::byReference('ref'));
            $this->fail('Expected gateway exception.');
        } catch (GatewayException $exception) {
            $this->assertSame(503, $exception->httpStatusCode);
            $this->assertSame('invalid', $exception->rawResponse);
            $this->assertNotNull($exception->responseParsingError);
        }
    }

    public function testReferenceEncodingAndDetailMapping(): void
    {
        $this->connector->nextResponse = $this->response(200, '{"_embedded":{"payments":[]}}', '');
        $this->connector->processBuilderRequest(WpAccessPaymentQueryService::byReference('ref &/=?'));
        $this->assertSame('?transactionReference=ref%20%26%2F%3D%3F', $this->connector->capturedQuery);
        $this->connector->nextResponse = $this->response(
            200,
            '{"transactionReference":"ref","lastEvent":"refused","events":[{"eventName":"refused"}]}',
            ''
        );
        $detail = $this->connector->processBuilderRequest(WpAccessPaymentQueryService::byPaymentId('id'));
        $this->assertSame('/paymentQueries/payments/id', $this->connector->capturedEndpoint);
        $this->assertSame('refused', $detail->transactionStatus);
        $this->assertSame('refused', $detail->events[0]['eventName']);
    }

    public function testOtherHttpErrorsPreserveStatusWithoutInventingFields(): void
    {
        foreach ([401, 403, 404, 500, 503] as $status) {
            $this->connector->nextResponse = $this->response($status, '{}', '');
            try {
                $this->connector->processBuilderRequest(WpAccessPaymentQueryService::byPaymentId('id'));
                $this->fail('Expected gateway exception.');
            } catch (GatewayException $exception) {
                $this->assertSame($status, $exception->httpStatusCode);
                $this->assertNull($exception->errorCode);
                $this->assertSame([], $exception->responseHeaders);
            }

        }
    }

    public function testHppQueryHppDoesNotLeakOperationHeaders(): void
    {
        $hpp = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('merchant')
            ->withNarrativeLine1('shop')
            ->withTransactionReference('ref')
            ->withAmount(100)
            ->withCurrency('GBP')
            ->withCorrelationId('hpp-first');
        $this->connector->nextResponse = $this->response(200, '{"url":"https://example.test"}', '');
        $this->connector->processBuilderRequest($hpp);
        $this->assertSame('hpp-first', $this->connector->capturedHeaders['WP-CorrelationId']);
        $this->connector->nextResponse = $this->response(200, '{"_embedded":{"payments":[]}}', '');
        $this->connector->processBuilderRequest(WpAccessPaymentQueryService::byReference('ref'));
        $this->assertArrayNotHasKey('WP-CorrelationId', $this->connector->capturedHeaders);
        $hpp->withCorrelationId('hpp-second');
        $this->connector->nextResponse = $this->response(200, '{"url":"https://example.test"}', '');
        $this->connector->processBuilderRequest($hpp);
        $this->assertSame('hpp-second', $this->connector->capturedHeaders['WP-CorrelationId']);
        $this->assertSame(
            'application/vnd.worldpay.payment_pages-v1.hal+json',
            $this->connector->capturedContentType
        );
    }

    public function testUnsafeCurlOptionFailsBeforeTransport(): void
    {
        $connector = new WpAccessConnector($this->config);
        $connector->serviceUrl = 'https://try.access.worldpay.com';
        $connector->curlOptions = [CURLOPT_FOLLOWLOCATION => true];
        $this->expectException(GatewayException::class);
        $this->expectExceptionMessage('Unsupported cURL option');
        $connector->processBuilderRequest(WpAccessPaymentQueryService::byReference('ref'));
    }

    public function testTransportFailureAndRequestLoggingAreSafe(): void
    {
        $connector = new WpAccessConnector($this->config);
        $connector->serviceUrl = 'https://127.0.0.1:0';
        $connector->timeout = 1;
        $connector->curlOptions = [CURLOPT_TIMEOUT => 1];
        $logger = new QueryRecordingLogger();
        $connector->requestLogger = $logger;
        $oldProxy = getenv('no_proxy');
        putenv('no_proxy=127.0.0.1');
        try {
            $connector->processBuilderRequest(WpAccessPaymentQueryService::byReference('sensitive-reference'));
            $this->fail('Expected transport failure.');
        } catch (GatewayException $exception) {
            $this->assertNotNull($exception->curlErrorCode);
            $this->assertNotSame(0, $exception->curlErrorCode);
            $this->assertNotEmpty($exception->curlErrorMessage);
            $this->assertNull($exception->getPrevious());
        } finally {
            $oldProxy === false ? putenv('no_proxy') : putenv('no_proxy=' . $oldProxy);
        }
        $this->assertSame('/paymentQueries/[redacted]', $logger->endpoint);
        $this->assertSame([], $logger->headers);
        $this->assertNull($logger->data);
    }

    private function response(int $status, string $body, string $headers): GatewayResponse
    {
        $response = new GatewayResponse();
        $response->statusCode = $status;
        $response->rawResponse = $body;
        $response->header = $headers;
        return $response;
    }
}

class QueryTestConnector extends WpAccessConnector
{
    public GatewayResponse $nextResponse;
    public array $capturedHeaders = [];
    public array $capturedDynamicHeaders = [];
    public string $capturedContentType = '';
    public bool $capturedSecure = false;
    public string $capturedEndpoint = '';
    public string $capturedQuery = '';

    protected function sendRequest($verb, $endpoint, $data = null, ?array $queryStringParams = null)
    {
        $this->capturedHeaders = $this->headers;
        $this->capturedDynamicHeaders = $this->dynamicHeaders;
        $this->capturedContentType = $this->contentType;
        $this->capturedSecure = $this->secureWpQuery;
        $this->capturedEndpoint = $endpoint;
        $this->capturedQuery = $this->buildQueryString($queryStringParams);
        return $this->nextResponse;
    }

    public function currentContentType(): string
    {
        return $this->contentType;
    }
}

class QueryRecordingLogger implements IRequestLogger
{
    public string $endpoint = '';
    public array $headers = [];
    public mixed $data = null;

    public function requestSent(string $verb, string $endpoint, array $headers, $queryStringParams, $data): void
    {
        $this->endpoint = $endpoint;
        $this->headers = $headers;
        $this->data = $data;
    }

    public function responseReceived(GatewayResponse $response): void
    {
    }

    public function responseError(\Exception $e, mixed $headers = ''): void
    {
    }
}
