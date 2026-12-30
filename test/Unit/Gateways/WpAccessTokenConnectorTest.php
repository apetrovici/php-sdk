<?php

namespace GlobalPayments\Api\Tests\Unit\Gateways;

use GlobalPayments\Api\ConfiguredServices;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\ConfigurationException;
use GlobalPayments\Api\Entities\Exceptions\GatewayException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\IRequestLogger;
use GlobalPayments\Api\Entities\WpAccess\WpAccessToken;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTokenDeleteResult;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTokenList;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTransaction;
use GlobalPayments\Api\Gateways\GatewayResponse;
use GlobalPayments\Api\Gateways\WpAccessConnector;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Services\WpAccessPaymentQueryService;
use GlobalPayments\Api\Services\WpAccessTokenService;
use GlobalPayments\Api\ServicesContainer;
use PHPUnit\Framework\TestCase;

class WpAccessTokenConnectorTest extends TestCase
{
    private const MEDIA = 'application/vnd.worldpay.tokens-v3.hal+json';
    private const TOKEN = '{"tokenId":"9876543210123456789","_links":{"tokens:token":' .
        '{"href":"https://try.access.worldpay.com/tokens/synthetic"}}}';

    private WpAccessConfig $config;
    private TokenTestConnector $connector;

    protected function setUp(): void
    {
        $this->config = new WpAccessConfig();
        $this->config->username = 'synthetic-user';
        $this->config->password = 'synthetic-password';
        $this->config->environment = Environment::TEST;
        $this->connector = new TokenTestConnector($this->config);
        $this->connector->serviceUrl = 'https://try.access.worldpay.com';
    }

    private function response(int $status, string $body = '', string $headers = ''): GatewayResponse
    {
        $response = new GatewayResponse();
        $response->statusCode = $status;
        $response->rawResponse = $body;
        $response->header = $headers;
        return $response;
    }

    private function registerConnector($connector, string $name): void
    {
        $services = new ConfiguredServices();
        $services->gatewayConnector = $connector;
        $property = new \ReflectionProperty(ServicesContainer::class, 'configurations');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $configurations = $property->getValue();
        $configurations[$name] = $services;
        $property->setValue(null, $configurations);
    }

    public function testNamedListDispatchUsesTokensV3AndRestoresState(): void
    {
        $this->connector->headers['WP-CorrelationId'] = 'old';
        $this->connector->headers['X-Custom'] = 'kept';
        $this->connector->dynamicHeaders['authorization'] = 'untrusted';
        $this->connector->dynamicHeaders['Accept'] = 'untrusted';
        $this->connector->dynamicHeaders['transfer-encoding'] = 'chunked';
        $this->connector->nextResponse = $this->response(
            200,
            '{"_embedded":{"tokens":[]}}',
            "WP-CorrelationId: result\r\nSet-Cookie: private\r\n"
        );
        $name = 'offline-token-' . uniqid();
        $this->registerConnector($this->connector, $name);
        try {
            $result = WpAccessTokenService::listByNamespace('a/b')->execute($name);
            $this->assertInstanceOf(WpAccessTokenList::class, $result);
            $this->assertSame([], $result->tokens);
            $this->assertSame(['wp-correlationid' => 'result'], $result->responseHeaders);
            $this->assertSame(1, $this->connector->requestCount);
            $this->assertSame('GET', $this->connector->capturedVerb);
            $this->assertSame('/tokens', $this->connector->capturedEndpoint);
            $this->assertSame(['namespace' => 'a/b'], $this->connector->capturedQuery);
            $this->assertNull($this->connector->capturedBody);
            $this->assertSame('Basic ' . base64_encode('synthetic-user:synthetic-password'),
                $this->connector->capturedHeaders['Authorization']);
            $this->assertSame(self::MEDIA, $this->connector->capturedHeaders['Accept']);
            $this->assertSame(self::MEDIA, $this->connector->capturedContentType);
            $this->assertTrue($this->connector->capturedSecure);
            $this->assertSame('kept', $this->connector->capturedHeaders['X-Custom']);
            $this->assertArrayNotHasKey('WP-CorrelationId', $this->connector->capturedHeaders);
            $this->assertArrayNotHasKey('authorization', $this->connector->capturedDynamicHeaders);
            $this->assertArrayNotHasKey('Accept', $this->connector->capturedDynamicHeaders);
            $this->assertArrayNotHasKey('transfer-encoding', $this->connector->capturedDynamicHeaders);
            $this->assertSame('old', $this->connector->headers['WP-CorrelationId']);
            $this->assertSame('untrusted', $this->connector->dynamicHeaders['authorization']);
            $this->assertSame('application/vnd.worldpay.payment_pages-v1.hal+json',
                $this->connector->currentContentType());
            $this->assertFalse($this->connector->currentSecure());
        } finally {
            ServicesContainer::removeConfiguration($name);
        }
    }

    public function testRetrieveAndDeleteMakeOneCallEach(): void
    {
        $cases = [
            ['GET', WpAccessTokenService::retrieve('https://try.access.worldpay.com/tokens/synthetic'), 200],
            ['GET', WpAccessTokenService::retrieveByLinkData('synthetic'), 200],
            ['DELETE', WpAccessTokenService::delete('/tokens/synthetic'), 204],
            ['DELETE', WpAccessTokenService::deleteByLinkData('synthetic'), 204],
        ];
        foreach ($cases as [$verb, $builder, $status]) {
            $this->connector->requestCount = 0;
            $this->connector->nextResponse = $this->response(
                $status,
                $status === 200 ? self::TOKEN : '',
                "Date: synthetic\r\nSet-Cookie: private\r\n"
            );
            $result = $this->connector->processBuilderRequest($builder);
            $this->assertSame(1, $this->connector->requestCount);
            $this->assertSame($verb, $this->connector->capturedVerb);
            $this->assertSame('/tokens/synthetic', $this->connector->capturedEndpoint);
            $this->assertNull($this->connector->capturedQuery);
            $this->assertNull($this->connector->capturedBody);
            $this->assertTrue($this->connector->capturedSecure);
            if ($status === 204) {
                $this->assertInstanceOf(WpAccessTokenDeleteResult::class, $result);
                $this->assertSame(204, $result->httpStatusCode);
                $this->assertSame(['date' => 'synthetic'], $result->responseHeaders);
            } else {
                $this->assertInstanceOf(WpAccessToken::class, $result);
                $this->assertSame('9876543210123456789', $result->tokenId);
                $this->assertSame(['date' => 'synthetic'], $result->responseHeaders);
            }
        }
    }

    public function testOtherOperationsDoNotInheritTokenState(): void
    {
        $this->connector->nextResponse = $this->response(200, '{"_embedded":{"tokens":[]}}');
        $this->connector->processBuilderRequest(WpAccessTokenService::listByNamespace('ns'));
        $this->assertTrue($this->connector->capturedSecure);
        $this->connector->nextResponse = $this->response(200, '{"_embedded":{"payments":[]}}');
        $this->connector->processBuilderRequest(WpAccessPaymentQueryService::byReference('ref'));
        $this->assertFalse($this->connector->capturedSecure);
        $this->assertTrue($this->connector->capturedQuerySecure);
        $payment = new WpAccessTransaction();
        $payment->links = ['cardPayments:cancel' => ['href' => '/payments/authorizations/cancellations/synthetic']];
        $this->connector->nextResponse = $this->response(202);
        $this->connector->processBuilderRequest($payment->void());
        $this->assertFalse($this->connector->capturedSecure);
        $this->assertSame('application/vnd.worldpay.payments-v7+json', $this->connector->capturedContentType);
    }

    public function testErrorStatusesExposeAllowListedDiagnosticsWithoutBodyOrRetry(): void
    {
        $body = '{"errorName":"tokenNotFound","message":"not found https://try.access.worldpay.com/tokens/secret",' .
            '"validationErrors":[{"errorName":"fieldIsInvalid","jsonPath":"$.namespace"}]}';
        $cases = [
            [WpAccessTokenService::listByNamespace('ns'), [204, 400, 401, 403, 404, 429, 500], 'list'],
            [WpAccessTokenService::retrieveByLinkData('secret'), [201, 204, 401, 404, 500], 'retrieve'],
            [WpAccessTokenService::deleteByLinkData('secret'), [200, 202, 400, 403, 404, 503], 'delete'],
        ];
        foreach ($cases as [$builder, $statuses, $operation]) {
            foreach ($statuses as $status) {
                $this->connector->requestCount = 0;
                $this->connector->nextResponse = $this->response(
                    $status,
                    $body,
                    "WP-CorrelationId: example\r\nRetry-After: 1\r\nSet-Cookie: private\r\n"
                );
                try {
                    $this->connector->processBuilderRequest($builder);
                    $this->fail('Expected gateway exception for ' . $status);
                } catch (GatewayException $exception) {
                    $this->assertSame(
                        'WP Access token ' . $operation . ' failed with HTTP status ' . $status,
                        $exception->getMessage()
                    );
                    $this->assertSame($status, $exception->httpStatusCode);
                    $this->assertNull($exception->rawResponse);
                    $this->assertSame('tokenNotFound', $exception->errorCode);
                    $this->assertStringStartsWith('not found', $exception->responseMessage);
                    $this->assertSame('fieldIsInvalid', $exception->validationErrors[0]['errorName']);
                    $this->assertSame(['wp-correlationid' => 'example', 'retry-after' => '1'],
                        $exception->responseHeaders);
                    $this->assertSame(1, $this->connector->requestCount);
                    $this->assertFalse($this->connector->currentSecure());
                }
            }
        }
        $this->connector->nextResponse = $this->response(502, '<html>bad gateway</html>');
        try {
            $this->connector->processBuilderRequest(WpAccessTokenService::listByNamespace('ns'));
            $this->fail('Expected gateway exception.');
        } catch (GatewayException $exception) {
            $this->assertSame(502, $exception->httpStatusCode);
            $this->assertNull($exception->rawResponse);
            $this->assertNotNull($exception->responseParsingError);
        }
    }

    public function testUnsafeReferencesAndIdempotencyHeadersNeverReachTransport(): void
    {
        foreach ([
            WpAccessTokenService::retrieve('https://evil.example/tokens/secret'),
            WpAccessTokenService::delete('/tokens/a/b'),
            WpAccessTokenService::deleteByLinkData('a%2Fb'),
        ] as $builder) {
            try {
                $this->connector->processBuilderRequest($builder);
                $this->fail('Expected link rejection.');
            } catch (ArgumentException $exception) {
                $this->assertSame(0, $this->connector->requestCount);
            }
        }
        $this->connector->serviceUrl = 'https://proxy.example';
        try {
            $this->connector->processBuilderRequest(WpAccessTokenService::retrieve('/tokens/synthetic'));
            $this->fail('Expected origin rejection.');
        } catch (ArgumentException $exception) {
            $this->assertSame(0, $this->connector->requestCount);
        }
        $this->connector->serviceUrl = 'https://try.access.worldpay.com';
        foreach (['headers', 'dynamicHeaders'] as $collection) {
            $this->connector->{$collection}['iDeMpOtEnCy-KeY'] = 'synthetic';
            try {
                $this->connector->processBuilderRequest(WpAccessTokenService::listByNamespace('ns'));
                $this->fail('Expected idempotency rejection.');
            } catch (UnsupportedTransactionException $exception) {
                $this->assertSame(0, $this->connector->requestCount);
            }
            unset($this->connector->{$collection}['iDeMpOtEnCy-KeY']);
        }
        $connector = new WpAccessConnector($this->config);
        $connector->serviceUrl = 'https://try.access.worldpay.com';
        $connector->curlOptions = [CURLOPT_FOLLOWLOCATION => true];
        $this->expectException(GatewayException::class);
        $this->expectExceptionMessage('Unsupported cURL option for secure WP Access tokens.');
        $connector->processBuilderRequest(WpAccessTokenService::deleteByLinkData('synthetic'));
    }

    public function testMissingCredentialsOrEnvironmentFailConfiguration(): void
    {
        $missingCredentials = new WpAccessConfig();
        $missingCredentials->environment = Environment::TEST;
        $missingEnvironment = new WpAccessConfig();
        $missingEnvironment->username = 'synthetic-user';
        $missingEnvironment->password = 'synthetic-password';
        $missingEnvironment->environment = null;
        foreach ([$missingCredentials, $missingEnvironment] as $config) {
            try {
                ServicesContainer::configureService($config, 'offline-token-config-' . uniqid());
                $this->fail('Expected configuration exception.');
            } catch (ConfigurationException $exception) {
                $this->assertStringContainsString('WP Access', $exception->getMessage());
            }
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testTransportRedactsLogsAndDisablesRedirectsWithoutNetworkTraffic(): void
    {
        eval('namespace GlobalPayments\Api\Gateways;
            function curl_setopt($handle, $option, $value) {
                $GLOBALS["token_options"][$option] = $value;
                return \curl_setopt($handle, $option, $value);
            }
            function curl_init($url = null) {
                $GLOBALS["token_url"] = $url;
                return \curl_init();
            }
            function curl_exec($handle) {
                return "HTTP/1.1 200 OK\r\nSet-Cookie: private\r\n\r\n{\"_embedded\":{\"tokens\":[]}}";
            }
            function curl_getinfo($handle, $option = null) {
                $header = "HTTP/1.1 200 OK\r\nSet-Cookie: private\r\n\r\n";
                return $option === CURLINFO_HEADER_SIZE ? strlen($header) : ["http_code" => 200];
            }');
        $connector = new WpAccessConnector($this->config);
        $connector->serviceUrl = 'https://try.access.worldpay.com';
        $logger = new TokenRecordingLogger();
        $connector->requestLogger = $logger;
        $GLOBALS['token_options'] = [];
        $connector->processBuilderRequest(WpAccessTokenService::listByNamespace('private-namespace'));
        $this->assertSame('https://try.access.worldpay.com/tokens?namespace=private-namespace', $GLOBALS['token_url']);
        $this->assertSame('/tokens/[redacted]', $logger->endpoint);
        $this->assertSame([], $logger->headers);
        $this->assertNull($logger->query);
        $this->assertNull($logger->data);
        $this->assertSame('', $logger->response->rawResponse);
        $this->assertSame('', $logger->response->header);
        $options = $GLOBALS['token_options'];
        $this->assertSame('GET', $options[CURLOPT_CUSTOMREQUEST]);
        $this->assertContains('Accept: ' . self::MEDIA, $options[CURLOPT_HTTPHEADER]);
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
            function curl_exec($handle) { $GLOBALS["token_attempts"]++; return false; }
            function curl_errno($handle) { return 28; }
            function curl_error($handle) { return "synthetic timeout"; }');
        $GLOBALS['token_attempts'] = 0;
        $connector = new WpAccessConnector($this->config);
        $connector->serviceUrl = 'https://try.access.worldpay.com';
        try {
            $connector->processBuilderRequest(WpAccessTokenService::deleteByLinkData('synthetic'));
            $this->fail('Expected transport exception.');
        } catch (GatewayException $exception) {
            $this->assertSame('Error occurred while communicating with WP Access.', $exception->getMessage());
            $this->assertSame(28, $exception->curlErrorCode);
            $this->assertSame('synthetic timeout', $exception->curlErrorMessage);
            $this->assertNull($exception->getPrevious());
            $this->assertSame(1, $GLOBALS['token_attempts']);
        }
    }
}

class TokenTestConnector extends WpAccessConnector
{
    public GatewayResponse $nextResponse;
    public int $requestCount = 0;
    public array $capturedHeaders = [];
    public array $capturedDynamicHeaders = [];
    public string $capturedContentType = '';
    public bool $capturedSecure = false;
    public bool $capturedQuerySecure = false;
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
        $this->capturedSecure = $this->secureWpToken;
        $this->capturedQuerySecure = $this->secureWpQuery;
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

    public function currentSecure(): bool
    {
        return $this->secureWpToken;
    }
}

class TokenRecordingLogger implements IRequestLogger
{
    public string $endpoint = '';
    public array $headers = [];
    public mixed $query = 'unset';
    public mixed $data = 'unset';
    public GatewayResponse $response;

    public function requestSent(string $verb, string $endpoint, array $headers, $queryStringParams, $data): void
    {
        $this->endpoint = $endpoint;
        $this->headers = $headers;
        $this->query = $queryStringParams;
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
