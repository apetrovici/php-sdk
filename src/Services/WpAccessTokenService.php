<?php

namespace GlobalPayments\Api\Services;

use GlobalPayments\Api\Builders\WpAccessTokenBuilder;

class WpAccessTokenService
{
    public static function listByNamespace(?string $namespace): WpAccessTokenBuilder
    {
        return new WpAccessTokenBuilder(WpAccessTokenBuilder::LIST, WpAccessTokenBuilder::NAMESPACE, $namespace);
    }

    public static function retrieve(?string $tokenHref): WpAccessTokenBuilder
    {
        return new WpAccessTokenBuilder(WpAccessTokenBuilder::RETRIEVE, WpAccessTokenBuilder::HREF, $tokenHref);
    }

    public static function retrieveByLinkData(?string $linkData): WpAccessTokenBuilder
    {
        return new WpAccessTokenBuilder(WpAccessTokenBuilder::RETRIEVE, WpAccessTokenBuilder::LINK_DATA, $linkData);
    }

    public static function delete(?string $tokenHref): WpAccessTokenBuilder
    {
        return new WpAccessTokenBuilder(WpAccessTokenBuilder::DELETE, WpAccessTokenBuilder::HREF, $tokenHref);
    }

    public static function deleteByLinkData(?string $linkData): WpAccessTokenBuilder
    {
        return new WpAccessTokenBuilder(WpAccessTokenBuilder::DELETE, WpAccessTokenBuilder::LINK_DATA, $linkData);
    }
}
