<?php

namespace GlobalPayments\Api\ServiceConfigs\Gateways;

use GlobalPayments\Api\ConfiguredServices;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Enums\GatewayProvider;
use GlobalPayments\Api\Entities\Enums\ServiceEndpoints;
use GlobalPayments\Api\Entities\Exceptions\ConfigurationException;
use GlobalPayments\Api\Entities\WpAccess\WpAccessUserAgent;
use GlobalPayments\Api\Gateways\WpAccessConnector;

/**
 * Service configuration for the WP Access connector.
 */
class WpAccessConfig extends GatewayConfig
{
    /**
     * @var string API Auth user name.
     */
    public ?string $username = null;

    /**
     * @var string API Auth password.
     */
    public ?string $password = null;

    /** Authenticated pagination sends credentials to the configured custom HTTPS origin. */
    public bool $allowCustomOriginPagination = false;

    /**
     * Optional integration metadata for the WP Access `User-Agent` header.
     * The connector takes a snapshot when it is configured; call
     * `ServicesContainer::configureService()` again after changing it.
     */
    public ?WpAccessUserAgent $userAgent = null;

    public function __construct()
    {
        $this->gatewayProvider = GatewayProvider::WP_ACCESS;
    }

    public function configureContainer(ConfiguredServices $services)
    {
        if (empty($this->serviceUrl)) {
            $this->serviceUrl = $this->resolveServiceUrl();
        }

        $gateway = new WpAccessConnector($this);
        $gateway->requestLogger = $this->requestLogger;
        $gateway->webProxy = $this->webProxy;
        $gateway->dynamicHeaders = $this->dynamicHeaders;
        $gateway->environment = $this->environment;
        $gateway->timeout = $this->timeout;
        $gateway->serviceUrl = $this->serviceUrl;

        $services->gatewayConnector = $gateway;
        $services->reportingService = $gateway;
    }

    public function resolveServiceUrl(): string
    {
        if (!empty($this->serviceUrl)) {
            return $this->serviceUrl;
        }

        return ($this->environment === Environment::PRODUCTION)
            ? ServiceEndpoints::ACCESS_WORLDPAY_PRODUCTION
            : ServiceEndpoints::ACCESS_WORLDPAY_TEST;
    }

    public function validate(): void
    {
        $this->validated = false;

        if ($this->environment !== Environment::TEST &&
            $this->environment !== Environment::PRODUCTION) {
            throw new ConfigurationException(
                'Environment must be either TEST or PRODUCTION for WP Access.'
            );
        }

        if (empty($this->username) || empty($this->password)) {
            throw new ConfigurationException(
                'WP Access requires both username and password (HTTP Basic Auth credentials).'
            );
        }

        if ($this->userAgent !== null) {
            $invalidFields = $this->userAgent->validate();
            if (!empty($invalidFields)) {
                throw new ConfigurationException(
                    'WP Access userAgent.' . $invalidFields[0] . ' must not contain control characters.'
                );
            }
        }
        parent::validate();
    }
}
