<?php

namespace GlobalPayments\Api\Utils;

use GlobalPayments\Api\Builders\WpAccessRefundBuilder;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Enums\ServiceEndpoints;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;

class WpAccessRefundLinkValidator
{
    public static function relativeTarget(
        string $link,
        string $serviceUrl,
        WpAccessConfig $config,
        string $operation
    ): string {
        if ($config->environment === Environment::TEST) {
            $expected = ServiceEndpoints::ACCESS_WORLDPAY_TEST;
        } elseif ($config->environment === Environment::PRODUCTION) {
            $expected = ServiceEndpoints::ACCESS_WORLDPAY_PRODUCTION;
        } else {
            throw new ArgumentException('A valid environment is required for WP Access refund.');
        }
        $expectedOrigin = self::origin($expected);
        if (self::origin($serviceUrl) !== $expectedOrigin) {
            throw new ArgumentException('WP Access refund requires the official environment origin.');
        }
        if ($link === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $link)) {
            throw new ArgumentException('Invalid WP Access refund link.');
        }
        $parts = parse_url($link);
        if ($parts === false || isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['query']) || isset($parts['fragment'])) {
            throw new ArgumentException('Invalid WP Access refund link.');
        }
        if (substr($link, 0, 1) === '/') {
            if (substr($link, 0, 2) === '//' || isset($parts['host']) || isset($parts['scheme'])) {
                throw new ArgumentException('Invalid WP Access refund link origin.');
            }
        } else {
            if (!isset($parts['scheme'], $parts['host'])) {
                throw new ArgumentException('Invalid WP Access refund link origin.');
            }
            $origin = $parts['scheme'] . '://' . $parts['host'] .
                (isset($parts['port']) ? ':' . $parts['port'] : '');
            if (self::origin($origin) !== $expectedOrigin) {
                throw new ArgumentException('WP Access refund link origin does not match the environment.');
            }
        }
        $path = $parts['path'] ?? '';
        if ($operation === WpAccessRefundBuilder::FULL) {
            $prefix = '/payments/settlements/refunds/full/';
        } elseif ($operation === WpAccessRefundBuilder::PARTIAL) {
            $prefix = '/payments/settlements/refunds/partials/';
        } else {
            throw new ArgumentException('Unsupported WP Access refund operation.');
        }
        if (strpos($path, $prefix) !== 0) {
            throw new ArgumentException('WP Access refund link has an incorrect operation path.');
        }
        $segment = substr($path, strlen($prefix));
        if ($segment === '' ||
            !preg_match("/\A(?:[A-Za-z0-9._~!\$&'()*+,;=:@-]|%[A-Fa-f0-9]{2})+\z/D", $segment)) {
            throw new ArgumentException('Invalid WP Access refund link data.');
        }
        $decoded = rawurldecode($segment);
        if (!mb_check_encoding($decoded, 'UTF-8') || in_array($decoded, ['.', '..'], true) ||
            preg_match('/[\x00-\x20\x7f\\\\\/%?#]/', $decoded)) {
            throw new ArgumentException('Unsafe WP Access refund link data.');
        }
        return $path;
    }

    private static function origin(string $url): string
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw new ArgumentException('Invalid WP Access refund origin.');
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) ||
            strtolower($parts['scheme']) !== 'https' || isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['query']) || isset($parts['fragment']) ||
            (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')) {
            throw new ArgumentException('WP Access refund requires an HTTPS origin without a path.');
        }
        return 'https://' . strtolower($parts['host']) . ':' . ($parts['port'] ?? 443);
    }
}
