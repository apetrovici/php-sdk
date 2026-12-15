<?php

namespace GlobalPayments\Api\Utils;

use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Enums\ServiceEndpoints;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;

class WpAccessNextLinkValidator
{
    public static function relativeTarget(string $link, string $serviceUrl, WpAccessConfig $config): string
    {
        $origin = self::parseOrigin($serviceUrl);
        if ($config->environment === Environment::PRODUCTION) {
            $expected = self::parseOrigin(ServiceEndpoints::ACCESS_WORLDPAY_PRODUCTION);
        } elseif ($config->environment === Environment::TEST) {
            $expected = self::parseOrigin(ServiceEndpoints::ACCESS_WORLDPAY_TEST);
        } else {
            throw new ArgumentException('A valid environment is required for pagination.');
        }
        if ($origin !== $expected && !$config->allowCustomOriginPagination) {
            throw new ArgumentException('Custom-origin pagination requires explicit opt-in.');
        }
        if ($origin !== $expected && in_array(
            $origin,
            [self::parseOrigin(ServiceEndpoints::ACCESS_WORLDPAY_TEST),
                self::parseOrigin(ServiceEndpoints::ACCESS_WORLDPAY_PRODUCTION)],
            true
        )) {
            throw new ArgumentException('The pagination origin does not match the selected environment.');
        }
        if ($link === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $link) || strpos($link, '#') !== false) {
            throw new ArgumentException('Invalid nextLink.');
        }
        if (substr($link, 0, 1) === '/') {
            if (substr($link, 0, 2) === '//') {
                throw new ArgumentException('Invalid nextLink origin.');
            }
            $target = $link;
        } else {
            $parts = parse_url($link);
            if ($parts === false || !isset($parts['scheme'], $parts['host']) ||
                isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
                throw new ArgumentException('Invalid nextLink origin.');
            }
            $linkOrigin = self::parseOrigin($parts['scheme'] . '://' . $parts['host'] .
                (isset($parts['port']) ? ':' . $parts['port'] : ''));
            if ($linkOrigin !== $origin) {
                throw new ArgumentException('nextLink origin does not match the configured origin.');
            }
            $target = $parts['path'] ?? '';
            if (array_key_exists('query', $parts)) {
                $target .= '?' . $parts['query'];
            }
        }
        $path = explode('?', $target, 2)[0];
        if ($path !== '/paymentQueries/payments') {
            throw new ArgumentException('nextLink path is not a payment-query pagination path.');
        }
        return $target;
    }

    private static function parseOrigin(string $url): string
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw new ArgumentException('Invalid pagination origin.');
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) ||
            strtolower($parts['scheme']) !== 'https' || isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['query']) || isset($parts['fragment']) ||
            (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')) {
            throw new ArgumentException('Pagination requires an HTTPS origin without a path prefix.');
        }
        $host = strtolower($parts['host']);
        if ($host === '' || substr($host, -1) === '.') {
            throw new ArgumentException('Invalid pagination origin host.');
        }
        return 'https://' . $host . ':' . ($parts['port'] ?? 443);
    }
}
