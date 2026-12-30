<?php

namespace GlobalPayments\Api\Gateways;

use GlobalPayments\Api\Builders\AuthorizationBuilder;
use GlobalPayments\Api\Builders\BaseBuilder;
use GlobalPayments\Api\Builders\ManagementBuilder;
use GlobalPayments\Api\Builders\ReportBuilder;
use GlobalPayments\Api\Builders\WpAccessCancelBuilder;
use GlobalPayments\Api\Builders\WpAccessCaptureBuilder;
use GlobalPayments\Api\Builders\WpAccessPaymentQueryBuilder;
use GlobalPayments\Api\Builders\WpAccessRefundBuilder;
use GlobalPayments\Api\Builders\WpAccessTokenBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\RequestBuilderFactory;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessCancelRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessCaptureRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessPaymentQueryRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessRefundRequestBuilder;
use GlobalPayments\Api\Builders\RequestBuilder\WpAccess\WpAccessTokenRequestBuilder;
use GlobalPayments\Api\Entities\WpAccessRequest;
use GlobalPayments\Api\Entities\Enums\GatewayProvider;
use GlobalPayments\Api\Entities\Exceptions\UnsupportedTransactionException;
use GlobalPayments\Api\Entities\Exceptions\GatewayException;
use GlobalPayments\Api\Mapping\WpAccessMapping;
use GlobalPayments\Api\ServiceConfigs\Gateways\WpAccessConfig;
use GlobalPayments\Api\Utils\ReleaseVersionUtils;
use GlobalPayments\Api\Utils\WpAccessCancelLinkValidator;
use GlobalPayments\Api\Utils\WpAccessCaptureLinkValidator;
use GlobalPayments\Api\Utils\WpAccessNextLinkValidator;
use GlobalPayments\Api\Utils\WpAccessRefundLinkValidator;
use GlobalPayments\Api\Utils\WpAccessUserAgentFormatter;

/**
 * WP Access RestGateway connector.
 *
 * Implements the standard SDK payment-gateway contract and the Access
 * capability/transport interfaces so that Access request builders can be
 * registered against `GatewayProvider::WP_ACCESS` and dispatched through the
 * standard `RequestBuilderFactory` pipeline (`processBuilderRequest()`).
 *
 * The legacy `IPaymentGateway` methods remain unsupported. HPP creation,
 * payment queries, capture, refund, cancellation and Tokens v3 token operations (list by
 * namespace, retrieve and delete) use the Access-specific builder dispatch.
 *
 * Every dispatched request sends exactly one `User-Agent`: the value built
 * from `WpAccessConfig::$userAgent` and the environment when the connector is
 * created, or the HPP `withUserAgent()` override for that request only. Any
 * other `User-Agent` in the static or dynamic headers is removed.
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

    /** User-Agent value built from the configuration when this connector was created. */
    private string $userAgentHeader;

    public function __construct(WpAccessConfig $config)
    {
        parent::__construct();
        $this->config = $config;

        $this->contentType = 'application/vnd.worldpay.payment_pages-v1.hal+json';
        $this->headers['Accept'] = 'application/vnd.worldpay.payment_pages-v1.hal+json';
        $this->headers['Authorization'] = 'Basic ' . base64_encode($config->username . ':' . $config->password);
        // PLUG-3916 D10, D13: the User-Agent is built once per connector from
        // this configuration's metadata and environment, and ends with the SDK
        // identity comment. Changing the configuration afterwards requires
        // ServicesContainer::configureService() again.
        $this->userAgentHeader = WpAccessUserAgentFormatter::format(
            $config->userAgent,
            (string) $config->environment,
            PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
            ReleaseVersionUtils::getReleaseVersion()
        );
        $this->headers['User-Agent'] = $this->userAgentHeader;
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
        $secureWpRefund = $this->secureWpRefund;
        $secureWpCancel = $this->secureWpCancel;
        $secureWpToken = $this->secureWpToken;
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
                $this->secureWpRefund = false;
                $this->secureWpCancel = false;
                $this->secureWpToken = false;
            } elseif ($builder instanceof WpAccessCaptureBuilder || $builder instanceof WpAccessRefundBuilder ||
                $builder instanceof WpAccessCancelBuilder) {
                foreach ([$this->headers, $this->dynamicHeaders] as $headerSet) {
                    foreach (array_keys($headerSet) as $name) {
                        if (strtolower($name) === 'idempotency-key') {
                            if ($builder instanceof WpAccessCancelBuilder) {
                                throw new UnsupportedTransactionException(
                                    'WP Access cancellation does not support idempotency headers.'
                                );
                            }
                            throw new UnsupportedTransactionException(
                                $builder instanceof WpAccessRefundBuilder
                                    ? 'WP Access refund does not support idempotency headers.'
                                    : 'WP Access capture does not support idempotency headers.'
                            );
                        }
                    }
                }
                if ($builder instanceof WpAccessCancelBuilder) {
                    $request->endpoint = WpAccessCancelLinkValidator::relativeTarget(
                        $request->endpoint,
                        $this->serviceUrl,
                        $this->config
                    );
                } elseif ($builder instanceof WpAccessRefundBuilder) {
                    $request->endpoint = WpAccessRefundLinkValidator::relativeTarget(
                        $request->endpoint,
                        $this->serviceUrl,
                        $this->config,
                        $builder->getOperation()
                    );
                } else {
                    $request->endpoint = WpAccessCaptureLinkValidator::relativeTarget(
                        $request->endpoint,
                        $this->serviceUrl,
                        $this->config,
                        $builder->getOperation()
                    );
                }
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
                if ($builder instanceof WpAccessCancelBuilder) {
                    $this->contentType = WpAccessCancelRequestBuilder::MEDIA_TYPE;
                } elseif ($builder instanceof WpAccessRefundBuilder) {
                    $this->contentType = WpAccessRefundRequestBuilder::MEDIA_TYPE;
                } else {
                    $this->contentType = WpAccessCaptureRequestBuilder::MEDIA_TYPE;
                }
                $this->secureWpQuery = false;
                $this->secureWpCapture = $builder instanceof WpAccessCaptureBuilder;
                $this->secureWpRefund = $builder instanceof WpAccessRefundBuilder;
                $this->secureWpCancel = $builder instanceof WpAccessCancelBuilder;
                $this->secureWpToken = false;
            } elseif ($builder instanceof WpAccessTokenBuilder) {
                foreach ([$this->headers, $this->dynamicHeaders] as $headerSet) {
                    foreach (array_keys($headerSet) as $name) {
                        if (strtolower($name) === 'idempotency-key') {
                            throw new UnsupportedTransactionException(
                                'WP Access token operations do not support idempotency headers.'
                            );
                        }
                    }
                }
                if ($builder->getOperation() !== WpAccessTokenBuilder::LIST) {
                    $request->endpoint = WpAccessTokenRequestBuilder::target(
                        $builder,
                        $this->serviceUrl,
                        $this->config
                    );
                    $this->serviceUrl = rtrim($this->serviceUrl, '/');
                    $request->validate();
                }
                $stripped = [
                    'wp-correlationid', 'wp-correlation-id', 'host', 'authorization', 'accept', 'content-type',
                    'content-length', 'transfer-encoding'
                ];
                foreach (array_keys($this->headers) as $name) {
                    if (in_array(strtolower($name), $stripped, true)) {
                        unset($this->headers[$name]);
                    }
                }
                foreach (array_keys($this->dynamicHeaders) as $name) {
                    if (in_array(strtolower($name), $stripped, true)) {
                        unset($this->dynamicHeaders[$name]);
                    }
                }
                $this->headers['Authorization'] = 'Basic ' .
                    base64_encode($this->config->username . ':' . $this->config->password);
                $this->contentType = WpAccessTokenRequestBuilder::MEDIA_TYPE;
                $this->secureWpQuery = false;
                $this->secureWpCapture = false;
                $this->secureWpRefund = false;
                $this->secureWpCancel = false;
                $this->secureWpToken = true;
            }
            foreach ($request->headers as $name => $value) {
                $this->headers[$name] = $value;
            }
            $this->applyUserAgent($request);
            if ($builder instanceof WpAccessPaymentQueryBuilder) {
                return $this->processPaymentQuery($builder, $request);
            }
            if ($builder instanceof WpAccessCaptureBuilder) {
                return $this->processCapture($request);
            }
            if ($builder instanceof WpAccessRefundBuilder) {
                return $this->processRefund($request);
            }
            if ($builder instanceof WpAccessCancelBuilder) {
                return $this->processCancel($request);
            }
            if ($builder instanceof WpAccessTokenBuilder) {
                return $this->processToken($builder, $request);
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
            $this->secureWpRefund = $secureWpRefund;
            $this->secureWpCancel = $secureWpCancel;
            $this->secureWpToken = $secureWpToken;
        }
    }

    /**
     * Sets the single effective User-Agent for the current request (PLUG-3916
     * D11, D12, D14). Any `User-Agent` in the static or dynamic headers, in
     * any letter case, is removed first. A request-level value (only the HPP
     * `withUserAgent()` override sets one) takes precedence over the
     * configured value. `processBuilderRequest()` restores both header sets
     * afterwards, so nothing carries over to the next request.
     */
    private function applyUserAgent(WpAccessRequest $request): void
    {
        $override = null;
        foreach ($request->headers as $name => $value) {
            if (strtolower((string) $name) === 'user-agent') {
                $override = $value;
                break;
            }
        }
        foreach (array_keys($this->headers) as $name) {
            if (strtolower((string) $name) === 'user-agent') {
                unset($this->headers[$name]);
            }
        }
        foreach (array_keys($this->dynamicHeaders) as $name) {
            if (strtolower((string) $name) === 'user-agent') {
                unset($this->dynamicHeaders[$name]);
            }
        }
        $this->headers['User-Agent'] = $override ?? $this->userAgentHeader;
    }

    private function processToken(WpAccessTokenBuilder $builder, WpAccessRequest $request): mixed
    {
        $response = $this->sendRequest($request->httpVerb, $request->endpoint, null, $request->queryParams);
        $this->lastGatewayResponse = $response;
        $headers = $this->parseHeaders($response->header ?? null);
        $operation = $builder->getOperation();
        if ($operation === WpAccessTokenBuilder::DELETE && $response->statusCode === 204) {
            return WpAccessMapping::mapTokenDeleteResponse($headers);
        }
        if ($operation !== WpAccessTokenBuilder::DELETE && $response->statusCode === 200) {
            return $operation === WpAccessTokenBuilder::LIST
                ? WpAccessMapping::mapTokenListResponse($response->rawResponse, $headers)
                : WpAccessMapping::mapTokenResponse($response->rawResponse, $headers);
        }

        // Token error bodies are not retained because they may echo sensitive token references.
        $error = new GatewayException(
            'WP Access token ' . $operation . ' failed with HTTP status ' . $response->statusCode
        );
        $error->httpStatusCode = $response->statusCode;
        $error->responseHeaders = WpAccessMapping::filterTokenHeaders($headers);
        $body = json_decode((string) $response->rawResponse);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $error->responseParsingError = json_last_error_msg();
        } elseif (is_object($body)) {
            $error->errorCode = isset($body->errorName) && is_string($body->errorName) ? $body->errorName : null;
            $error->responseMessage = isset($body->message) && is_string($body->message) ? $body->message : null;
            $error->detailedErrorDescription = $error->responseMessage;
            if (isset($body->validationErrors) && is_array($body->validationErrors)) {
                $decoded = json_decode((string) $response->rawResponse, true);
                $error->validationErrors = $decoded['validationErrors'];
            }
        }
        throw $error;
    }

    private function processCancel(WpAccessRequest $request): mixed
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
            return WpAccessMapping::mapCancelResponse($response->rawResponse, $headers);
        }

        $error = new GatewayException('WP Access cancellation failed with HTTP status ' . $response->statusCode);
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

    private function processRefund(WpAccessRequest $request): mixed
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
            return WpAccessMapping::mapRefundResponse($response->rawResponse, $headers);
        }

        $error = new GatewayException('WP Access refund failed with HTTP status ' . $response->statusCode);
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
