<?php

namespace GlobalPayments\Api\Entities\WpAccess;

/**
 * A WP Access Tokens v3 token. Only non-sensitive metadata is mapped; card
 * numbers, cardholder names, billing addresses and BINs are never exposed.
 * Token hrefs are sensitive references and must be protected by the caller.
 */
class WpAccessToken
{
    public ?string $tokenId = null;
    public ?string $tokenHref = null;
    public ?string $tokenType = null;
    public ?string $tokenLinkHref = null;
    public ?string $description = null;
    public ?string $tokenExpiryDateTime = null;
    public ?string $namespace = null;
    public ?string $paymentInstrumentType = null;
    public ?string $brand = null;
    public ?string $last4Digits = null;
    public ?string $networkType = null;
    /** Card expiry; mapped for `card/masked` only. */
    public ?int $cardExpiryMonth = null;
    public ?int $cardExpiryYear = null;
    /** Network-token expiry; mapped for `card/network` and `card/network+masked` only. */
    public ?int $networkTokenExpiryMonth = null;
    public ?int $networkTokenExpiryYear = null;
    public ?array $responseHeaders = null;
}
