<?php

namespace GlobalPayments\Api\Tests\Unit\Gateways;

use GlobalPayments\Api\Builders\AccessHppCreateTransactionBuilder;
use GlobalPayments\Api\Builders\AuthorizationBuilder;
use GlobalPayments\Api\Builders\ManagementBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\RequestBuilderFactory;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\AccessHppCreateTransactionRequestBuilder;
use GlobalPayments\Api\Builders\TransactionReportBuilder;
use GlobalPayments\Api\Entities\WpAccessRequest;
use GlobalPayments\Api\Entities\Enums\GatewayProvider;
use GlobalPayments\Api\Entities\Enums\PaymentMethodType;
use GlobalPayments\Api\Entities\Enums\ReportType;
use GlobalPayments\Api\Entities\Enums\TransactionType;
use GlobalPayments\Api\Entities\Exceptions\BuilderException;
use GlobalPayments\Api\Entities\Exceptions\GatewayException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Gateways\IAccessCapabilities;
use GlobalPayments\Api\Gateways\IAccessRequestGateway;
use GlobalPayments\Api\Gateways\IPaymentGateway;
use GlobalPayments\Api\Gateways\WpAccessConnector;
use GlobalPayments\Api\Gateways\GatewayResponse;
use GlobalPayments\Api\Gateways\RestGateway;
use GlobalPayments\Api\ConfiguredServices;
use GlobalPayments\Api\ServicesContainer;
use GlobalPayments\Api\PaymentMethods\TransactionReference;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\ReleaseVersionUtils;
use GlobalPayments\Api\Utils\WpAccessUserAgentFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Tests for WpAccessConnector. Covers the still-unsupported `IPaymentGateway`
 * surface (carried over from the approved shell) plus the new
 * `processBuilderRequest()` HPP create-transaction dispatch.
 *
 * No network call is made; transport is replaced by a controlled test double.
 */
class WpAccessConnectorTest extends TestCase
{
    private WpAccessConnector $connector;
    private WpAccessConfig $config;

    protected function setUp(): void
    {
        $this->config = new WpAccessConfig();
        $this->config->username = 'synthetic-user';
        $this->config->password = 'synthetic-pass';

        $this->connector = new WpAccessConnector($this->config);
    }

    public function testImplementsRequiredInterfaces(): void
    {
        $this->assertInstanceOf(IPaymentGateway::class, $this->connector);
        $this->assertInstanceOf(IAccessCapabilities::class, $this->connector);
        $this->assertInstanceOf(IAccessRequestGateway::class, $this->connector);
    }

    public function testConstructorSetsStableAuthenticationAndAcceptHeaders(): void
    {
        $reflection = new ReflectionClass($this->connector);
        $headersProperty = $reflection->getProperty('headers');
        $headersProperty->setAccessible(true);
        $headers = $headersProperty->getValue($this->connector);

        $this->assertSame(
            'Basic ' . base64_encode('synthetic-user:synthetic-pass'),
            $headers['Authorization']
        );
        $this->assertSame('application/vnd.worldpay.payment_pages-v1.hal+json', $headers['Accept']);

        $contentTypeProperty = $reflection->getProperty('contentType');
        $contentTypeProperty->setAccessible(true);
        $this->assertSame(
            'application/vnd.worldpay.payment_pages-v1.hal+json',
            $contentTypeProperty->getValue($this->connector)
        );
    }

    public function testConstructorSeedsFormattedUserAgent(): void
    {
        $expected = WpAccessUserAgentFormatter::format(
            null,
            (string) $this->config->environment,
            PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
            ReleaseVersionUtils::getReleaseVersion()
        );

        $this->assertSame($expected, $this->connector->headers['User-Agent']);
        $this->assertStringStartsWith('PHP/', $this->connector->headers['User-Agent']);
        $this->assertStringEndsWith(
            ' Try (php;version=' . ReleaseVersionUtils::getReleaseVersion() . ')',
            $this->connector->headers['User-Agent']
        );
        $this->assertStringStartsNotWith('php;version=', $this->connector->headers['User-Agent']);
    }

    public function testOfflineDispatchSendsConfiguredUserAgentAndRecordsDynamicHeaders(): void
    {
        $connector = new TestWpAccessConnector($this->config);
        $connector->dynamicHeaders['user-agent'] = 'synthetic-dynamic/1.0';
        $connector->responseBody = '{"url":"https://example.test"}';
        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('merchant')->withNarrativeLine1('shop')
            ->withTransactionReference('ref')->withAmount(250)->withCurrency('GBP')
            ->withCorrelationId('correlation');

        $connector->processBuilderRequest($builder);

        $this->assertSame($connector->headers['User-Agent'], $connector->capturedHeaders['User-Agent']);
        $this->assertSame([], $connector->capturedDynamicHeaders);
        $this->assertSame(['user-agent' => 'synthetic-dynamic/1.0'], $connector->dynamicHeaders);
    }

    public function testSupportsOpenBankingIsFalse(): void
    {
        $this->assertFalse($this->connector->supportsOpenBanking());
    }

    public function testSupportsTransactionTypeIsFalseForEveryKnownTransactionType(): void
    {
        foreach ($this->allTransactionTypes() as $transactionType) {
            $this->assertFalse(
                $this->connector->supportsTransactionType($transactionType),
                sprintf('Expected transaction type %d to be unsupported.', $transactionType)
            );
        }
    }

    public function testSupportsPaymentMethodIsFalseForNullAndEveryKnownPaymentMethodType(): void
    {
        $this->assertFalse($this->connector->supportsPaymentMethod(null));

        foreach ($this->allPaymentMethodTypes() as $paymentMethodType) {
            $this->assertFalse(
                $this->connector->supportsPaymentMethod($paymentMethodType),
                sprintf('Expected payment method type %d to be unsupported.', $paymentMethodType)
            );
        }
    }

    public function testProcessAuthorizationThrowsUnsupportedTransactionException(): void
    {
        $builder = new AuthorizationBuilder(TransactionType::SALE);

        $this->expectException(UnsupportedTransactionException::class);
        $this->expectExceptionMessage('WP Access does not support authorization requests');

        $this->connector->processAuthorization($builder);
    }

    /**
     * @dataProvider managementTransactionTypeProvider
     */
    #[DataProvider('managementTransactionTypeProvider')]
    public function testManageTransactionChecksCapabilityAndRejectsUnsupportedType(
        int $transactionType
    ): void {
        $connector = new TestManagementCapabilityConnector($this->config);
        $builder = new ManagementBuilder($transactionType, new TransactionReference());

        try {
            $connector->manageTransaction($builder);
            $this->fail('Expected an UnsupportedTransactionException to be thrown.');
        } catch (UnsupportedTransactionException $exception) {
            $this->assertSame(
                sprintf('WP Access does not support management transaction type %s in this connector.', $transactionType),
                $exception->getMessage()
            );
            $this->assertSame([$transactionType], $connector->checkedTransactionTypes);
            $this->assertSame('', $connector->capturedVerb);
        }
    }

    public static function managementTransactionTypeProvider(): array
    {
        return [
            'capture' => [TransactionType::CAPTURE],
            'refund' => [TransactionType::REFUND],
            'void' => [TransactionType::VOID],
            'reversal' => [TransactionType::REVERSAL],
        ];
    }

    public function testManageTransactionFailsWhenCapabilityIsClaimedWithoutImplementation(): void
    {
        $connector = new TestClaimedManagementCapabilityConnector($this->config);
        $builder = new ManagementBuilder(TransactionType::CAPTURE, new TransactionReference());

        try {
            $connector->manageTransaction($builder);
            $this->fail('Expected an UnsupportedTransactionException to be thrown.');
        } catch (UnsupportedTransactionException $exception) {
            $this->assertSame(
                'WP Access management transaction processing is not implemented in this connector.',
                $exception->getMessage()
            );
            $this->assertSame('', $connector->capturedVerb);
        }
    }

    public function testManageTransactionRejectsBeforeFactoryLookupForUnsupportedBuilder(): void
    {
        // VOID has no generic validation rule registered on ManagementBuilder,
        // so this exercises only the connector's own capability gate.
        $paymentMethod = new TransactionReference();
        $paymentMethod->transactionId = 'synthetic-shell-fixture';
        $builder = new ManagementBuilder(TransactionType::VOID, $paymentMethod);

        try {
            $this->connector->manageTransaction($builder);
            $this->fail('Expected an UnsupportedTransactionException to be thrown.');
        } catch (UnsupportedTransactionException $exception) {
            $this->assertStringContainsString(
                'WP Access does not support management transaction type',
                $exception->getMessage()
            );
        }
    }

    public function testGenericBuilderValidationFailsBeforeConnectorIsReached(): void
    {
        // CAPTURE requires a transactionId on ManagementBuilder itself; this
        // must fail during the builder's own validation, independent of any
        // connector/gateway configuration.
        $builder = new ManagementBuilder(TransactionType::CAPTURE, new TransactionReference());

        $this->expectException(BuilderException::class);

        $builder->execute();
    }

    public function testProcessReportThrowsUnsupportedTransactionException(): void
    {
        $builder = new TransactionReportBuilder(ReportType::TRANSACTION_DETAIL);

        $this->expectException(UnsupportedTransactionException::class);
        $this->expectExceptionMessage('WP Access does not support reporting requests');

        $this->connector->processReport($builder);
    }

    public function testSerializeRequestThrowsUnsupportedTransactionException(): void
    {
        $builder = new AuthorizationBuilder(TransactionType::SALE);

        $this->expectException(UnsupportedTransactionException::class);
        $this->expectExceptionMessage('WP Access hosted-payment serialization is not implemented');

        $this->connector->serializeRequest($builder);
    }

    public function testExecuteRequestThrowsUnsupportedTransactionException(): void
    {
        $request = new WpAccessRequest('POST', '/synthetic-shell-fixture', '{}');

        $this->expectException(UnsupportedTransactionException::class);
        $this->expectExceptionMessage('Direct WpAccessRequest execution is not implemented');

        $this->connector->executeRequest($request);
    }

    public function testProcessBuilderRequestThrowsUnsupportedTransactionExceptionWhenNoBuilderMatches(): void
    {
        // ManagementBuilder has no registered WP_ACCESS request builder, so
        // this must fail before any transport attempt.
        $builder = new ManagementBuilder(TransactionType::CAPTURE, new TransactionReference());

        $this->expectException(UnsupportedTransactionException::class);
        $this->expectExceptionMessage('no request builder is registered');

        $this->connector->processBuilderRequest($builder);
    }

    public function testUnsupportedEntryPointsNeverSendRequests(): void
    {
        $connector = new TestWpAccessConnector($this->config);
        $operations = [
            function () use ($connector) {
                $connector->processAuthorization(new AuthorizationBuilder(TransactionType::SALE));
            },
            function () use ($connector) {
                $connector->manageTransaction(new ManagementBuilder(TransactionType::VOID, new TransactionReference()));
            },
            function () use ($connector) {
                $connector->processReport(new TransactionReportBuilder(ReportType::TRANSACTION_DETAIL));
            },
            function () use ($connector) {
                $connector->serializeRequest(new AuthorizationBuilder(TransactionType::SALE));
            },
            function () use ($connector) {
                $connector->executeRequest(new WpAccessRequest('POST', '/test', '{}'));
            },
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('Expected unsupported transaction.');
            } catch (UnsupportedTransactionException $exception) {
                $this->assertNotSame('', $exception->getMessage());
                $this->assertSame('', $connector->capturedVerb);
            }
        }
    }

    public function testRegisteredBuilderProducesExpectedRequestBeforeTransport(): void
    {
        // Exercises the same factory-lookup and buildRequest() steps that
        // processBuilderRequest() performs internally, without reaching
        // doTransaction(), since no network access is available in this
        // test environment.
        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('synthetic-merchant')
            ->withNarrativeLine1('synthetic narrative')
            ->withTransactionReference('synthetic-ref-001')
            ->withAmount(250)
            ->withCurrency('GBP')
            ->withCorrelationId('synthetic-correlation-id');

        $factory = new RequestBuilderFactory();
        $requestBuilder = $factory->getRequestBuilder($builder, GatewayProvider::WP_ACCESS);

        $this->assertInstanceOf(AccessHppCreateTransactionRequestBuilder::class, $requestBuilder);

        $request = $requestBuilder->buildRequest($builder, $this->config);

        $this->assertSame('POST', $request->httpVerb);
        $this->assertSame('/payment_pages', $request->endpoint);
        $this->assertSame('synthetic-correlation-id', $request->headers['WP-CorrelationId']);

        $decodedBody = json_decode($request->requestBody, true);
        $this->assertSame('synthetic-merchant', $decodedBody['merchant']['entity']);
        $this->assertSame('synthetic narrative', $decodedBody['narrative']['line1']);
        $this->assertSame('synthetic-ref-001', $decodedBody['transactionReference']);
        $this->assertSame(250, $decodedBody['value']['amount']);
        $this->assertSame('GBP', $decodedBody['value']['currency']);
    }

    public function testPerRequestUserAgentIsCarriedOnTheBuiltRequest(): void
    {
        // PLUG-3916 D11: withUserAgent() replaces the configured User-Agent
        // for that HPP request only. The built request carries the override;
        // WpAccessUserAgentConnectorTest covers the connector precedence and
        // revert behavior.
        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('synthetic-merchant')
            ->withNarrativeLine1('synthetic narrative')
            ->withTransactionReference('synthetic-ref-001')
            ->withAmount(250)
            ->withCurrency('GBP')
            ->withCorrelationId('synthetic-correlation-id')
            ->withUserAgent('synthetic-custom-client/2.0');

        $factory = new RequestBuilderFactory();
        $requestBuilder = $factory->getRequestBuilder($builder, GatewayProvider::WP_ACCESS);
        $request = $requestBuilder->buildRequest($builder, $this->config);

        $this->assertSame('synthetic-custom-client/2.0', $request->headers['User-Agent']);
    }

    public function testBuilderWithoutExplicitUserAgentDoesNotProduceAUserAgentHeaderOnTheRequest(): void
    {
        // Without an override the request carries no User-Agent, so the
        // connector sends its configured value (PLUG-3916).
        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('synthetic-merchant')
            ->withNarrativeLine1('synthetic narrative')
            ->withTransactionReference('synthetic-ref-001')
            ->withAmount(250)
            ->withCurrency('GBP')
            ->withCorrelationId('synthetic-correlation-id');

        $factory = new RequestBuilderFactory();
        $requestBuilder = $factory->getRequestBuilder($builder, GatewayProvider::WP_ACCESS);
        $request = $requestBuilder->buildRequest($builder, $this->config);

        $this->assertArrayNotHasKey('User-Agent', $request->headers);
    }

    public function testOfflineDispatchMapsResponseAndCapturesWireRequest(): void
    {
        $connector = new TestWpAccessConnector($this->config);
        $connector->responseStatus = 200;
        $connector->responseBody = '{"url":"https://example.test/hpp","_links":{"self":{"href":"https://example.test/query"}}}';
        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('merchant')->withNarrativeLine1('shop')
            ->withTransactionReference('ref')->withAmount(250)->withCurrency('GBP')
            ->withCorrelationId('correlation');
        $name = 'offline-hpp-' . uniqid();
        $services = new ConfiguredServices();
        $services->gatewayConnector = $connector;
        $property = new \ReflectionProperty(ServicesContainer::class, 'configurations');
        $property->setAccessible(true);
        $configurations = $property->getValue();
        $configurations[$name] = $services;
        $property->setValue(null, $configurations);
        try {
            $response = $builder->execute($name);
        } finally {
            ServicesContainer::removeConfiguration($name);
        }
        $this->assertSame('https://example.test/hpp', $response->redirectUrl);
        $this->assertSame('https://example.test/query', $response->selfLink);
        $this->assertSame('POST', $connector->capturedVerb);
        $this->assertSame('/payment_pages', $connector->capturedEndpoint);
        $this->assertSame('correlation', $connector->capturedHeaders['WP-CorrelationId']);
        $this->assertArrayNotHasKey('WP-CorrelationId', $connector->headers);
        $this->assertSame('Basic ' . base64_encode('synthetic-user:synthetic-pass'), $connector->headers['Authorization']);
        $this->assertSame('application/vnd.worldpay.payment_pages-v1.hal+json', $connector->headers['Accept']);
        $this->assertSame('ref', json_decode($connector->capturedBody, true)['transactionReference']);
    }

    /**
     * @dataProvider errorResponseProvider
     */
    #[DataProvider('errorResponseProvider')]
    public function testHttpErrorsAreGatewayExceptions(int $status, string $body, ?string $message): void
    {
        $connector = new TestWpAccessConnector($this->config);
        $connector->responseStatus = $status;
        $connector->responseBody = $body;
        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('merchant')->withNarrativeLine1('shop')
            ->withTransactionReference('ref')->withAmount(250)->withCurrency('GBP')
            ->withCorrelationId('correlation');
        try {
            $connector->processBuilderRequest($builder);
            $this->fail('Expected GatewayException.');
        } catch (GatewayException $exception) {
            $this->assertStringContainsString('Status Code: ' . $status, $exception->getMessage());
            if ($message !== null) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    public static function errorResponseProvider(): array
    {
        $cases = [];
        foreach ([0, 400, 401, 403, 429, 500, 503] as $status) {
            foreach (['', 'not-json', 'null', '[]', '[1]', '123', 'true', '"error"', '{"error":[1]}', '{}'] as $body) {
                $cases[] = [$status, $body, null];
            }
            $cases[] = [$status, '{"message":"rejected"}', 'rejected'];
        }
        return $cases;
    }

    public function testNonWpAccessErrorHandlingRemainsUnchanged(): void
    {
        $gateway = new TestOtherRestGateway();
        try {
            $gateway->sendTestResponse('{"error":{"message":"other gateway error"}}');
            $this->fail('Expected GatewayException.');
        } catch (GatewayException $exception) {
            $this->assertStringContainsString('Status Code: 400', $exception->getMessage());
            $this->assertStringContainsString('other gateway error', $exception->getMessage());
        }
    }

    /** @return int[] */
    private function allTransactionTypes(): array
    {
        return array_values((new ReflectionClass(TransactionType::class))->getConstants());
    }

    /** @return int[] */
    private function allPaymentMethodTypes(): array
    {
        return array_values((new ReflectionClass(PaymentMethodType::class))->getConstants());
    }
}

class TestWpAccessConnector extends WpAccessConnector
{
    public int $responseStatus = 200;
    public string $responseBody = '{}';
    public string $capturedVerb = '';
    public string $capturedEndpoint = '';
    public string $capturedBody = '';
    public array $capturedHeaders = [];
    public array $capturedDynamicHeaders = [];

    protected function sendRequest($verb, $endpoint, $data = null, ?array $queryStringParams = null)
    {
        $this->capturedVerb = $verb;
        $this->capturedEndpoint = $endpoint;
        $this->capturedBody = $data;
        $this->capturedHeaders = $this->headers;
        $this->capturedDynamicHeaders = $this->dynamicHeaders;
        $response = new GatewayResponse();
        $response->statusCode = $this->responseStatus;
        $response->rawResponse = $this->responseBody;
        $response->header = '';
        return $response;
    }
}

class TestManagementCapabilityConnector extends TestWpAccessConnector
{
    public array $checkedTransactionTypes = [];

    public function supportsTransactionType(int $transactionType): bool
    {
        $this->checkedTransactionTypes[] = $transactionType;
        return parent::supportsTransactionType($transactionType);
    }
}

class TestClaimedManagementCapabilityConnector extends TestWpAccessConnector
{
    public function supportsTransactionType(int $transactionType): bool
    {
        return true;
    }
}

class TestOtherRestGateway extends RestGateway
{
    private string $responseBody = '';

    public function sendTestResponse(string $responseBody): void
    {
        $this->responseBody = $responseBody;
        $this->doTransaction('POST', '/test', '{}');
    }

    protected function sendRequest($verb, $endpoint, $data = null, ?array $queryStringParams = null)
    {
        $response = new GatewayResponse();
        $response->statusCode = 400;
        $response->rawResponse = $this->responseBody;
        $response->header = '';
        return $response;
    }
}
