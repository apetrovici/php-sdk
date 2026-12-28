<?php

namespace GlobalPayments\Api\Tests\Unit\Mapping;

use GlobalPayments\Api\Entities\Exceptions\MessageException;
use GlobalPayments\Api\Mapping\WpAccessMapping;
use PHPUnit\Framework\TestCase;

class WpAccessRefundMappingTest extends TestCase
{
    public function testEmptyAndObjectResponsesAreAccepted(): void
    {
        foreach (['', '{}'] as $body) {
            $result = WpAccessMapping::mapRefundResponse($body, ['wp-correlationid' => 'example']);
            $this->assertSame(202, $result->httpStatusCode);
            $this->assertNull($result->transactionId);
            $this->assertNull($result->commandId);
            $this->assertNull($result->links);
            $this->assertSame('example', $result->responseHeaders['wp-correlationid']);
        }
    }

    public function testReturnedIdsAndLinksArePreserved(): void
    {
        $body = '{"paymentId":"p","commandId":"c","_links":{' .
            '"curies":[{"name":"cardPayments","href":"example"}],' .
            '"unknown:relation":{"href":"/example"}}}';
        $result = WpAccessMapping::mapRefundResponse($body, []);
        $this->assertSame('p', $result->transactionId);
        $this->assertSame('c', $result->commandId);
        $this->assertSame('cardPayments', $result->links['curies'][0]['name']);
        $this->assertSame('/example', $result->links['unknown:relation']['href']);
        $this->assertNull($result->responseCode);
    }

    public function testMalformedAndWrongTypeResponsesRetainRawBody(): void
    {
        foreach ([' ', '{', '[]', 'null', '{"paymentId":null}', '{"paymentId":1}',
            '{"commandId":[]}', '{"_links":[]}', '{"_links":null}'] as $body) {
            try {
                WpAccessMapping::mapRefundResponse($body, []);
                $this->fail('Invalid refund response was mapped.');
            } catch (MessageException $exception) {
                $this->assertSame($body, $exception->rawResponse);
                $this->assertStringContainsString('202', $exception->getMessage());
            }
        }
    }
}
