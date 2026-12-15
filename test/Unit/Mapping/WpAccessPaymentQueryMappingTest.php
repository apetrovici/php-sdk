<?php

namespace GlobalPayments\Api\Tests\Unit\Mapping;

use GlobalPayments\Api\Entities\Exceptions\MessageException;
use GlobalPayments\Api\Mapping\WpAccessMapping;
use PHPUnit\Framework\TestCase;

class WpAccessPaymentQueryMappingTest extends TestCase
{
    public function testMapsEmptyAndMultiplePaymentsWithoutSelectingOne(): void
    {
        $empty = WpAccessMapping::mapPaymentQueryPage('{"_embedded":{"payments":[]},"_links":{}}', [], false);
        $this->assertSame([], $empty->payments);
        $page = WpAccessMapping::mapPaymentQueryPage(
            '{"_embedded":{"payments":[{"lastEvent":"futureEvent","transactionReference":"ref"},{}]},' .
            '"_links":{"next":{"href":"/paymentQueries/payments?cursor=abc"}}}',
            ['wp-correlationid' => 'test'], false
        );
        $this->assertCount(2, $page->payments);
        $this->assertSame('futureEvent', $page->payments[0]->transactionStatus);
        $this->assertNull($page->payments[1]->lastEvent);
        $this->assertSame('/paymentQueries/payments?cursor=abc', $page->nextLink);
        $this->assertSame('test', $page->responseHeaders['wp-correlationid']);
    }

    public function testPreservesArchiveLinksAtBothLocations(): void
    {
        $page = WpAccessMapping::mapPaymentQueryPage(
            '{"_links":{"payments:root":{"href":"root"}},"_embedded":{"payments":[' .
            '{"_links":{"payments:item":{"href":"item"}}},{"lastEvent":"Refused"}]}}', [], true
        );
        $this->assertSame('root', $page->links['payments:root']['href']);
        $this->assertSame('item', $page->payments[0]->links['payments:item']['href']);
        $this->assertNull($page->payments[1]->links);
        $this->assertNull($page->nextLink);
    }

    public function testPreservesUnknownEventsAndExactAmounts(): void
    {
        foreach (['JPY' => '1234', 'GBP' => '12.34', 'KWD' => '1.234'] as $currency => $amount) {
            $raw = '{"value":{"amount":1234,"currency":"' . $currency . '"},' .
                '"events":[{"eventName":"newEvent","extra":{"value":"kept"}}]}';
            $result = WpAccessMapping::mapPaymentQueryDetail($raw, []);
            $this->assertSame($amount, $result->amount);
            $this->assertSame('kept', $result->events[0]['extra']['value']);
        }
        $unknown = WpAccessMapping::mapPaymentQueryDetail('{"value":{"amount":1234,"currency":"ZZZ"}}', []);
        $this->assertNull($unknown->amount);
        $this->assertSame(1234, $unknown->amountMinorUnits);
    }

    public function testMalformedResponseRetainsRawBody(): void
    {
        try {
            WpAccessMapping::mapPaymentQueryPage('{"_embedded":{}}', [], false);
            $this->fail('Malformed response accepted.');
        } catch (MessageException $exception) {
            $this->assertSame('{"_embedded":{}}', $exception->rawResponse);
        }

    }

    public function testLinksRemainInTheirActualLocations(): void
    {
        foreach ([
            ['{"_links":{"root":{"href":"root"}},"_embedded":{"payments":[{}]}}', true, false],
            ['{"_embedded":{"payments":[{"_links":{"item":{"href":"item"}}}]}}', false, true],
            ['{"_embedded":{"payments":[{}]}}', false, false],
        ] as $case) {
            $page = WpAccessMapping::mapPaymentQueryPage($case[0], [], true);
            $this->assertSame($case[1], $page->links !== null);
            $this->assertSame($case[2], $page->payments[0]->links !== null);
        }
    }
}
