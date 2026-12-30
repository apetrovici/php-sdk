<?php

namespace GlobalPayments\Api\Utils;

use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Enums\ServiceEndpoints;
use GlobalPayments\Api\Entities\Exceptions\ArgumentException;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;

class WpAccessTokenLinkValidator
{
    public const MAX_LENGTH = 1024;
    private const PREFIX = '/tokens/';

    public static function relativeTarget(string $link, string $serviceUrl, WpAccessConfig $config): string
    {
        $expectedOrigin = self::expectedOrigin($serviceUrl, $config);
        if ($link === '' || strlen($link) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f\\\\]/', $link)) {
            throw new ArgumentException('Invalid WP Access token link.');
        }
        $parts = parse_url($link);
        if ($parts === false || isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['query']) || isset($parts['fragment']) ||
            strpos($link, '?') !== false || strpos($link, '#') !== false) {
            throw new ArgumentException('Invalid WP Access token link.');
        }
        if (substr($link, 0, 1) === '/') {
            if (substr($link, 0, 2) === '//' || isset($parts['host']) || isset($parts['scheme'])) {
                throw new ArgumentException('Invalid WP Access token link origin.');
            }
        } else {
            if (!isset($parts['scheme'], $parts['host'])) {
                throw new ArgumentException('Invalid WP Access token link origin.');
            }
            $origin = $parts['scheme'] . '://' . $parts['host'] .
                (isset($parts['port']) ? ':' . $parts['port'] : '');
            if (self::origin($origin) !== $expectedOrigin) {
                throw new ArgumentException('WP Access token link origin does not match the environment.');
            }
        }
        $path = $parts['path'] ?? '';
        if (strpos($path, self::PREFIX) !== 0) {
            throw new ArgumentException('WP Access token link has an incorrect operation path.');
        }
        self::assertSegment(substr($path, strlen(self::PREFIX)));
        return $path;
    }

    public static function linkDataTarget(string $linkData, string $serviceUrl, WpAccessConfig $config): string
    {
        self::expectedOrigin($serviceUrl, $config);
        if ($linkData === '' || strlen($linkData) > self::MAX_LENGTH) {
            throw new ArgumentException('Invalid WP Access token link data.');
        }
        self::assertSegment($linkData);
        return self::PREFIX . $linkData;
    }

    private static function assertSegment(string $segment): void
    {
        if ($segment === '' ||
            !preg_match("/\A(?:[A-Za-z0-9._~!\$&'()*+,;=:@-]|%[A-Fa-f0-9]{2})+\z/D", $segment)) {
            throw new ArgumentException('Invalid WP Access token link data.');
        }
        $decoded = rawurldecode($segment);
        if (!mb_check_encoding($decoded, 'UTF-8') || in_array($decoded, ['.', '..'], true) ||
            preg_match('/[\x00-\x20\x7f\\\\\/%?#]/', $decoded)) {
            throw new ArgumentException('Unsafe WP Access token link data.');
        }
    }

    private static function expectedOrigin(string $serviceUrl, WpAccessConfig $config): string
    {
        if ($config->environment === Environment::TEST) {
            $expected = ServiceEndpoints::ACCESS_WORLDPAY_TEST;
        } elseif ($config->environment === Environment::PRODUCTION) {
            $expected = ServiceEndpoints::ACCESS_WORLDPAY_PRODUCTION;
        } else {
            throw new ArgumentException('A valid environment is required for WP Access token links.');
        }
        $expectedOrigin = self::origin($expected);
        if (self::origin($serviceUrl) !== $expectedOrigin) {
            throw new ArgumentException('WP Access token links require the official environment origin.');
        }
        return $expectedOrigin;
    }

    private static function origin(string $url): string
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw new ArgumentException('Invalid WP Access token link origin.');
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) ||
            strtolower($parts['scheme']) !== 'https' || isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['query']) || isset($parts['fragment']) ||
            (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')) {
            throw new ArgumentException('WP Access token links require an HTTPS origin without a path.');
        }
        return 'https://' . strtolower($parts['host']) . ':' . ($parts['port'] ?? 443);
    }
}
