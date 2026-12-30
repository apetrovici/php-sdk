<?php

namespace GlobalPayments\Api\Tests\Unit\Mapping;

use GlobalPayments\Api\Entities\Exceptions\MessageException;
use GlobalPayments\Api\Mapping\WpAccessMapping;
use PHPUnit\Framework\TestCase;

class WpAccessTokenMappingTest extends TestCase
{
    private const HREF = 'https://try.access.worldpay.com/tokens/syntheticHref';

    private function token(?array $instrument = null, array $overrides = []): array
    {
        $token = [
            'tokenId' => '9876543210123456789',
            'description' => 'Synthetic token',
            'tokenExpiryDateTime' => '2030-01-01T00:00:00Z',
            'namespace' => 'synthetic-ns',
            'tokenPaymentInstrument' => ['type' => 'card/tokenized', 'href' => self::HREF],
            '_links' => [
                'tokens:token' => ['href' => self::HREF],
                'tokens:cardHolderName' => ['href' => self::HREF . 'update'],
            ],
        ];
        if ($instrument !== null) {
            $token['paymentInstrument'] = $instrument;
        }
        return array_replace($token, $overrides);
    }

    private function card(string $type, array $extra = []): array
    {
        return array_replace([
            'type' => $type,
            'cardNumber' => '4444********1111',
            'cardHolderName' => 'Synthetic Holder',
            'bin' => '444433',
            'fundingType' => 'credit',
            'billingAddress' => ['address1' => 'Synthetic Street'],
            'brand' => 'VISA',
            'last4Digits' => '1111',
            'cardExpiryDate' => ['month' => 5, 'year' => 2035],
        ], $extra);
    }

    public function testMaskedCardToken(): void
    {
        $token = WpAccessMapping::mapTokenResponse(
            json_encode($this->token($this->card('card/masked'))),
            ['wp-correlationid' => 'c', 'set-cookie' => 'private', 'date' => 'd']
        );
        $this->assertSame('9876543210123456789', $token->tokenId);
        $this->assertSame(self::HREF, $token->tokenHref);
        $this->assertSame('card/tokenized', $token->tokenType);
        $this->assertSame(self::HREF, $token->tokenLinkHref);
        $this->assertSame('Synthetic token', $token->description);
        $this->assertSame('2030-01-01T00:00:00Z', $token->tokenExpiryDateTime);
        $this->assertSame('synthetic-ns', $token->namespace);
        $this->assertSame('card/masked', $token->paymentInstrumentType);
        $this->assertSame('VISA', $token->brand);
        $this->assertSame('1111', $token->last4Digits);
        $this->assertSame(5, $token->cardExpiryMonth);
        $this->assertSame(2035, $token->cardExpiryYear);
        $this->assertNull($token->networkTokenExpiryMonth);
        $this->assertNull($token->networkType);
        $this->assertSame(['wp-correlationid' => 'c', 'date' => 'd'], $token->responseHeaders);
        $this->assertSensitiveFieldsAbsent($token);
    }

    public function testNetworkTokenVariants(): void
    {
        foreach (['card/network', 'card/network+masked'] as $type) {
            $token = WpAccessMapping::mapTokenResponse(
                json_encode($this->token($this->card($type, ['networkType' => 'visaToken']))),
                []
            );
            $this->assertSame($type, $token->paymentInstrumentType);
            $this->assertSame('visaToken', $token->networkType);
            $this->assertSame('1111', $token->last4Digits);
            $this->assertSame(5, $token->networkTokenExpiryMonth);
            $this->assertSame(2035, $token->networkTokenExpiryYear);
            $this->assertNull($token->cardExpiryMonth);
            $this->assertNull($token->cardExpiryYear);
            $this->assertSensitiveFieldsAbsent($token);
        }
    }

    public function testFrontUnknownAndAbsentTypesMapCommonFieldsOnly(): void
    {
        foreach ([$this->card('card/front'), $this->card('future/type'), ['cardNumber' => '4444333322221111'], null]
            as $instrument) {
            $token = WpAccessMapping::mapTokenResponse(json_encode($this->token($instrument)), []);
            $this->assertSame('9876543210123456789', $token->tokenId);
            $this->assertNull($token->brand);
            $this->assertNull($token->last4Digits);
            $this->assertNull($token->cardExpiryMonth);
            $this->assertNull($token->networkTokenExpiryMonth);
            $this->assertSensitiveFieldsAbsent($token);
        }
        $token = WpAccessMapping::mapTokenResponse(json_encode($this->token($this->card('card/front'))), []);
        $this->assertSame('card/front', $token->paymentInstrumentType);
    }

    public function testLast4DigitsIsNeverDerived(): void
    {
        $card = $this->card('card/masked');
        unset($card['last4Digits']);
        $token = WpAccessMapping::mapTokenResponse(json_encode($this->token($card)), []);
        $this->assertNull($token->last4Digits);
    }

    public function testListMappingPreservesOrderAndAllowsEmpty(): void
    {
        $second = $this->token(null, ['tokenId' => 'ABCDEFGHJKLMNPQ']);
        $list = WpAccessMapping::mapTokenListResponse(json_encode([
            '_embedded' => ['tokens' => [$this->token($this->card('card/masked')), $second]],
        ]), ['wp-correlationid' => 'c', 'set-cookie' => 'x']);
        $this->assertCount(2, $list->tokens);
        $this->assertSame('9876543210123456789', $list->tokens[0]->tokenId);
        $this->assertSame('ABCDEFGHJKLMNPQ', $list->tokens[1]->tokenId);
        $this->assertNull($list->tokens[0]->responseHeaders);
        $this->assertSame(['wp-correlationid' => 'c'], $list->responseHeaders);

        $empty = WpAccessMapping::mapTokenListResponse('{"_embedded":{"tokens":[]}}', []);
        $this->assertSame([], $empty->tokens);
    }

    public function testDeleteResult(): void
    {
        $result = WpAccessMapping::mapTokenDeleteResponse(['date' => 'd', 'set-cookie' => 'x']);
        $this->assertSame(204, $result->httpStatusCode);
        $this->assertSame(['date' => 'd'], $result->responseHeaders);
    }

    public static function malformedTokens(): array
    {
        $base = [
            'tokenId' => '9876543210123456789',
            'tokenPaymentInstrument' => ['type' => 'card/tokenized', 'href' => self::HREF],
            '_links' => ['tokens:token' => ['href' => self::HREF]],
        ];
        $masked = ['type' => 'card/masked', 'brand' => 'VISA', 'last4Digits' => '1111',
            'cardNumber' => '4444333322221111'];
        return [
            'not json' => ['not json ' . self::HREF],
            'array' => ['[]'],
            'missing links' => [json_encode(array_diff_key($base, ['_links' => 1]))],
            'links not object' => [json_encode(array_replace($base, ['_links' => 'x']))],
            'token link not object' => [json_encode(array_replace($base, ['_links' => ['tokens:token' => 'x']]))],
            'token id type' => [json_encode(array_replace($base, ['tokenId' => 123]))],
            'token id pattern' => [json_encode(array_replace($base, ['tokenId' => 'IOU123456789012']))],
            'description type' => [json_encode(array_replace($base, ['description' => []]))],
            'instrument not object' => [json_encode(array_replace($base, ['tokenPaymentInstrument' => 'x']))],
            'href type' => [json_encode(array_replace($base, ['tokenPaymentInstrument' => ['href' => 1]]))],
            'payment instrument type' => [json_encode(array_replace($base, ['paymentInstrument' => 'x']))],
            'last4 length' => [json_encode(array_replace($base, ['paymentInstrument' =>
                array_replace($masked, ['last4Digits' => '11111'])]))],
            'brand type' => [json_encode(array_replace($base, ['paymentInstrument' =>
                array_replace($masked, ['brand' => 1])]))],
            'expiry type' => [json_encode(array_replace($base, ['paymentInstrument' =>
                array_replace($masked, ['cardExpiryDate' => 'x'])]))],
            'expiry month' => [json_encode(array_replace($base, ['paymentInstrument' =>
                array_replace($masked, ['cardExpiryDate' => ['month' => 13, 'year' => 2030]])]))],
            'expiry month string' => [json_encode(array_replace($base, ['paymentInstrument' =>
                array_replace($masked, ['cardExpiryDate' => ['month' => '5', 'year' => 2030]])]))],
            'expiry year' => [json_encode(array_replace($base, ['paymentInstrument' =>
                array_replace($masked, ['cardExpiryDate' => ['month' => 5, 'year' => 10000]])]))],
        ];
    }

    /**
     * @dataProvider malformedTokens
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedTokens')]
    public function testMalformedTokenResponsesNeverExposeBody(string $raw): void
    {
        try {
            WpAccessMapping::mapTokenResponse($raw, []);
            $this->fail('Expected MessageException.');
        } catch (MessageException $exception) {
            $this->assertMessageSafe($exception);
        }
    }

    public function testMalformedListResponses(): void
    {
        foreach ([
            '{}',
            '{"_embedded":[]}',
            '{"_embedded":{}}',
            '{"_embedded":{"tokens":{}}}',
            '{"_embedded":{"tokens":["' . self::HREF . '"]}}',
            '{"_embedded":{"tokens":[{"tokenId":"9876543210123456789"}]}}',
        ] as $raw) {
            try {
                WpAccessMapping::mapTokenListResponse($raw, []);
                $this->fail('Expected MessageException.');
            } catch (MessageException $exception) {
                $this->assertMessageSafe($exception);
            }
        }
    }

    private function assertMessageSafe(MessageException $exception): void
    {
        $this->assertSame('Invalid WP Access token response.', $exception->getMessage());
        $this->assertNull($exception->rawResponse);
        $this->assertNull($exception->getPrevious());
    }

    private function assertSensitiveFieldsAbsent(object $token): void
    {
        $exported = json_encode(get_object_vars($token));
        foreach (['4444', 'Synthetic Holder', '444433', 'credit', 'Synthetic Street', 'update'] as $value) {
            $this->assertStringNotContainsString($value, $exported);
        }
    }
}
