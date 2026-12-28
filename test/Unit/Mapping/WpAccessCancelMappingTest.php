<?php

namespace GlobalPayments\Api\Tests\Unit\Mapping;

use GlobalPayments\Api\Entities\Exceptions\MessageException;
use GlobalPayments\Api\Mapping\WpAccessMapping;
use PHPUnit\Framework\TestCase;

class WpAccessCancelMappingTest extends TestCase
{
    public function testEmptyAndObjectResponsesAreAccepted(): void
    {
        foreach (['', '{}', '{"paymentId":"not-declared","commandId":"not-declared"}'] as $body) {
            $result = WpAccessMapping::mapCancelResponse($body, ['wp-correlationid' => 'example']);
            $this->assertSame(202, $result->httpStatusCode);
            $this->assertNull($result->transactionId);
            $this->assertNull($result->commandId);
            $this->assertNull($result->links);
            $this->assertNull($result->responseCode);
            $this->assertSame('example', $result->responseHeaders['wp-correlationid']);
        }
    }

    public function testReturnedLinksAndCuriesArePreserved(): void
    {
        $body = '{"_links":{"curies":[{"name":"cardPayments","href":"example"}],' .
            '"unknown:relation":{"href":"/example"}}}';
        $result = WpAccessMapping::mapCancelResponse($body, []);
        $this->assertSame('cardPayments', $result->links['curies'][0]['name']);
        $this->assertSame('/example', $result->links['unknown:relation']['href']);
    }

    public function testMalformedAndWrongTypeResponsesRetainRawBody(): void
    {
        foreach ([' ', '{', '[]', 'null', '{"_links":[]}', '{"_links":null}'] as $body) {
            try {
                WpAccessMapping::mapCancelResponse($body, []);
                $this->fail('Invalid cancellation response was mapped.');
            } catch (MessageException $exception) {
                $this->assertSame($body, $exception->rawResponse);
                $this->assertStringContainsString('202', $exception->getMessage());
            }
        }
    }
}
