<?php

namespace GlobalPayments\Api\Tests\Unit\Builders\RequestBuilder\WpAccess;

use GlobalPayments\Api\Builders\AccessHppCreateTransactionBuilder;
use GlobalPayments\Api\Builders\ManagementBuilder;
use GlobalPayments\Api\Entities\Address;
use GlobalPayments\Api\Entities\Customer;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\AccessHppCreateTransactionRequestBuilder;
use GlobalPayments\Api\Entities\WpAccessRequest;
use GlobalPayments\Api\Entities\Enums\TransactionType;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\WpAccess\ResultUrls;
use GlobalPayments\Api\PaymentMethods\TransactionReference;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for AccessHppCreateTransactionRequestBuilder. No network call is
 * made; only request assembly is verified.
 */
class AccessHppCreateTransactionRequestBuilderTest extends TestCase
{
    private AccessHppCreateTransactionRequestBuilder $requestBuilder;
    private WpAccessConfig $config;

    protected function setUp(): void
    {
        $this->requestBuilder = new AccessHppCreateTransactionRequestBuilder();
        $this->config = new WpAccessConfig();
        $this->config->username = 'synthetic-user';
        $this->config->password = 'synthetic-pass';
    }

    public function testCanProcessReturnsTrueOnlyForMatchingBuilder(): void
    {
        $this->assertTrue(
            AccessHppCreateTransactionRequestBuilder::canProcess(new AccessHppCreateTransactionBuilder())
        );
        $this->assertFalse(
            AccessHppCreateTransactionRequestBuilder::canProcess(
                new ManagementBuilder(TransactionType::CAPTURE, new TransactionReference())
            )
        );
        $this->assertFalse(AccessHppCreateTransactionRequestBuilder::canProcess(null));
    }

    public function testBuildRequestProducesExpectedWpAccessRequest(): void
    {
        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('synthetic-merchant')
            ->withNarrativeLine1('synthetic narrative')
            ->withTransactionReference('synthetic-ref-001')
            ->withAmount(999)
            ->withCurrency('EUR')
            ->withCorrelationId('fixed-correlation-id')
            ->withUserAgent('synthetic-sdk/1.0');

        $request = $this->requestBuilder->buildRequest($builder, $this->config);

        $this->assertInstanceOf(WpAccessRequest::class, $request);
        $this->assertSame('POST', $request->httpVerb);
        $this->assertSame('/payment_pages', $request->endpoint);
        $this->assertSame('fixed-correlation-id', $request->headers['WP-CorrelationId']);
        $this->assertSame('synthetic-sdk/1.0', $request->headers['User-Agent']);

        $body = json_decode($request->requestBody, true);
        $this->assertSame('synthetic-merchant', $body['merchant']['entity']);
        $this->assertSame('synthetic narrative', $body['narrative']['line1']);
        $this->assertSame('synthetic-ref-001', $body['transactionReference']);
        $this->assertSame(999, $body['value']['amount']);
        $this->assertSame('EUR', $body['value']['currency']);
        $this->assertArrayNotHasKey('description', $body);
        $this->assertArrayNotHasKey('resultURLs', $body);
        $this->assertArrayNotHasKey('hostedProperties', $body);
        $this->assertArrayNotHasKey('hostedCustomization', $body);
        $this->assertCount(4, $body);
    }

    public function testBuildRequestOmitsUserAgentHeaderWhenNotSupplied(): void
    {
        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('synthetic-merchant')
            ->withNarrativeLine1('synthetic narrative')
            ->withTransactionReference('synthetic-ref-001')
            ->withAmount(100)
            ->withCurrency('USD')
            ->withCorrelationId('fixed-correlation-id');

        $request = $this->requestBuilder->buildRequest($builder, $this->config);

        $this->assertArrayNotHasKey('User-Agent', $request->headers);
    }

    private function userAgentBuilder(): AccessHppCreateTransactionBuilder
    {
        return (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('synthetic-merchant')
            ->withNarrativeLine1('synthetic narrative')
            ->withTransactionReference('synthetic-ref-001')
            ->withAmount(100)
            ->withCurrency('USD')
            ->withCorrelationId('fixed-correlation-id');
    }

    /**
     * @dataProvider unsafeUserAgentProvider
     */
    #[DataProvider('unsafeUserAgentProvider')]
    public function testBuildRequestRejectsUnsafeUserAgentSetDirectlyOnBuilder(string $userAgent): void
    {
        $builder = $this->userAgentBuilder();
        $builder->userAgent = $userAgent;

        try {
            $this->requestBuilder->buildRequest($builder, $this->config);
            $this->fail('Expected ArgumentException.');
        } catch (ArgumentException $exception) {
            $this->assertStringContainsString('User-Agent', $exception->getMessage());
            $this->assertStringNotContainsString('injected', $exception->getMessage());
        }
    }

    public static function unsafeUserAgentProvider(): array
    {
        return [
            'crlf' => ["a\r\nX-injected: y"],
            'nul' => ["a\0injected"],
            'tab' => ["a\tinjected"],
            'del' => ["a\x7Finjected"],
        ];
    }

    public function testBuildRequestKeepsZeroUserAgentOverride(): void
    {
        $request = $this->requestBuilder->buildRequest($this->userAgentBuilder()->withUserAgent('0'), $this->config);

        $this->assertSame('0', $request->headers['User-Agent']);
    }

    public function testBuildRequestOmitsEmptyUserAgentOverride(): void
    {
        $request = $this->requestBuilder->buildRequest($this->userAgentBuilder()->withUserAgent(''), $this->config);

        $this->assertArrayNotHasKey('User-Agent', $request->headers);
    }

    public function testBuildRequestMergesAdditionalFieldsIntoBody(): void
    {
        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('synthetic-merchant')
            ->withNarrativeLine1('synthetic narrative')
            ->withTransactionReference('synthetic-ref-001')
            ->withAmount(100)
            ->withCurrency('USD')
            ->withCorrelationId('fixed-correlation-id')
            ->withAdditionalField('resultURLs', ['successURL' => 'https://example.test/success']);

        $request = $this->requestBuilder->buildRequest($builder, $this->config);

        $body = json_decode($request->requestBody, true);
        $this->assertSame('https://example.test/success', $body['resultURLs']['successURL']);
    }

    public function testBuildRequestMapsTypedOrderAndPreservesExplicitCustomization(): void
    {
        $billing = new Address();
        $billing->streetAddress1 = '1 Billing Road';
        $billing->countryCode = 'gb';
        $billing->postalCode = 'SW1A 1AA';
        $billing->province = 'Greater London';
        $billing->state = 'unused';
        $shipping = new Address();
        $shipping->streetAddress1 = '2 Shipping Road';
        $shipping->city = 'Dublin';
        $shipping->countryCode = 'ie';
        $shipping->postalCode = 'D01';
        $shipping->state = 'Leinster';
        $customer = new Customer();
        $customer->firstName = 'Alex';
        $customer->lastName = 'Example';
        $customer->email = 'alex@example.test';
        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('merchant')
            ->withNarrativeLine1('shop')
            ->withTransactionReference('ref')
            ->withAmount(250)
            ->withCurrency('gbp')
            ->withCorrelationId('correlation')
            ->withBillingAddress($billing)
            ->withShippingAddress($shipping)
            ->withCustomer($customer)
            ->withCustomerPhoneNumber('441234567890')
            ->withAdditionalField('hostedProperties', ['showFooter' => 'true'])
            ->withAdditionalField('hostedCustomization', ['color' => '#FFFFFF']);
        $billing->streetAddress1 = 'changed';
        $shipping->city = 'changed';
        $body = json_decode($this->requestBuilder->buildRequest($builder, $this->config)->requestBody, true);
        $this->assertEquals([
            'merchant' => ['entity' => 'merchant'],
            'narrative' => ['line1' => 'shop'],
            'transactionReference' => 'ref',
            'value' => ['amount' => 250, 'currency' => 'GBP'],
            'billingAddress' => [
                'address1' => '1 Billing Road', 'state' => 'Greater London',
                'postalCode' => 'SW1A 1AA', 'countryCode' => 'GB',
            ],
            'riskData' => [
                'shipping' => ['address' => [
                    'address1' => '2 Shipping Road', 'city' => 'Dublin',
                    'state' => 'Leinster', 'postalCode' => 'D01', 'countryCode' => 'IE',
                ]],
                'account' => ['email' => 'alex@example.test'],
                'transaction' => ['firstName' => 'Alex', 'lastName' => 'Example', 'phoneNumber' => '441234567890'],
            ],
            'hostedProperties' => ['showFooter' => 'true'],
            'hostedCustomization' => ['color' => '#FFFFFF'],
        ], $body);
        $this->assertSame('gb', $billing->countryCode);
        $this->assertSame('ie', $shipping->countryCode);
    }

    public function testTypedSchemaValidEmptyOptionalAddressFieldsArePreserved(): void
    {
        $billing = new Address();
        $billing->countryCode = 'IE';
        $billing->streetAddress2 = '';
        $shipping = new Address();
        $shipping->streetAddress1 = '1 Example';
        $shipping->streetAddress2 = '';
        $shipping->city = 'Dublin';
        $shipping->countryCode = 'IE';
        $shipping->postalCode = 'D01';
        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('merchant')
            ->withNarrativeLine1('shop')
            ->withTransactionReference('ref')
            ->withAmount(250)
            ->withCurrency('EUR')
            ->withCorrelationId('correlation')
            ->withBillingAddress($billing)
            ->withShippingAddress($shipping);

        $body = json_decode($this->requestBuilder->buildRequest($builder, $this->config)->requestBody, true);
        $this->assertSame('', $body['billingAddress']['address2']);
        $this->assertSame('', $body['riskData']['shipping']['address']['address2']);
        $this->assertArrayNotHasKey('postalCode', $body['billingAddress']);
    }

    private function flagBuilder(): AccessHppCreateTransactionBuilder
    {
        return (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('merchant')
            ->withNarrativeLine1('shop')
            ->withTransactionReference('ref')
            ->withAmount(250)
            ->withCurrency('EUR')
            ->withCorrelationId('correlation');
    }

    private function flagBody(AccessHppCreateTransactionBuilder $builder): array
    {
        return json_decode($this->requestBuilder->buildRequest($builder, $this->config)->requestBody, true);
    }

    public function testThreeDSFlagControlsOnlyExplicitDisable(): void
    {
        $builder = $this->flagBuilder();
        $this->assertArrayNotHasKey('threeDS', $this->flagBody($builder));
        $this->assertArrayNotHasKey('threeDS', $this->flagBody($builder->withThreeDS(true)));
        $this->assertSame(['type' => 'disabled'], $this->flagBody($builder->withThreeDS(false))['threeDS']);
        $this->assertArrayNotHasKey('threeDS', $this->flagBody($builder->withThreeDS(true)));
    }

    public function testAutoSettlementMapsBothValuesAndOmitsUnset(): void
    {
        $builder = $this->flagBuilder();
        $this->assertArrayNotHasKey('settlement', $this->flagBody($builder));
        $this->assertSame($builder, $builder->withAutoSettlement(false));
        $this->assertSame(['auto' => false], $this->flagBody($builder)['settlement']);
        $this->assertSame(['auto' => true], $this->flagBody($builder->withAutoSettlement(true))['settlement']);
        $this->assertSame(['auto' => false], $this->flagBody($builder->withAutoSettlement(false))['settlement']);
    }

    public function testRawSettlementRemainsAvailableWithoutTypedAutoSettlement(): void
    {
        foreach ([false, true] as $enabled) {
            $settlement = ['auto' => $enabled, 'cancelOn' => ['cvcNotMatched' => 'disabled']];
            $body = $this->flagBody($this->flagBuilder()->withAdditionalField('settlement', $settlement));
            $this->assertSame($settlement, $body['settlement']);
        }
    }

    public function testTypedAutoSettlementConflictsWithRawSettlementInBothOrders(): void
    {
        foreach ([false, true] as $enabled) {
            foreach ([false, true] as $rawFirst) {
                $builder = $this->flagBuilder();
                if ($rawFirst) {
                    $builder->withAdditionalField('settlement', ['cancelOn' => ['cvcNotMatched' => 'disabled']]);
                }
                $builder->withAutoSettlement($enabled);
                if (!$rawFirst) {
                    $builder->withAdditionalField('settlement', ['cancelOn' => ['cvcNotMatched' => 'disabled']]);
                }
                try {
                    $this->requestBuilder->buildRequest($builder, $this->config);
                    $this->fail('Expected settlement conflict.');
                } catch (ArgumentException $exception) {
                    $this->assertStringContainsString('settlement', $exception->getMessage());
                }
            }
        }
    }

    public function testTokenFlagRetainsOptionsAndMapsValuesUnchanged(): void
    {
        $builder = $this->flagBuilder()
            ->withTokenOptIn('')
            ->withTokenNamespace('shopper')
            ->withTokenDescription('description');
        $this->assertArrayNotHasKey('createToken', $this->flagBody($builder));
        $this->assertArrayNotHasKey('createToken', $this->flagBody($builder->withTokenCreation(false)));
        $body = $this->flagBody($builder->withTokenCreation(true));
        $this->assertSame([
            'type' => 'worldpay', 'optIn' => '', 'namespace' => 'shopper', 'description' => 'description',
        ], $body['createToken']);
        $this->assertArrayNotHasKey('createToken', $this->flagBody($builder->withTokenCreation(false)));
        $this->assertSame('shopper', $this->flagBody($builder->withTokenCreation(true))['createToken']['namespace']);
    }

    public function testTokenOptInsAndMissingOptInAreNotValidated(): void
    {
        $builder = $this->flagBuilder()->withTokenCreation(true);
        $this->assertSame(['type' => 'worldpay'], $this->flagBody($builder)['createToken']);
        foreach (['ASK', 'SILENT', 'NOTIFY', 'invalid'] as $optIn) {
            $this->assertSame($optIn, $this->flagBody($builder->withTokenOptIn($optIn))['createToken']['optIn']);
        }
    }

    public function testCustomerAgreementIsUnvalidatedAndTypedValueTakesPrecedence(): void
    {
        $builder = $this->flagBuilder()->withAdditionalField('customerAgreement', ['type' => 'raw']);
        $this->assertSame(['type' => 'raw'], $this->flagBody($builder)['customerAgreement']);
        $builder->withCustomerAgreement('', 'invalid');
        $this->assertSame(['type' => '', 'storedCardUsage' => 'invalid'], $this->flagBody($builder)['customerAgreement']);
    }

    public function testRawFieldsRemainAvailableWithoutTypedInputs(): void
    {
        $body = $this->flagBody($this->flagBuilder()
            ->withAdditionalField('threeDS', ['type' => 'disabled'])
            ->withAdditionalField('createToken', ['type' => 'worldpay', 'optIn' => 'ASK']));
        $this->assertSame(['type' => 'disabled'], $body['threeDS']);
        $this->assertSame(['type' => 'worldpay', 'optIn' => 'ASK'], $body['createToken']);
    }

    public function testTypedFlagsAndTokenOptionsConflictWithRawFieldsInBothOrders(): void
    {
        foreach (['threeDSEnabled', 'threeDSDisabled', 'tokenEnabled', 'tokenDisabled',
            'tokenOptIn', 'tokenNamespace', 'tokenDescription'] as $input) {
            foreach ([false, true] as $rawFirst) {
                $builder = $this->flagBuilder();
                $field = strpos($input, 'threeDS') === 0 ? 'threeDS' : 'createToken';
                if ($rawFirst) {
                    $builder->withAdditionalField($field, []);
                }
                switch ($input) {
                    case 'threeDSEnabled':
                        $builder->withThreeDS(true);
                        break;
                    case 'threeDSDisabled':
                        $builder->withThreeDS(false);
                        break;
                    case 'tokenEnabled':
                        $builder->withTokenCreation(true);
                        break;
                    case 'tokenDisabled':
                        $builder->withTokenCreation(false);
                        break;
                    case 'tokenOptIn':
                        $builder->withTokenOptIn('');
                        break;
                    case 'tokenNamespace':
                        $builder->withTokenNamespace('');
                        break;
                    case 'tokenDescription':
                        $builder->withTokenDescription('');
                        break;
                }
                if (!$rawFirst) {
                    $builder->withAdditionalField($field, []);
                }
                try {
                    $this->requestBuilder->buildRequest($builder, $this->config);
                    $this->fail('Expected conflict for ' . $field);
                } catch (ArgumentException $exception) {
                    $this->assertStringContainsString($field, $exception->getMessage());
                }
            }
        }
    }

    /**
     * @dataProvider resultUrlsProvider
     */
    #[DataProvider('resultUrlsProvider')]
    public function testBuildRequestSerializesDescriptionAndOptionalResultUrls(
        array $properties,
        array $expectedUrls
    ): void {
        $urls = new ResultUrls();
        foreach ($properties as $property => $url) {
            $urls->$property = $url;
        }

        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('synthetic-merchant')
            ->withNarrativeLine1('synthetic narrative')
            ->withTransactionReference('synthetic-ref-001')
            ->withAmount(100)
            ->withCurrency('USD')
            ->withDescription('Order 123')
            ->withAdditionalField('resultURLs', ['cancelURL' => 'https://example.test/previous'])
            ->withCorrelationId('fixed-correlation-id')
            ->withResultUrls($urls);

        $request = $this->requestBuilder->buildRequest($builder, $this->config);
        $body = json_decode($request->requestBody, true);

        $expected = [
            'description' => 'Order 123',
            'merchant' => ['entity' => 'synthetic-merchant'],
            'narrative' => ['line1' => 'synthetic narrative'],
            'transactionReference' => 'synthetic-ref-001',
            'value' => ['amount' => 100, 'currency' => 'USD'],
        ];
        if ($expectedUrls !== []) {
            $expected['resultURLs'] = $expectedUrls;
        }

        $this->assertEquals($expected, $body);
        $this->assertSame(100, $body['value']['amount']);
        if ($expectedUrls !== []) {
            $this->assertSame($expectedUrls, $body['resultURLs']);
        } else {
            $this->assertArrayNotHasKey('resultURLs', $body);
        }
    }

    public static function resultUrlsProvider(): array
    {
        return [
            'all endpoints' => [
                [
                    'successUrl' => 'https://example.test/success?order=123&source=hpp',
                    'pendingUrl' => 'https://example.test/pending',
                    'failureUrl' => 'https://example.test/failure',
                    'errorUrl' => 'https://example.test/error',
                    'cancelUrl' => 'https://example.test/cancel',
                    'expiryUrl' => 'https://example.test/expiry',
                ],
                [
                    'successURL' => 'https://example.test/success?order=123&source=hpp',
                    'pendingURL' => 'https://example.test/pending',
                    'failureURL' => 'https://example.test/failure',
                    'errorURL' => 'https://example.test/error',
                    'cancelURL' => 'https://example.test/cancel',
                    'expiryURL' => 'https://example.test/expiry',
                ],
            ],
            'partial endpoints' => [
                ['successUrl' => 'https://example.test/success'],
                ['successURL' => 'https://example.test/success'],
            ],
            'no endpoints' => [[], []],
        ];
    }

    public function testBuildRequestRejectsNonMatchingBuilderType(): void
    {
        $builder = new ManagementBuilder(TransactionType::CAPTURE, new TransactionReference());

        $this->expectException(ArgumentException::class);

        $this->requestBuilder->buildRequest($builder, $this->config);
    }

    public function testBuildRequestRejectsNonWpAccessConfig(): void
    {
        $builder = (new AccessHppCreateTransactionBuilder())
            ->withMerchantEntity('synthetic-merchant')
            ->withNarrativeLine1('synthetic narrative')
            ->withTransactionReference('synthetic-ref-001')
            ->withAmount(100)
            ->withCurrency('USD')
            ->withCorrelationId('fixed-correlation-id');

        $this->expectException(ArgumentException::class);

        $this->requestBuilder->buildRequest($builder, new \stdClass());
    }

    public function testBuildRequestFromJsonIsNotSupportedInThisVersion(): void
    {
        $this->expectException(UnsupportedTransactionException::class);

        $this->requestBuilder->buildRequestFromJson('{}', $this->config);
    }
}
