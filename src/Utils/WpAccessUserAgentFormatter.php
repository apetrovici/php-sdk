<?php

namespace GlobalPayments\Api\Utils;

use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\WpAccess\WpAccessUserAgent;

/**
 * Builds the WP Access `User-Agent` header value (PLUG-3916).
 *
 * Format (parts in brackets are omitted when not configured):
 *
 *     [platform] [(host)] [plugin] PHP/<runtime> [cms] [integrationType] <Try|Live> (php;version=<sdk>)
 *
 * When no platform is configured, `(host)` follows `PHP/<runtime>` so the
 * header never starts with a comment. Supplied values are cleaned to RFC 9110
 * token characters and truncated; formatting never throws and keeps no state.
 */
class WpAccessUserAgentFormatter
{
    /** Maximum length of one merchant-supplied segment, including `name/version` or `(host)`. */
    private const MAX_SEGMENT_LENGTH = 64;

    /** Defensive maximum header length; optional segments are dropped to fit. */
    private const MAX_HEADER_LENGTH = 512;

    public static function format(
        ?WpAccessUserAgent $userAgent,
        string $environment,
        string $runtimeVersion,
        string $sdkVersion
    ): string {
        $platform = null;
        $host = null;
        $plugin = null;
        $cms = null;
        $integrationType = null;
        if ($userAgent !== null) {
            $platform = self::product($userAgent->platformName, $userAgent->platformVersion);
            $host = self::hostSegment($userAgent->storeUrl);
            $plugin = self::product($userAgent->pluginName, $userAgent->pluginVersion);
            $cms = self::product($userAgent->cmsName, $userAgent->cmsVersion);
            $integrationType = self::truncate(self::clean($userAgent->integrationType));
        }

        $runtime = self::clean($runtimeVersion);
        $language = $runtime === null ? 'PHP' : 'PHP/' . $runtime;
        $environmentLabel = $environment === Environment::PRODUCTION ? 'Live' : 'Try';
        $sdk = '(php;version=' . (string) self::clean($sdkVersion) . ')';

        // Each entry: [segment, optional]. Optional segments may be dropped to fit MAX_HEADER_LENGTH.
        $segments = [];
        if ($platform !== null) {
            $segments[] = [$platform, true];
            if ($host !== null) {
                $segments[] = [$host, true];
            }
        }
        if ($plugin !== null) {
            $segments[] = [$plugin, true];
        }
        $segments[] = [$language, false];
        if ($platform === null && $host !== null) {
            $segments[] = [$host, true];
        }
        if ($cms !== null) {
            $segments[] = [$cms, true];
        }
        if ($integrationType !== null) {
            $segments[] = [$integrationType, true];
        }
        $segments[] = [$environmentLabel, false];
        $segments[] = [$sdk, false];

        while (strlen(self::join($segments)) > self::MAX_HEADER_LENGTH) {
            $removed = false;
            for ($i = count($segments) - 1; $i >= 0; $i--) {
                if ($segments[$i][1]) {
                    array_splice($segments, $i, 1);
                    $removed = true;
                    break;
                }
            }
            if (!$removed) {
                break;
            }
        }

        return self::join($segments);
    }

    /**
     * Returns the lowercase ASCII host of a store URL or bare host, or null
     * when it cannot be safely determined. Scheme, user info, port, path,
     * query and fragment are never returned.
     */
    public static function storeHost(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }
        $input = trim($input);
        if ($input === '' || self::containsControlCharacters($input)) {
            return null;
        }
        if (strpos($input, '://') === false && strpos($input, '//') !== 0) {
            $input = '//' . $input;
        }

        $host = parse_url($input, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }
        if (substr($host, -1) === '.') {
            $host = substr($host, 0, -1);
        }
        if (preg_match('/[^\x00-\x7F]/', $host)) {
            if (!function_exists('idn_to_ascii')) {
                return null;
            }
            $host = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($host === false) {
                return null;
            }
        }
        $host = strtolower($host);
        if ($host === '') {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $host;
        }
        if (preg_match('/^[0-9.]+$/', $host)) {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return null;
        }

        return $host;
    }

    /**
     * True when the value contains a C0 control character (including tab) or DEL.
     */
    public static function containsControlCharacters(string $value): bool
    {
        return (bool) preg_match('/[\x00-\x1F\x7F]/', $value);
    }

    /**
     * Trims the value, replaces each run of non RFC 9110 token characters
     * with one `-`, and strips leading and trailing `-`. Returns null when
     * nothing remains.
     */
    private static function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = preg_replace('/[^!#$%&\'*+\-.^_`|~0-9A-Za-z]+/', '-', trim($value));
        $value = trim((string) $value, '-');

        return $value === '' ? null : $value;
    }

    private static function product(?string $name, ?string $version): ?string
    {
        $name = self::clean($name);
        if ($name === null) {
            return null;
        }
        $version = self::clean($version);

        return self::truncate($version === null ? $name : $name . '/' . $version);
    }

    private static function hostSegment(?string $storeUrl): ?string
    {
        $host = self::storeHost($storeUrl);
        if ($host === null) {
            return null;
        }
        $host = self::truncate($host, self::MAX_SEGMENT_LENGTH - 2);

        return $host === null ? null : '(' . $host . ')';
    }

    private static function truncate(?string $value, int $max = self::MAX_SEGMENT_LENGTH): ?string
    {
        if ($value === null || strlen($value) <= $max) {
            return $value;
        }
        $value = rtrim(substr($value, 0, $max), '/.-');

        return $value === '' ? null : $value;
    }

    /**
     * @param array<int, array{0: string, 1: bool}> $segments
     */
    private static function join(array $segments): string
    {
        return implode(' ', array_column($segments, 0));
    }
}
