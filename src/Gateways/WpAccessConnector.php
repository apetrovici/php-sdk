<?php

namespace GlobalPayments\Api\Gateways;

use GlobalPayments\Api\Builders\AuthorizationBuilder;
use GlobalPayments\Api\Builders\BaseBuilder;
use GlobalPayments\Api\Builders\ManagementBuilder;
use GlobalPayments\Api\Builders\ReportBuilder;
use GlobalPayments\Api\Builders\WpAccessCaptureBuilder;
use GlobalPayments\Api\Builders\WpAccessPaymentQueryBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\RequestBuilderFactory;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessCaptureRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessPaymentQueryRequestBuilder;
use GlobalPayments\Api\Entities\WpAccessRequest;
use GlobalPayments\Api\Entities\Enums\GatewayProvider;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\Exceptions\GatewayException;
use GlobalPayments\Api\Mapping\WpAccessMapping;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\ReleaseVersionUtils;
use GlobalPayments\Api\Utils\WpAccessCaptureLinkValidator;
use GlobalPayments\Api\Utils\WpAccessNextLinkValidator;

/**
 * WP Access RestGateway connector.
 *
 * Implements the standard SDK payment-gateway contract and the Access
 * capability/transport interfaces so that Access request builders can be
 * registered against `GatewayProvider::WP_ACCESS` and dispatched through the
 * standard `RequestBuilderFactory` pipeline (`processBuilderRequest()`).
 *
 * The legacy `IPaymentGateway` methods remain unsupported. HPP creation,
 * payment queries and capture use the Access-specific builder dispatch.
 */
class WpAccessConnector extends RestGateway implements IPaymentGateway, IAccessCapabilities, IAccessRequestGateway
{
    /**
     * Transaction types this connector actually supports via the legacy
     * `IPaymentGateway` surface.
     *
     * This set is intentionally empty: `IPaymentGateway` operations
     * (authorization, management, reporting, hosted serialization) are not
     * delivered by this connector. Access-specific operations use the
     * `processBuilderRequest()` seam instead.
     *
     * @var int[]
     */
    private const SUPPORTED_TRANSACTION_TYPES = [];

    /**
     * Payment method types this connector actually supports.
     *
     * @var int[]
     */
    private const SUPPORTED_PAYMENT_METHOD_TYPES = [];

    private WpAccessConfig $config;

    public function __construct(WpAccessConfig $config)
    {
        parent::__construct();
        $this->config = $config;

        $this->contentType = 'application/vnd.worldpay.payment_pages-v1.hal+json';
        $this->headers['Accept'] = 'application/vnd.worldpay.payment_pages-v1.hal+json';
        $this->headers['Authorization'] = 'Basic ' . base64_encode($config->username . ':' . $config->password);
        // User-Agent identifies this SDK to Access (AC1-op: optional header),
        // following the same value convention as GpApiConnector's x-gp-sdk
        // header. A caller-supplied value via
        // AccessHppCreateTransactionBuilder::withUserAgent() overrides this
        // default per request in processBuilderRequest().
        $this->headers['User-Agent'] = 'php;version=' . ReleaseVersionUtils::getReleaseVersion();
    }

    public function supportsTransactionType(int $transactionType): bool
    {
        return in_array($transactionType, self::SUPPORTED_TRANSACTION_TYPES, true);
    }

    public function supportsPaymentMethod(?int $paymentMethodType): bool
    {
        if ($paymentMethodType === null) {
            return false;
        }

        return in_array($paymentMethodType, self::SUPPORTED_PAYMENT_METHOD_TYPES, true);
    }

    public function supportsOpenBanking(): bool
    {
        return false;
    }

    public function processAuthorization(AuthorizationBuilder $builder)
    {
        throw new UnsupportedTransactionException(
            'WP Access does not support authorization requests through this method.'
        );
    }

    public function manageTransaction(ManagementBuilder $builder)
    {
        // With an empty SUPPORTED_TRANSACTION_TYPES set, this always rejects.
        $this->assertSupportedManagementType($builder);

        throw new UnsupportedTransactionException(
            'WP Access management transaction processing is not implemented in this connector.'
        );
    }

    public function processReport(ReportBuilder $builder)
    {
        throw new UnsupportedTransactionException(
            'WP Access does not support reporting requests in this connector.'
        );
    }

    public function serializeRequest(AuthorizationBuilder $builder)
    {
        throw new UnsupportedTransactionException(
            'WP Access hosted-payment serialization is not implemented in this connector.'
        );
    }

    /**
     * Extension seam for direct, pre-built `WpAccessRequest` execution.
     *
     * This does not perform request-builder lookup; callers that want the
     * standard builder pipeline must use `processBuilderRequest()` instead.
     * This seam does not send any request by itself in this revision; no
     * caller currently constructs a `WpAccessRequest` directly for a
     * supported operation.
     *
     * @param WpAccessRequest $request
     *
     * @return mixed
     */
    public function executeRequest(WpAccessRequest $request): mixed
    {
        throw new UnsupportedTransactionException(
            'Direct WpAccessRequest execution is not implemented in this connector. '
            . 'Use the Access-specific fluent builders instead.'
        );
    }

    /**
     * Dispatches an Access-specific fluent builder (e.g.
     * `AccessHppCreateTransactionBuilder`) through the standard
     * `RequestBuilderFactory` pipeline for `GatewayProvider::WP_ACCESS`.
     *
     * @param BaseBuilder $builder
     *
     * @return mixed
     */
    public function processBuilderRequest(BaseBuilder $builder): mixed
    {
        $factory = new RequestBuilderFactory();
        $requestBuilder = $factory->getRequestBuilder($builder, GatewayProvider::WP_ACCESS);

        if ($requestBuilder === null) {
            throw new UnsupportedTransactionException(
                'WP Access does not support this request; no request builder is registered for it.'
            );
        }

        /** @var WpAccessRequest $request */
        $request = $requestBuilder->buildRequest($builder, $this->config);

        $request->validate();
        $headers = $this->headers;
        $dynamicHeaders = $this->dynamicHeaders;
        $contentType = $this->contentType;
        $serviceUrl = $this->serviceUrl;
        $secureWpQuery = $this->secureWpQuery;
        $secureWpCapture = $this->secureWpCapture;
        try {
            if ($builder instanceof WpAccessPaymentQueryBuilder) {
                if ($builder->getMode() === WpAccessPaymentQueryBuilder::NEXT) {
                    $request->endpoint = WpAccessNextLinkValidator::relativeTarget(
                        $builder->getValue(),
                        $this->serviceUrl,
                        $this->config
                    );
                    $this->serviceUrl = rtrim($this->serviceUrl, '/');
                    $request->validate();
                }
                foreach (array_keys($this->headers) as $name) {
                    if (in_array(strtolower($name), [
                        'wp-correlationid', 'wp-correlation-id', 'host', 'authorization', 'accept', 'content-type'
                    ], true)) {
                        unset($this->headers[$name]);
                    }
                }
                $this->headers['Authorization'] = 'Basic ' .
                    base64_encode($this->config->username . ':' . $this->config->password);
                foreach (array_keys($this->dynamicHeaders) as $name) {
                    if (in_array(strtolower($name), [
                        'wp-correlationid', 'wp-correlation-id', 'authorization', 'accept', 'content-type', 'host'
                    ], true)) {
                        unset($this->dynamicHeaders[$name]);
                    }
                }
                $this->contentType = WpAccessPaymentQueryRequestBuilder::MEDIA_TYPE;
                $this->secureWpQuery = true;
                $this->secureWpCapture = false;
            } elseif ($builder instanceof WpAccessCaptureBuilder) {
                foreach ([$this->headers, $this->dynamicHeaders] as $headerSet) {
                    foreach (array_keys($headerSet) as $name) {
                        if (strtolower($name) === 'idempotency-key') {
                            throw new UnsupportedTransactionException(
                                'WP Access capture does not support idempotency headers.'
                            );
                        }
                    }
                }
                $request->endpoint = WpAccessCaptureLinkValidator::relativeTarget(
                    $request->endpoint,
                    $this->serviceUrl,
                    $this->config,
                    $builder->getOperation()
                );
                $this->serviceUrl = rtrim($this->serviceUrl, '/');
                $request->validate();
                foreach (array_keys($this->headers) as $name) {
                    if (in_array(strtolower($name), [
                        'wp-correlationid', 'wp-correlation-id', 'host', 'authorization', 'accept', 'content-type',
                        'content-length', 'transfer-encoding'
                    ], true)) {
                        unset($this->headers[$name]);
                    }
                }
                foreach (array_keys($this->dynamicHeaders) as $name) {
                    if (in_array(strtolower($name), [
                        'wp-correlationid', 'wp-correlation-id', 'host', 'authorization', 'accept', 'content-type',
                        'content-length', 'transfer-encoding'
                    ], true)) {
                        unset($this->dynamicHeaders[$name]);
                    }
                }
                $this->headers['Authorization'] = 'Basic ' .
                    base64_encode($this->config->username . ':' . $this->config->password);
                $this->contentType = WpAccessCaptureRequestBuilder::MEDIA_TYPE;
                $this->secureWpQuery = false;
                $this->secureWpCapture = true;
            }
            foreach ($request->headers as $name => $value) {
                $this->headers[$name] = $value;
            }
            if ($builder instanceof WpAccessPaymentQueryBuilder) {
                return $this->processPaymentQuery($builder, $request);
            }
            if ($builder instanceof WpAccessCaptureBuilder) {
                return $this->processCapture($request);
            }
            $rawResponse = $this->doTransaction(
                $request->httpVerb,
                $request->endpoint,
                $request->requestBody,
                $request->queryParams
            );
            return WpAccessMapping::mapCreateTransactionResponse($rawResponse);
        } finally {
            $this->headers = $headers;
            $this->dynamicHeaders = $dynamicHeaders;
            $this->contentType = $contentType;
            $this->serviceUrl = $serviceUrl;
            $this->secureWpQuery = $secureWpQuery;
            $this->secureWpCapture = $secureWpCapture;
        }
    }

    private function processCapture(WpAccessRequest $request): mixed
    {
        $response = $this->sendRequest(
            $request->httpVerb,
            $request->endpoint,
            $request->requestBody,
            $request->queryParams
        );
        $this->lastGatewayResponse = $response;
        $headers = $this->parseHeaders($response->header ?? null);
        if ($response->statusCode === 202) {
            return WpAccessMapping::mapCaptureResponse($response->rawResponse, $headers);
        }

        $error = new GatewayException('WP Access capture failed with HTTP status ' . $response->statusCode);
        $error->httpStatusCode = $response->statusCode;
        $error->responseHeaders = array_intersect_key($headers, array_flip([
            'content-type', 'date', 'retry-after', 'wp-correlationid', 'wp-correlation-id',
        ]));
        $error->rawResponse = $response->rawResponse;
        $body = json_decode($response->rawResponse);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $error->responseParsingError = json_last_error_msg();
        } elseif (is_object($body)) {
            $error->errorCode = isset($body->errorName) && is_string($body->errorName) ? $body->errorName : null;
            $error->responseMessage = isset($body->message) && is_string($body->message) ? $body->message : null;
            $error->detailedErrorDescription = $error->responseMessage;
            if (isset($body->validationErrors) && is_array($body->validationErrors)) {
                $decoded = json_decode($response->rawResponse, true);
                $error->validationErrors = $decoded['validationErrors'];
            }
        }
        throw $error;
    }

    private function processPaymentQuery(WpAccessPaymentQueryBuilder $builder, WpAccessRequest $request): mixed
    {
        $response = $this->sendRequest($request->httpVerb, $request->endpoint, null, $request->queryParams);
        $this->lastGatewayResponse = $response;
        $headers = $this->parseHeaders($response->header ?? null);
        if ($response->statusCode !== 200) {
            $error = new GatewayException('WP Access payment query failed with HTTP status ' . $response->statusCode);
            $error->httpStatusCode = $response->statusCode;
            $error->responseHeaders = $headers;
            $error->rawResponse = $response->rawResponse;
            $body = json_decode($response->rawResponse);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $error->responseParsingError = json_last_error_msg();
            } elseif (is_object($body)) {
                $error->errorCode = isset($body->errorName) && is_string($body->errorName) ? $body->errorName : null;
                $error->responseMessage = isset($body->message) && is_string($body->message) ? $body->message : null;
                $error->detailedErrorDescription = $error->responseMessage;
            }
            throw $error;
        }
        if ($builder->getMode() === WpAccessPaymentQueryBuilder::PAYMENT_ID) {
            return WpAccessMapping::mapPaymentQueryDetail($response->rawResponse, $headers);
        }
        return WpAccessMapping::mapPaymentQueryPage(
            $response->rawResponse,
            $headers,
            $builder->getMode() === WpAccessPaymentQueryBuilder::ARCHIVE
        );
    }

    private function assertSupportedManagementType(ManagementBuilder $builder): void
    {
        if (!$this->supportsTransactionType((int) $builder->transactionType)) {
            throw new UnsupportedTransactionException(
                sprintf(
                    'WP Access does not support management transaction type %s in this connector.',
                    (string) $builder->transactionType
                )
            );
        }
    }
}
