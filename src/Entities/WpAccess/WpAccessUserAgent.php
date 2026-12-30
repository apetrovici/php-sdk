<?php

namespace GlobalPayments\Api\Entities\WpAccess;

use GlobalPayments\Api\Utils\WpAccessUserAgentFormatter;

/**
 * Optional integration metadata sent in the WP Access `User-Agent` header.
 *
 * Every field is optional. Each configured WP Access connector takes its own
 * snapshot of these values when it is created; changing them afterwards
 * requires `ServicesContainer::configureService()` again.
 *
 * Values are cleaned and truncated when the header is built. Control
 * characters are rejected by `validate()` (and `WpAccessConfig::validate()`).
 */
class WpAccessUserAgent
{
    /**
     * @var string|null Platform name, e.g. `PrestaShop` or `WooCommerce`.
     */
    public ?string $platformName = null;

    /**
     * @var string|null Platform version, e.g. `8.1.0`. Ignored without a platform name.
     */
    public ?string $platformVersion = null;

    /**
     * @var string|null Store URL or bare host, e.g. `https://shop.example.com`. Only the host is sent.
     */
    public ?string $storeUrl = null;

    /**
     * @var string|null Plugin name, e.g. `gp-prestashop`.
     */
    public ?string $pluginName = null;

    /**
     * @var string|null Plugin version, e.g. `1.0.0`. Ignored without a plugin name.
     */
    public ?string $pluginVersion = null;

    /**
     * @var string|null CMS name (free text), e.g. `WordPress` or `PrestaShop`.
     */
    public ?string $cmsName = null;

    /**
     * @var string|null CMS version, e.g. `6.5.3`. Ignored without a CMS name.
     */
    public ?string $cmsVersion = null;

    /**
     * @var string|null Integration type (free text), e.g. `Onsite` or `Offsite`.
     */
    public ?string $integrationType = null;

    /**
     * Returns the names of the fields that contain a C0 control character
     * (including tab) or DEL. Field values are never included.
     *
     * @return string[]
     */
    public function validate(): array
    {
        $errors = [];
        foreach ([
            'platformName' => $this->platformName,
            'platformVersion' => $this->platformVersion,
            'storeUrl' => $this->storeUrl,
            'pluginName' => $this->pluginName,
            'pluginVersion' => $this->pluginVersion,
            'cmsName' => $this->cmsName,
            'cmsVersion' => $this->cmsVersion,
            'integrationType' => $this->integrationType,
        ] as $field => $value) {
            if ($value !== null && WpAccessUserAgentFormatter::containsControlCharacters($value)) {
                $errors[] = $field;
            }
        }

        return $errors;
    }
}
