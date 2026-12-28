<?php

namespace GlobalPayments\Api\Tests\Unit\Gateways;

use GlobalPayments\Api\Builders\AccessHppCreateTransactionBuilder;
use GlobalPayments\Api\Builders\ManagementBuilder;
use GlobalPayments\Api\ConfiguredServices;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\GatewayException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\IRequestLogger;
use GlobalPayments\Api\Entities\Transaction;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTransaction;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTransactionSummary;
use GlobalPayments\Api\Gateways\GatewayResponse;
use GlobalPayments\Api\Gateways\GpApiConnector;
use GlobalPayments\Api\Gateways\WpAccessConnector;
use GlobalPayments\Api\ServiceConfigs\Gateways\GpApiConfig;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Services\WpAccessPaymentQueryService;
use GlobalPayments\Api\ServicesContainer;
use PHPUnit\Framework\TestCase;

class WpAccessRefundConnectorTest extends TestCase
{
    private WpAccessConfig $config;
    private RefundTestConnector $connector;

    protected function setUp(): void
    {
        $this->config = new WpAccessConfig();
        $this->config->username = 'synthetic-user';
        $this->config->password = 'synthetic-password';
        $this->config->environment = Environment::TEST;
        $this->connector = new RefundTestConnector($this->config);
        $this->connector->serviceUrl = 'https://try.access.worldpay.com';
    }

    private function payment(string $link = '/payments/settlements/refunds/full/synthetic'): WpAccessTransaction
    {
        $summary = new WpAccessTransactionSummary();
        $summary->links = [
            'cardPayments:refund' => ['href' => $link],
            'cardPayments:partialRefund' => ['href' => '/payments/settlements/refunds/partials/synthetic'],
            'cardPayments:settle' => ['href' => '/payments/settlements/full/synthetic'],
        ];
        return WpAccessTransaction::fromQuerySummary($summary);
    }

    private function response(int $status, string $body = '', string $headers = ''): GatewayResponse
    {
        $response = new GatewayResponse();
        $response->statusCode = $status;
        $response->rawResponse = $body;
        $response->header = $headers;
        return $response;
    }

    public function testNamedDispatchUsesV7AndRestoresState(): void
    {
        $this->connector->headers['WP-CorrelationId'] = 'old';
        $this->connector->dynamicHeaders['authorization'] = 'untrusted';
        $this->connector->dynamicHeaders['host'] = 'untrusted';
        $this->connector->dynamicHeaders['content-length'] = '999';
        $this->connector->nextResponse = $this->response(202, '', "WP-CorrelationId: result\r\n");
        $name = 'offline-refund-' . uniqid();
        $services = new ConfiguredServices();
        $services->gatewayConnector = $this->connector;
        $property = new \ReflectionProperty(ServicesContainer::class, 'configurations');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $configurations = $property->getValue();
        $configurations[$name] = $services;
        $property->setValue(null, $configurations);
        try {
            $result = $this->payment()->refund()->withReference('ref')->execute($name);
            $this->assertSame(202, $result->httpStatusCode);
            $this->assertSame('result', $result->responseHeaders['wp-correlationid']);
            $this->assertSame(1, $this->connector->requestCount);
            $this->assertSame('POST', $this->connector->capturedVerb);
            $this->assertSame('/payments/settlements/refunds/full/synthetic', $this->connector->capturedEndpoint);
            $this->assertSame(['reference' => 'ref'], json_decode($this->connector->capturedBody, true));
            $this->assertNull($this->connector->capturedQuery);
            $this->assertSame('Basic ' . base64_encode('synthetic-user:synthetic-password'),
                $this->connector->capturedHeaders['Authorization']);
            $this->assertSame('application/vnd.worldpay.payments-v7+json',
                $this->connector->capturedHeaders['Accept']);
            $this->assertSame('application/vnd.worldpay.payments-v7+json', $this->connector->capturedContentType);
            $this->assertTrue($this->connector->capturedSecure);
            $this->assertArrayNotHasKey('WP-CorrelationId', $this->connector->capturedHeaders);
            $this->assertArrayNotHasKey('authorization', $this->connector->capturedDynamicHeaders);
            $this->assertArrayNotHasKey('host', $this->connector->capturedDynamicHeaders);
            $this->assertArrayNotHasKey('content-length', $this->connector->capturedDynamicHeaders);
            $this->assertSame('old', $this->connector->headers['WP-CorrelationId']);
            $this->assertSame('untrusted', $this->connector->dynamicHeaders['authorization']);
            $this->assertSame('application/vnd.worldpay.payment_pages-v1.hal+json',
                $this->connector->currentContentType());
        } finally {
            ServicesContainer::removeConfiguration($name);
        }
    }

    public function testHppQueryCaptureAndRefundDoNotLeakRequestState(): void
    {
        $hpp = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('merchant')->withNarrativeLine1('shop')->withTransactionReference('ref')
            ->withAmount(100)->withCurrency('GBP')->withCorrelationId('hpp');
        $this->connector->nextResponse = $this->response(200, '{"url":"https://example.test"}');
        $this->connector->processBuilderRequest($hpp);
        $this->connector->nextResponse = $this->response(200, '{"_embedded":{"payments":[]}}');
        $this->connector->processBuilderRequest(WpAccessPaymentQueryService::byReference('ref'));
        $this->assertFalse($this->connector->capturedSecure);
        $this->connector->nextResponse = $this->response(202);
        $this->connector->processBuilderRequest($this->payment()->capture());
        $this->assertFalse($this->connector->capturedSecure);
        $this->connector->processBuilderRequest($this->payment()->partialRefund(12)
            ->withCurrency('GBP')->withReference('ref'));
        $this->assertTrue($this->connector->capturedSecure);
        $this->assertSame('/payments/settlements/refunds/partials/synthetic', $this->connector->capturedEndpoint);
        $this->assertSame(['reference' => 'ref', 'value' => ['amount' => 12, 'currency' => 'GBP']],
            json_decode($this->connector->capturedBody, true));
        $this->assertArrayNotHasKey('WP-CorrelationId', $this->connector->capturedHeaders);
        $this->connector->nextResponse = $this->response(200, '{"url":"https://example.test"}');
        $this->connector->processBuilderRequest($hpp);
        $this->assertFalse($this->connector->capturedSecure);
        $this->assertSame('hpp', $this->connector->capturedHeaders['WP-CorrelationId']);
    }

    public function testNon202StatusesAndErrorsRetainDetailsWithoutRetry(): void
    {
        $this->connector->headers['WP-CorrelationId'] = 'original';
        $this->connector->dynamicHeaders['authorization'] = 'original';
        foreach ([200, 302, 400, 401, 403, 404, 409, 415, 422, 500, 503] as $status) {
            $this->connector->requestCount = 0;
            $body = '{"errorName":"invalid","message":"bad request",' .
                '"validationErrors":[{"errorName":"fieldIsInvalid","jsonPath":"$.value"}]}';
            $this->connector->nextResponse = $this->response(
                $status, $body, "WP-CorrelationId: example\r\nSet-Cookie: private\r\n"
            );
            try {
                $this->connector->processBuilderRequest($this->payment()->refund());
                $this->fail('Expected gateway exception.');
            } catch (GatewayException $exception) {
                $this->assertSame($status, $exception->httpStatusCode);
                $this->assertSame($body, $exception->rawResponse);
                $this->assertSame('invalid', $exception->errorCode);
                $this->assertSame('bad request', $exception->responseMessage);
                $this->assertSame('fieldIsInvalid', $exception->validationErrors[0]['errorName']);
                $this->assertSame(['wp-correlationid' => 'example'], $exception->responseHeaders);
                $this->assertStringNotContainsString($body, $exception->getMessage());
                $this->assertSame(1, $this->connector->requestCount);
                $this->assertSame('original', $this->connector->headers['WP-CorrelationId']);
                $this->assertSame('original', $this->connector->dynamicHeaders['authorization']);
                $this->assertSame('application/vnd.worldpay.payment_pages-v1.hal+json',
                    $this->connector->currentContentType());
            }
        }
        $this->connector->nextResponse = $this->response(503, 'malformed');
        try {
            $this->connector->processBuilderRequest($this->payment()->refund());
            $this->fail('Expected gateway exception.');
        } catch (GatewayException $exception) {
            $this->assertSame('malformed', $exception->rawResponse);
            $this->assertNotNull($exception->responseParsingError);
        }
    }

    public function testUnsafeLinksAndIdempotencyHeadersNeverReachTransport(): void
    {
        try {
            $this->connector->processBuilderRequest($this->payment('https://evil.example/x')->refund());
            $this->fail('Expected link rejection.');
        } catch (ArgumentException $exception) {
            $this->assertSame(0, $this->connector->requestCount);
        }
        foreach (['headers', 'dynamicHeaders'] as $collection) {
            $this->connector->$collection['iDeMpOtEnCy-KeY'] = 'synthetic';
            try {
                $this->connector->processBuilderRequest($this->payment()->refund());
                $this->fail('Expected idempotency rejection.');
            } catch (UnsupportedTransactionException $exception) {
                $this->assertSame(0, $this->connector->requestCount);
                $this->assertSame('synthetic', $this->connector->{$collection}['iDeMpOtEnCy-KeY']);
            }
            unset($this->connector->{$collection}['iDeMpOtEnCy-KeY']);
        }
    }

    public function testUnsafeCurlOptionsFailBeforeTransport(): void
    {
        $connector = new WpAccessConnector($this->config);
        $connector->serviceUrl = 'https://try.access.worldpay.com';
        $connector->curlOptions = [CURLOPT_FOLLOWLOCATION => true];
        $this->expectException(GatewayException::class);
        $this->expectExceptionMessage('Unsupported cURL option');
        $connector->processBuilderRequest($this->payment()->refund());
    }

    public function testGenericGpRefundStillUsesManagementDispatchAndMajorUnits(): void
    {
        $connector = new RefundNonWpTestConnector(new GpApiConfig());
        $name = 'offline-generic-refund-' . uniqid();
        $services = new ConfiguredServices();
        $services->gatewayConnector = $connector;
        $property = new \ReflectionProperty(ServicesContainer::class, 'configurations');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $configurations = $property->getValue();
        $configurations[$name] = $services;
        $property->setValue(null, $configurations);
        try {
            $builder = Transaction::fromId('synthetic')->refund(1.25)->withCurrency('GBP');
            $this->assertInstanceOf(Transaction::class, $builder->execute($name));
            $this->assertSame($builder, $connector->capturedBuilder);
            $this->assertSame(1.25, $connector->capturedBuilder->amount);
        } finally {
            ServicesContainer::removeConfiguration($name);
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testTransportLogsAreRedactedWithoutSendingNetworkTraffic(): void
    {
        eval('namespace GlobalPayments\Api\Gateways;
            function curl_setopt($handle, $option, $value) {
                $GLOBALS["refund_options"][$option] = $value;
                return \curl_setopt($handle, $option, $value);
            }
            function curl_exec($handle) {
                return "HTTP/1.1 202 Accepted\r\nSet-Cookie: private\r\n\r\n{\"paymentId\":\"private-id\"}";
            }
            function curl_getinfo($handle, $option = null) {
                $header = "HTTP/1.1 202 Accepted\r\nSet-Cookie: private\r\n\r\n";
                return $option === CURLINFO_HEADER_SIZE ? strlen($header) : ["http_code" => 202];
            }');
        $connector = new WpAccessConnector($this->config);
        $connector->serviceUrl = 'https://try.access.worldpay.com';
        $logger = new RefundRecordingLogger();
        $connector->requestLogger = $logger;
        $result = $connector->processBuilderRequest(
            $this->payment()->partialRefund(1)->withCurrency('GBP')->withReference('private-reference')
        );
        $this->assertSame('private-id', $result->transactionId);
        $this->assertSame('/payments/settlements/refunds/[redacted]', $logger->endpoint);
        $this->assertSame([], $logger->headers);
        $this->assertNull($logger->data);
        $this->assertSame('', $logger->response->rawResponse);
        $this->assertSame('', $logger->response->header);

        $GLOBALS['refund_options'] = [];
        $connector->processBuilderRequest($this->payment()->refund());
        $options = $GLOBALS['refund_options'];
        $this->assertSame('', $options[CURLOPT_POSTFIELDS]);
        $this->assertContains('Content-Type: application/vnd.worldpay.payments-v7+json', $options[CURLOPT_HTTPHEADER]);
        $this->assertContains('Accept: application/vnd.worldpay.payments-v7+json', $options[CURLOPT_HTTPHEADER]);
        $this->assertContains('Authorization: Basic ' . base64_encode('synthetic-user:synthetic-password'),
            $options[CURLOPT_HTTPHEADER]);
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testTransportFailurePreservesDiagnosticsWithoutRetry(): void
    {
        eval('namespace GlobalPayments\Api\Gateways;
            function curl_exec($handle) { $GLOBALS["refund_attempts"]++; return false; }
            function curl_errno($handle) { return 28; }
            function curl_error($handle) { return "synthetic timeout"; }');
        $GLOBALS['refund_attempts'] = 0;
        $connector = new WpAccessConnector($this->config);
        $connector->serviceUrl = 'https://try.access.worldpay.com';
        try {
            $connector->processBuilderRequest($this->payment()->refund());
            $this->fail('Expected transport exception.');
        } catch (GatewayException $exception) {
            $this->assertSame(28, $exception->curlErrorCode);
            $this->assertSame('synthetic timeout', $exception->curlErrorMessage);
            $this->assertNull($exception->getPrevious());
            $this->assertSame(1, $GLOBALS['refund_attempts']);
        }
    }
}

class RefundNonWpTestConnector extends GpApiConnector
{
    public ?ManagementBuilder $capturedBuilder = null;

    public function manageTransaction(ManagementBuilder $builder)
    {
        $this->capturedBuilder = $builder;
        return new Transaction();
    }
}

class RefundTestConnector extends WpAccessConnector
{
    public GatewayResponse $nextResponse;
    public int $requestCount = 0;
    public array $capturedHeaders = [];
    public array $capturedDynamicHeaders = [];
    public string $capturedContentType = '';
    public bool $capturedSecure = false;
    public string $capturedVerb = '';
    public string $capturedEndpoint = '';
    public ?string $capturedBody = null;
    public ?array $capturedQuery = null;

    protected function sendRequest($verb, $endpoint, $data = null, ?array $queryStringParams = null)
    {
        $this->requestCount++;
        $this->capturedHeaders = $this->headers;
        $this->capturedDynamicHeaders = $this->dynamicHeaders;
        $this->capturedContentType = $this->contentType;
        $this->capturedSecure = $this->secureWpRefund;
        $this->capturedVerb = $verb;
        $this->capturedEndpoint = $endpoint;
        $this->capturedBody = $data;
        $this->capturedQuery = $queryStringParams;
        return $this->nextResponse;
    }

    public function currentContentType(): string
    {
        return $this->contentType;
    }
}

class RefundRecordingLogger implements IRequestLogger
{
    public string $endpoint = '';
    public array $headers = [];
    public mixed $data = null;
    public GatewayResponse $response;

    public function requestSent(string $verb, string $endpoint, array $headers, $queryStringParams, $data): void
    {
        $this->endpoint = $endpoint;
        $this->headers = $headers;
        $this->data = $data;
    }

    public function responseReceived(GatewayResponse $response): void
    {
        $this->response = $response;
    }

    public function responseError(\Exception $e, mixed $headers = ''): void
    {
    }
}
