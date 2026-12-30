<?php

namespace GlobalPayments\Api\Tests\Unit\Gateways;

use GlobalPayments\Api\Builders\AccessHppCreateTransactionBuilder;
use GlobalPayments\Api\Builders\BaseBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\RequestBuilderFactory;
use GlobalPayments\Api\ConfiguredServices;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Enums\GatewayProvider;
use GlobalPayments\Api\Entities\Exceptions\GatewayException;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTransaction;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTransactionSummary;
use GlobalPayments\Api\Entities\WpAccess\WpAccessUserAgent;
use GlobalPayments\Api\Gateways\GatewayResponse;
use GlobalPayments\Api\Gateways\WpAccessConnector;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Services\WpAccessPaymentQueryService;
use GlobalPayments\Api\Services\WpAccessTokenService;
use GlobalPayments\Api\ServicesContainer;
use GlobalPayments\Api\Utils\ReleaseVersionUtils;
use GlobalPayments\Api\Utils\WpAccessUserAgentFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * PLUG-3916: offline coverage of the WP Access User-Agent header across every
 * operation dispatched through WpAccessConnector::processBuilderRequest().
 * Transport is replaced by a recording double; no network call is made.
 */
class WpAccessUserAgentConnectorTest extends TestCase
{
    private const TOKEN = '{"tokenId":"9876543210123456789","_links":{"tokens:token":' .
        '{"href":"https://try.access.worldpay.com/tokens/synthetic"}}}';

    /** @var string[] */
    private array $registered = [];

    protected function tearDown(): void
    {
        foreach ($this->registered as $name) {
            ServicesContainer::removeConfiguration($name);
        }
        $this->registered = [];
    }

    private static function config(int|string $environment = Environment::TEST): WpAccessConfig
    {
        $config = new WpAccessConfig();
        $config->username = 'synthetic-user';
        $config->password = 'synthetic-password';
        $config->environment = $environment;
        return $config;
    }

    private static function runtimeVersion(): string
    {
        return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
    }

    private static function expected(WpAccessConfig $config): string
    {
        return WpAccessUserAgentFormatter::format(
            $config->userAgent,
            (string) $config->environment,
            self::runtimeVersion(),
            ReleaseVersionUtils::getReleaseVersion()
        );
    }

    private function connector(WpAccessConfig $config): UserAgentRecordingConnector
    {
        $connector = new UserAgentRecordingConnector($config);
        $connector->serviceUrl = 'https://try.access.worldpay.com';
        return $connector;
    }

    private function register(WpAccessConnector $connector): string
    {
        $name = 'offline-user-agent-' . uniqid('', true);
        $services = new ConfiguredServices();
        $services->gatewayConnector = $connector;
        $property = new ReflectionProperty(ServicesContainer::class, 'configurations');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $configurations = $property->getValue();
        $configurations[$name] = $services;
        $property->setValue(null, $configurations);
        $this->registered[] = $name;
        return $name;
    }

    private static function response(int $status, string $body = ''): GatewayResponse
    {
        $response = new GatewayResponse();
        $response->statusCode = $status;
        $response->rawResponse = $body;
        $response->header = '';
        return $response;
    }

    private static function hpp(): AccessHppCreateTransactionBuilder
    {
        return (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('merchant')
            ->withNarrativeLine1('shop')
            ->withTransactionReference('ref')
            ->withAmount(100)
            ->withCurrency('GBP')
            ->withCorrelationId('correlation');
    }

    private static function payment(): WpAccessTransaction
    {
        $summary = new WpAccessTransactionSummary();
        $summary->links = [
            'cardPayments:settle' => ['href' => '/payments/settlements/full/synthetic'],
            'cardPayments:partialSettle' => ['href' => '/payments/settlements/partials/synthetic'],
            'cardPayments:refund' => ['href' => '/payments/settlements/refunds/full/synthetic'],
            'cardPayments:partialRefund' => ['href' => '/payments/settlements/refunds/partials/synthetic'],
            'cardPayments:cancel' => ['href' => '/payments/authorizations/cancellations/synthetic'],
        ];
        return WpAccessTransaction::fromQuerySummary($summary);
    }

    /**
     * @return array{0: BaseBuilder, 1: GatewayResponse}
     */
    private static function operation(string $operation): array
    {
        $payments = '{"_embedded":{"payments":[]}}';
        switch ($operation) {
            case 'hpp':
                return [self::hpp(), self::response(200, '{"url":"https://example.test"}')];
            case 'query-reference':
                return [WpAccessPaymentQueryService::byReference('ref'), self::response(200, $payments)];
            case 'query-payment-id':
                return [WpAccessPaymentQueryService::byPaymentId('id'), self::response(200, '{}')];
            case 'query-archive':
                return [
                    WpAccessPaymentQueryService::archiveByReference('ref', 'entity'),
                    self::response(200, $payments),
                ];
            case 'query-next':
                return [
                    WpAccessPaymentQueryService::nextPage('/paymentQueries/payments?cursor=abc'),
                    self::response(200, $payments),
                ];
            case 'capture-full':
                return [self::payment()->capture(), self::response(202)];
            case 'capture-partial':
                return [
                    self::payment()->partialCapture(12)->withCurrency('GBP')->withReference('ref'),
                    self::response(202),
                ];
            case 'refund-full':
                return [self::payment()->refund()->withReference('ref'), self::response(202)];
            case 'refund-partial':
                return [
                    self::payment()->partialRefund(12)->withCurrency('GBP')->withReference('ref'),
                    self::response(202),
                ];
            case 'cancel':
                return [self::payment()->void()->withReference('ref'), self::response(202)];
            case 'token-list':
                return [
                    WpAccessTokenService::listByNamespace('a/b'),
                    self::response(200, '{"_embedded":{"tokens":[]}}'),
                ];
            case 'token-retrieve':
                return [WpAccessTokenService::retrieveByLinkData('synthetic'), self::response(200, self::TOKEN)];
            case 'token-delete':
                return [WpAccessTokenService::deleteByLinkData('synthetic'), self::response(204)];
        }
        throw new RuntimeException('Unknown operation.');
    }

    public static function operationProvider(): array
    {
        $operations = [
            'hpp', 'query-reference', 'query-payment-id', 'query-archive', 'query-next',
            'capture-full', 'capture-partial', 'refund-full', 'refund-partial', 'cancel',
            'token-list', 'token-retrieve', 'token-delete',
        ];
        $cases = [];
        foreach ($operations as $operation) {
            $cases[$operation] = [$operation];
        }
        return $cases;
    }

    /**
     * Runs the operation through the public execute() path. Mapping failures
     * after transport (e.g. a synthetic detail body) do not affect the header
     * assertions, which only need the recorded request.
     */
    private function dispatch(UserAgentRecordingConnector $connector, string $name, string $operation): void
    {
        [$builder, $response] = self::operation($operation);
        $connector->nextResponse = $response;
        try {
            $builder->execute($name);
        } catch (Throwable $exception) {
            if ($connector->requestCount === 0) {
                throw $exception;
            }
        }
    }

    /**
     * @return string[] all user-agent values in the final merged header set
     */
    private static function userAgents(UserAgentRecordingConnector $connector): array
    {
        $values = [];
        foreach ($connector->sentHeaders() as $name => $value) {
            if (strtolower((string) $name) === 'user-agent') {
                $values[] = $value;
            }
        }
        return $values;
    }

    /**
     * @dataProvider operationProvider
     */
    #[DataProvider('operationProvider')]
    public function testEveryOperationSendsExactlyOneConfiguredUserAgent(string $operation): void
    {
        $config = self::config();
        $config->userAgent = new WpAccessUserAgent();
        $config->userAgent->platformName = 'example-platform';
        $config->userAgent->platformVersion = '1.0';
        $config->userAgent->storeUrl = 'https://shop.example.test/checkout';
        $config->userAgent->pluginName = 'example-plugin';
        $config->userAgent->pluginVersion = '2.0';
        $connector = $this->connector($config);
        $connector->dynamicHeaders['user-agent'] = 'dynamic/1.0';
        $name = $this->register($connector);

        $this->dispatch($connector, $name, $operation);

        $this->assertSame(1, $connector->requestCount);
        $this->assertSame([self::expected($config)], self::userAgents($connector));
        $this->assertSame(['user-agent' => 'dynamic/1.0'], $connector->dynamicHeaders);
    }

    public function testOperationProviderCoversEveryRegisteredWpAccessRequestBuilder(): void
    {
        $property = new ReflectionProperty(RequestBuilderFactory::class, 'processes');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $registered = $property->getValue()[GatewayProvider::WP_ACCESS];
        $covered = [];
        foreach (array_keys(self::operationProvider()) as $operation) {
            [$builder] = self::operation($operation);
            $requestBuilder = (new RequestBuilderFactory())->getRequestBuilder($builder, GatewayProvider::WP_ACCESS);
            $this->assertNotNull($requestBuilder, $operation);
            $covered[get_class($requestBuilder)] = true;
        }
        $registeredClasses = array_map(function ($requestBuilder) {
            return is_object($requestBuilder) ? get_class($requestBuilder) : (string) $requestBuilder;
        }, $registered);
        sort($registeredClasses);
        $coveredClasses = array_keys($covered);
        sort($coveredClasses);

        $this->assertSame($registeredClasses, $coveredClasses);
    }

    public function testCaseInsensitiveUserAgentHeadersAreStrippedAndRestored(): void
    {
        $config = self::config();
        $connector = $this->connector($config);
        $connector->dynamicHeaders = [
            'User-Agent' => 'dynamic-a',
            'user-agent' => 'dynamic-b',
            'USER-AGENT' => 'dynamic-c',
            'X-Other' => 'kept',
        ];
        $connector->headers['uSeR-aGeNt'] = 'stale';
        $headersBefore = $connector->headers;
        $dynamicBefore = $connector->dynamicHeaders;
        $name = $this->register($connector);

        foreach (['hpp', 'query-reference', 'token-list', 'capture-full'] as $operation) {
            $this->dispatch($connector, $name, $operation);
            $this->assertSame([self::expected($config)], self::userAgents($connector), $operation);
            $this->assertSame(['X-Other' => 'kept'], $connector->capturedDynamicHeaders, $operation);
            $this->assertSame($headersBefore, $connector->headers, $operation);
            $this->assertSame($dynamicBefore, $connector->dynamicHeaders, $operation);
            $connector->requestCount = 0;
        }
    }

    public function testHppOverrideAppliesToOneRequestAndThenReverts(): void
    {
        $config = self::config();
        $connector = $this->connector($config);
        $connector->dynamicHeaders['user-agent'] = 'dynamic/1.0';
        $name = $this->register($connector);

        $connector->nextResponse = self::response(200, '{"url":"https://example.test"}');
        self::hpp()->withUserAgent('custom-client/9.9 (override)')->execute($name);
        $this->assertSame(['custom-client/9.9 (override)'], self::userAgents($connector));

        foreach (['hpp', 'query-reference', 'token-list'] as $operation) {
            $connector->requestCount = 0;
            $this->dispatch($connector, $name, $operation);
            $this->assertSame([self::expected($config)], self::userAgents($connector), $operation);
        }
    }

    public function testHppOverrideRevertsAfterErrorResponseAndException(): void
    {
        $config = self::config();
        $connector = $this->connector($config);
        $name = $this->register($connector);

        $connector->nextResponse = self::response(500, '{"errorName":"internalErrorOccurred"}');
        try {
            self::hpp()->withUserAgent('override-error/1.0')->execute($name);
            $this->fail('Expected GatewayException.');
        } catch (GatewayException $exception) {
            $this->assertSame(['override-error/1.0'], self::userAgents($connector));
        }
        $this->assertSame(self::expected($config), $connector->headers['User-Agent']);

        $connector->throwOnSend = new RuntimeException('synthetic transport failure');
        try {
            self::hpp()->withUserAgent('override-exception/1.0')->execute($name);
            $this->fail('Expected RuntimeException.');
        } catch (RuntimeException $exception) {
            $this->assertSame(['override-exception/1.0'], self::userAgents($connector));
        }
        $connector->throwOnSend = null;
        $this->assertSame(self::expected($config), $connector->headers['User-Agent']);

        $connector->requestCount = 0;
        $this->dispatch($connector, $name, 'hpp');
        $this->assertSame([self::expected($config)], self::userAgents($connector));
    }

    public function testConnectorsForDifferentStoresStayIsolated(): void
    {
        $configA = self::config(Environment::TEST);
        $configA->userAgent = new WpAccessUserAgent();
        $configA->userAgent->storeUrl = 'https://store-a.example.test';
        $configA->userAgent->pluginName = 'plugin-a';
        $configA->userAgent->pluginVersion = '1.0';
        $configB = self::config(Environment::PRODUCTION);
        $configB->userAgent = new WpAccessUserAgent();
        $configB->userAgent->storeUrl = 'https://store-b.example.test';
        $configB->userAgent->pluginName = 'plugin-b';
        $configB->userAgent->pluginVersion = '2.0';
        $connectorA = $this->connector($configA);
        $connectorB = $this->connector($configB);
        $nameA = $this->register($connectorA);
        $nameB = $this->register($connectorB);

        $this->assertNotSame(self::expected($configA), self::expected($configB));
        foreach (['hpp', 'query-reference', 'token-list'] as $operation) {
            $sequence = [
                [$connectorA, $nameA, $configA],
                [$connectorB, $nameB, $configB],
                [$connectorA, $nameA, $configA],
            ];
            foreach ($sequence as [$connector, $name, $config]) {
                $connector->requestCount = 0;
                $this->dispatch($connector, $name, $operation);
                $this->assertSame([self::expected($config)], self::userAgents($connector), $operation);
            }
        }
        $this->assertStringContainsString('store-a.example.test', self::expected($configA));
        $this->assertStringContainsString(' Try ', self::expected($configA));
        $this->assertStringContainsString('store-b.example.test', self::expected($configB));
        $this->assertStringContainsString(' Live ', self::expected($configB));
    }

    public function testConfigurationChangesAfterConstructionDoNotChangeTheHeader(): void
    {
        $shared = new WpAccessUserAgent();
        $shared->pluginName = 'shared-plugin';
        $shared->pluginVersion = '1.0';
        $configA = self::config();
        $configA->userAgent = $shared;
        $configB = self::config();
        $configB->userAgent = $shared;
        $connectorA = $this->connector($configA);
        $expectedA = self::expected($configA);

        $shared->pluginName = 'changed-plugin';
        $configA->environment = Environment::PRODUCTION;
        $connectorB = $this->connector($configB);
        $expectedB = self::expected($configB);
        $nameA = $this->register($connectorA);
        $nameB = $this->register($connectorB);

        $this->dispatch($connectorA, $nameA, 'hpp');
        $this->dispatch($connectorB, $nameB, 'hpp');

        $this->assertSame([$expectedA], self::userAgents($connectorA));
        $this->assertSame([$expectedB], self::userAgents($connectorB));
        $this->assertStringContainsString('shared-plugin/1.0', $expectedA);
        $this->assertStringContainsString('changed-plugin/1.0', $expectedB);
    }

    public function testSdkTestingModeSendsEmptySdkVersion(): void
    {
        $original = getenv('SDK_TESTING');
        putenv('SDK_TESTING=true');
        try {
            $connector = $this->connector(self::config());
            $name = $this->register($connector);
            $this->dispatch($connector, $name, 'hpp');

            $userAgents = self::userAgents($connector);
            $this->assertCount(1, $userAgents);
            $this->assertStringEndsWith(' Try (php;version=)', $userAgents[0]);
        } finally {
            putenv($original === false ? 'SDK_TESTING' : 'SDK_TESTING=' . $original);
        }
    }
}

class UserAgentRecordingConnector extends WpAccessConnector
{
    public ?GatewayResponse $nextResponse = null;
    public ?Throwable $throwOnSend = null;
    public int $requestCount = 0;
    public array $capturedHeaders = [];
    public array $capturedDynamicHeaders = [];

    protected function sendRequest($verb, $endpoint, $data = null, ?array $queryStringParams = null)
    {
        $this->requestCount++;
        $this->capturedHeaders = $this->headers;
        $this->capturedDynamicHeaders = $this->dynamicHeaders;
        if ($this->throwOnSend !== null) {
            throw $this->throwOnSend;
        }
        return $this->nextResponse;
    }

    /**
     * Final header set as Gateway::prepareHeaders() merges it before transport.
     */
    public function sentHeaders(): array
    {
        return array_merge($this->capturedDynamicHeaders, $this->capturedHeaders);
    }
}
