<?php

namespace GlobalPayments\Api\Gateways;

use Exception;
use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\IRequestLogger;
use GlobalPayments\Api\Entities\IWebProxy;
use GlobalPayments\Api\Entities\Exceptions\GatewayException;

abstract class Gateway
{
    /**
     * @var string
     */
    protected $contentType;

    /**
     * @var array<string,string>
     */
    public $headers;

    /**
     * @var integer|string
     */
    public $timeout;

    /**
     * @var string
     */
    public $serviceUrl;

    /**
     * @var array<integer,string>
     */
    public $curlOptions;

    /**
     * @var $requestLogger IRequestLogger
     */
    public $requestLogger;

    /**
     * @var IWebProxy
     */
    public $webProxy;

    /**
     * @var array
     */
    public $dynamicHeaders;

    /** @var Environment */
    public $environment;

    public array $maskedRequestData;

    protected bool $secureWpQuery = false;
    protected bool $secureWpCapture = false;
    protected bool $secureWpRefund = false;
    protected bool $secureWpCancel = false;
    protected bool $secureWpToken = false;

    /**
     * @param string $contentType
     *
     * @return
     */
    public function __construct($contentType)
    {
        $this->headers = [];
        $this->dynamicHeaders = [];
        $this->contentType = $contentType;
        $this->maskedRequestData = [];
    }

    /**
     * @return array<string,string>
     */
    protected function getHttpOptions()
    {
        return [];
    }
    
    /**
     *
     * @param mixed $verb
     * @param mixed $endpoint
     * @param mixed $data
     * @param null|array $queryStringParams
     * @return GatewayResponse
     * @throws Exception
     */
    protected function sendRequest(
        $verb,
        $endpoint,
        $data = null,
        ?array $queryStringParams = null
    ) {
        try {
            if (($this->secureWpQuery || $this->secureWpCapture || $this->secureWpRefund || $this->secureWpCancel ||
                $this->secureWpToken) &&
                !empty($this->curlOptions)) {
                $allowedOptions = [];
                foreach ([
                    'CURLOPT_TIMEOUT', 'CURLOPT_CONNECTTIMEOUT', 'CURLOPT_TIMEOUT_MS', 'CURLOPT_CONNECTTIMEOUT_MS',
                    'CURLOPT_CAINFO', 'CURLOPT_CAPATH', 'CURLOPT_LOW_SPEED_LIMIT', 'CURLOPT_LOW_SPEED_TIME',
                    'CURLOPT_TCP_KEEPALIVE', 'CURLOPT_TCP_KEEPIDLE', 'CURLOPT_TCP_KEEPINTVL', 'CURLOPT_IPRESOLVE',
                ] as $optionName) {
                    if (defined($optionName)) {
                        $allowedOptions[] = constant($optionName);
                    }
                }
                foreach (array_keys($this->curlOptions) as $option) {
                    if (!in_array($option, $allowedOptions, true)) {
                        if ($this->secureWpToken) {
                            throw new GatewayException('Unsupported cURL option for secure WP Access tokens.');
                        }
                        if ($this->secureWpCancel) {
                            throw new GatewayException('Unsupported cURL option for secure WP Access cancellation.');
                        }
                        if ($this->secureWpRefund) {
                            throw new GatewayException('Unsupported cURL option for secure WP Access refund.');
                        }
                        throw new GatewayException($this->secureWpCapture
                            ? 'Unsupported cURL option for secure WP Access capture.'
                            : 'Unsupported cURL option for secure WP Access queries.');
                    }
                }
            }
            $queryString = $this->buildQueryString($queryStringParams);
            $request = curl_init($this->serviceUrl . $endpoint . $queryString);

            $headers = $this->prepareHeaders($data);

            if (isset($this->requestLogger)) {
                $dataLogged = $data;
                $isProduction = $this->environment === Environment::PRODUCTION;
                if (!empty($data) && !empty($this->maskedRequestData) && $isProduction) {
                    $dataLogged = $this->maskSensitiveData($data);
                }
                if ($this->secureWpToken) {
                    $this->requestLogger->requestSent($verb, '/tokens/[redacted]', [], null, null);
                } elseif ($this->secureWpQuery) {
                    $this->requestLogger->requestSent($verb, '/paymentQueries/[redacted]', [], null, null);
                } elseif ($this->secureWpCapture) {
                    $this->requestLogger->requestSent($verb, '/payments/settlements/[redacted]', [], null, null);
                } elseif ($this->secureWpRefund) {
                    $this->requestLogger->requestSent(
                        $verb,
                        '/payments/settlements/refunds/[redacted]',
                        [],
                        null,
                        null
                    );
                } elseif ($this->secureWpCancel) {
                    $this->requestLogger->requestSent(
                        $verb,
                        '/payments/authorizations/cancellations/[redacted]',
                        [],
                        null,
                        null
                    );
                } else {
                    $this->requestLogger->requestSent(
                        $verb,
                        $this->serviceUrl . $endpoint . $queryString,
                        $headers,
                        null,
                        $dataLogged
                    );
                }
            }

            curl_setopt($request, CURLOPT_CONNECTTIMEOUT, $this->timeout);
            curl_setopt($request, CURLOPT_TIMEOUT, $this->timeout);
            curl_setopt($request, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($request, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($request, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($request, CURLOPT_CUSTOMREQUEST, strtoupper($verb));
            curl_setopt($request, CURLOPT_POSTFIELDS, $data);
            curl_setopt($request, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($request, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            curl_setopt($request, CURLOPT_VERBOSE, false);
            curl_setopt($request, CURLOPT_HEADER, true);

            if (!empty($this->webProxy)) {
                curl_setopt($request, CURLOPT_PROXY, $this->webProxy->uri);
                if (!empty($this->webProxy->username) && !empty($this->webProxy->password)) {
                    curl_setopt(
                        $request,
                        CURLOPT_PROXYUSERPWD,
                        $this->webProxy->username . ':',
                        $this->webProxy->password
                    );
                }
            }

            // Define the constant manually for earlier versions of PHP.
            // Disable phpcs here since this constant does not exist until PHP 5.5.19.
            // phpcs:disable
            if (!defined('CURL_SSLVERSION_TLSv1_2')) {
                define('CURL_SSLVERSION_TLSv1_2', 6);
            }
            curl_setopt($request, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
            // phpcs:enable

            if ($this->curlOptions != null && !empty($this->curlOptions)) {
                curl_setopt_array($request, $this->curlOptions);
            }
            if ($this->secureWpQuery || $this->secureWpCapture || $this->secureWpRefund || $this->secureWpCancel ||
                $this->secureWpToken) {
                curl_setopt($request, CURLOPT_FOLLOWLOCATION, false);
            }

            $curlResponse = curl_exec($request);
            $curlInfo = curl_getinfo($request);
            $curlError = curl_errno($request);
            $curlErrorMessage = curl_error($request);
            if (($this->secureWpQuery || $this->secureWpCapture || $this->secureWpRefund || $this->secureWpCancel ||
                $this->secureWpToken) &&
                $curlResponse === false) {
                $error = new GatewayException('Error occurred while communicating with WP Access.');
                $error->curlErrorCode = $curlError;
                $error->curlErrorMessage = $curlErrorMessage;
                throw $error;
            }
            $header_size = curl_getinfo($request, CURLINFO_HEADER_SIZE);
            $header = substr($curlResponse, 0, $header_size);
            $body = substr($curlResponse, $header_size);

            $response = new GatewayResponse();
            $response->statusCode = $curlInfo['http_code'];
            $response->rawResponse = $body;
            $response->header = $header;

            if (isset($this->requestLogger)) {
                if ($this->secureWpQuery || $this->secureWpCapture || $this->secureWpRefund || $this->secureWpCancel ||
                $this->secureWpToken) {
                    $sanitized = clone $response;
                    $sanitized->header = '';
                    $sanitized->rawResponse = '';
                    $this->requestLogger->responseReceived($sanitized);
                } else {
                    $this->requestLogger->responseReceived($response);
                }
            }

            return $response;
        } catch (\Exception $e) {
            if ($this->secureWpQuery || $this->secureWpCapture || $this->secureWpRefund || $this->secureWpCancel ||
                $this->secureWpToken) {
                if ($e instanceof GatewayException) {
                    throw $e;
                }
                throw new GatewayException('Error occurred while communicating with WP Access.', null, null, $e);
            }
            throw new \Exception(
                "Error occurred while communicating with gateway.",
                $e->getCode(),
                $e
            );
        }
    }

    private function maskSensitiveData($data)
    {
        $json = $this->xmlToJson($data, $isXML);
        foreach ($this->maskedRequestData as $key => $value) {
            $val = $json;
            foreach ($fields = explode('.', $key) as $k => $item) {
                if ($k == count($fields) -1 && isset($val->{$item})) {
                    $val->{$item} = $value;
                    break;
                }
                if (!isset($val->$item)) {
                    break;
                }
                $val = $val->$item;
            }
        }

        return $isXML === true ? $json->asXML() : json_encode($json);
    }

    public function xmlToJson($data, &$isXML = false)
    {
        $xml = @simplexml_load_string($data);
        if ($xml === false) {
            return json_decode($data);
        }
        $isXML = true;

        return $xml;
    }

    protected function buildQueryString(?array $queryStringParams = null): string
    {
        if (empty($queryStringParams)) {
            return '';
        }

        $queryPairs = [];
        foreach ($queryStringParams as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            if (is_array($value)) {
                foreach ($value as $item) {
                    if ($item === null || $item === '') {
                        continue;
                    }
                    $encodedValue = is_bool($item) ? (string) (int) $item : (string) $item;
                    $queryPairs[] = rawurlencode((string) $key) . '=' . rawurlencode($encodedValue);
                }
                continue;
            }

            $encodedValue = is_bool($value) ? (string) (int) $value : (string) $value;
            $queryPairs[] = rawurlencode((string) $key) . '=' . rawurlencode($encodedValue);
        }

        return empty($queryPairs) ? '' : '?' . implode('&', $queryPairs);
    }

    private function prepareHeaders(?string $data) : array
    {
        $mandatoryHeaders = [
            'Content-Type' => sprintf('%s', $this->contentType),
            'Content-Length' => empty($data) ? 0 : strlen($data),
        ];

        $this->headers = array_merge($this->dynamicHeaders, $this->headers, $mandatoryHeaders);

        foreach ($this->headers as $key => $value) {
            if (is_array($value)) {
                $value = implode('; ', $value);
            }
            $headers[] = $key . ': ' . $value;
        }

        return $headers ?? [];
    }
}
