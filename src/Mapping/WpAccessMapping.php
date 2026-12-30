<?php

namespace GlobalPayments\Api\Mapping;

use GlobalPayments\Api\Entities\WpAccess\AccessHPPResponse;
use GlobalPayments\Api\Entities\Exceptions\ApiException;
use GlobalPayments\Api\Entities\Exceptions\MessageException;
use GlobalPayments\Api\Entities\WpAccess\WpAccessPaymentQueryPage;
use GlobalPayments\Api\Entities\WpAccess\WpAccessToken;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTokenDeleteResult;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTokenList;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTransaction;
use GlobalPayments\Api\Entities\WpAccess\WpAccessTransactionSummary;

/**
 * Response mapping for Worldpay Access HPP operations.
 */
class WpAccessMapping
{
    public static function mapCancelResponse(string $rawResponse, array $headers): WpAccessTransaction
    {
        $result = new WpAccessTransaction();
        $result->httpStatusCode = 202;
        $result->responseHeaders = $headers;
        if ($rawResponse === '') {
            return $result;
        }
        $data = json_decode($rawResponse);
        if (json_last_error() !== JSON_ERROR_NONE || !is_object($data) ||
            (property_exists($data, '_links') && !is_object($data->_links))) {
            throw self::invalidCancelResponse($rawResponse);
        }
        if (property_exists($data, '_links')) {
            $decoded = json_decode($rawResponse, true);
            $result->links = $decoded['_links'];
        }
        return $result;
    }

    private static function invalidCancelResponse(string $rawResponse): MessageException
    {
        $error = new MessageException(
            'Invalid WP Access cancellation response after HTTP 202; cancellation is not confirmed.'
        );
        $error->rawResponse = $rawResponse;
        return $error;
    }

    public static function mapRefundResponse(string $rawResponse, array $headers): WpAccessTransaction
    {
        $result = new WpAccessTransaction();
        $result->httpStatusCode = 202;
        $result->responseHeaders = $headers;
        if ($rawResponse === '') {
            return $result;
        }
        $data = json_decode($rawResponse);
        if (json_last_error() !== JSON_ERROR_NONE || !is_object($data)) {
            throw self::invalidRefundResponse($rawResponse);
        }
        foreach (['paymentId', 'commandId'] as $name) {
            if (property_exists($data, $name) && !is_string($data->$name)) {
                throw self::invalidRefundResponse($rawResponse);
            }
        }
        if (property_exists($data, '_links') && !is_object($data->_links)) {
            throw self::invalidRefundResponse($rawResponse);
        }
        if (property_exists($data, 'paymentId')) {
            $result->transactionId = $data->paymentId;
        }
        $result->commandId = $data->commandId ?? null;
        if (property_exists($data, '_links')) {
            $decoded = json_decode($rawResponse, true);
            $result->links = $decoded['_links'];
        }
        return $result;
    }

    private static function invalidRefundResponse(string $rawResponse): MessageException
    {
        $error = new MessageException('Invalid WP Access refund response after HTTP 202; refund is not confirmed.');
        $error->rawResponse = $rawResponse;
        return $error;
    }

    public static function mapCaptureResponse(string $rawResponse, array $headers): WpAccessTransaction
    {
        $result = new WpAccessTransaction();
        $result->httpStatusCode = 202;
        $result->responseHeaders = $headers;
        if ($rawResponse === '') {
            return $result;
        }
        $data = json_decode($rawResponse);
        if (json_last_error() !== JSON_ERROR_NONE || !is_object($data)) {
            throw self::invalidCaptureResponse($rawResponse);
        }
        foreach (['paymentId', 'commandId'] as $name) {
            if (property_exists($data, $name) && !is_string($data->$name)) {
                throw self::invalidCaptureResponse($rawResponse);
            }
        }
        if (property_exists($data, '_links') && !is_object($data->_links)) {
            throw self::invalidCaptureResponse($rawResponse);
        }
        if (property_exists($data, 'paymentId')) {
            $result->transactionId = $data->paymentId;
        }
        $result->commandId = $data->commandId ?? null;
        if (property_exists($data, '_links')) {
            $decoded = json_decode($rawResponse, true);
            $result->links = $decoded['_links'];
        }
        return $result;
    }

    private static function invalidCaptureResponse(string $rawResponse): MessageException
    {
        $error = new MessageException(
            'Invalid WP Access capture response after HTTP 202; settlement is not confirmed.'
        );
        $error->rawResponse = $rawResponse;
        return $error;
    }

    public static function mapPaymentQueryPage(
        string $rawResponse,
        array $headers,
        bool $isArchive
    ): WpAccessPaymentQueryPage {
        $data = self::queryObject($rawResponse);
        if (!isset($data->_embedded) || !is_object($data->_embedded) ||
            !isset($data->_embedded->payments) || !is_array($data->_embedded->payments)) {
            throw self::invalidQueryResponse($rawResponse);
        }
        $page = new WpAccessPaymentQueryPage();
        $page->providerData = json_decode($rawResponse, true);
        $page->responseHeaders = $headers;
        if (isset($data->_links)) {
            if (!is_object($data->_links)) {
                throw self::invalidQueryResponse($rawResponse);
            }
            $page->links = json_decode(json_encode($data->_links), true);
            if (!$isArchive && isset($data->_links->next)) {
                if (!is_object($data->_links->next) || !isset($data->_links->next->href) ||
                    !is_string($data->_links->next->href)) {
                    throw self::invalidQueryResponse($rawResponse);
                }
                $page->nextLink = $data->_links->next->href;
            }
        }
        foreach ($data->_embedded->payments as $payment) {
            if (!is_object($payment)) {
                throw self::invalidQueryResponse($rawResponse);
            }
            $page->payments[] = self::mapQuerySummary($payment, $rawResponse);
        }
        return $page;
    }

    public static function mapPaymentQueryDetail(string $rawResponse, array $headers): WpAccessTransactionSummary
    {
        $data = self::queryObject($rawResponse);
        if (count(get_object_vars($data)) === 0) {
            throw self::invalidQueryResponse($rawResponse);
        }
        $summary = self::mapQuerySummary($data, $rawResponse);
        $summary->responseHeaders = $headers;
        return $summary;
    }

    private static function mapQuerySummary(object $payment, string $rawResponse): WpAccessTransactionSummary
    {
        $summary = new WpAccessTransactionSummary();
        $summary->providerData = json_decode(json_encode($payment), true);
        foreach (['lastEvent', 'paymentId', 'transactionReference'] as $name) {
            if (isset($payment->$name) && !is_string($payment->$name)) {
                throw self::invalidQueryResponse($rawResponse);
            }
        }
        $summary->lastEvent = $payment->lastEvent ?? null;
        $summary->transactionStatus = $summary->lastEvent;
        $summary->transactionId = $payment->paymentId ?? null;
        $summary->clientTransactionId = $payment->transactionReference ?? null;
        if (isset($payment->events)) {
            if (!is_array($payment->events)) {
                throw self::invalidQueryResponse($rawResponse);
            }
            $summary->events = json_decode(json_encode($payment->events), true);
        }
        if (isset($payment->_links)) {
            if (!is_object($payment->_links)) {
                throw self::invalidQueryResponse($rawResponse);
            }
            $summary->links = json_decode(json_encode($payment->_links), true);
        }
        if (isset($payment->value)) {
            if (!is_object($payment->value) ||
                (isset($payment->value->currency) && !is_string($payment->value->currency)) ||
                (isset($payment->value->amount) && !is_int($payment->value->amount))) {
                throw self::invalidQueryResponse($rawResponse);
            }
            $summary->currency = $payment->value->currency ?? null;
            if (isset($payment->value->amount)) {
                $summary->amountMinorUnits = $payment->value->amount;
                if (isset($payment->value->currency)) {
                    $summary->amount = self::queryAmount($payment->value->amount, $payment->value->currency);
                }
            }
        }
        return $summary;
    }

    private static function queryAmount(int $minor, string $currency): ?string
    {
        $resource = \ResourceBundle::create('en', 'ICUDATA-curr');
        if ($resource === null || ($currencies = $resource->get('Currencies')) === null) {
            throw new MessageException('Unable to access currency metadata for WP Access payment query.');
        }
        if (!preg_match('/^[A-Z]{3}$/', $currency) || $currencies->get($currency) === null) {
            return null;
        }
        $formatter = new \NumberFormatter('en', \NumberFormatter::CURRENCY);
        if (!$formatter->setTextAttribute(\NumberFormatter::CURRENCY_CODE, $currency)) {
            throw new MessageException('Unable to determine currency precision for WP Access payment query.');
        }
        $digits = $formatter->getAttribute(\NumberFormatter::FRACTION_DIGITS);
        $negative = $minor < 0;
        $number = ltrim((string) $minor, '-');
        if ($digits > 0) {
            $number = str_pad($number, $digits + 1, '0', STR_PAD_LEFT);
            $number = substr($number, 0, -$digits) . '.' . substr($number, -$digits);
        }
        return ($negative ? '-' : '') . $number;
    }

    private static function queryObject(string $rawResponse): object
    {
        $data = json_decode($rawResponse);
        if (json_last_error() !== JSON_ERROR_NONE || !is_object($data)) {
            throw self::invalidQueryResponse($rawResponse);
        }
        return $data;
    }

    private static function invalidQueryResponse(string $rawResponse): MessageException
    {
        $error = new MessageException('Invalid WP Access payment query response.');
        $error->rawResponse = $rawResponse;
        return $error;
    }
    /**
     * Maps a raw 200 response body for `POST /payment_pages` onto a
     * normalized `AccessHPPResponse`.
     *
     * Field mapping is documented in
     * `gp-php-sdk-fork/skills/wpaccessapi/SKILL.md` (lines 772-789).
     *
     * @param string $rawResponse
     *
     * @throws ApiException when the response is not valid JSON
     *
     * @return AccessHPPResponse
     */
    private const TOKEN_HEADERS = ['content-type', 'date', 'retry-after', 'wp-correlationid', 'wp-correlation-id'];

    public static function filterTokenHeaders(array $headers): array
    {
        return array_intersect_key($headers, array_flip(self::TOKEN_HEADERS));
    }

    public static function mapTokenResponse(string $rawResponse, array $headers): WpAccessToken
    {
        $token = self::mapToken(self::tokenObject($rawResponse));
        $token->responseHeaders = self::filterTokenHeaders($headers);
        return $token;
    }

    public static function mapTokenListResponse(string $rawResponse, array $headers): WpAccessTokenList
    {
        $data = self::tokenObject($rawResponse);
        if (!isset($data->_embedded) || !is_object($data->_embedded) ||
            !isset($data->_embedded->tokens) || !is_array($data->_embedded->tokens)) {
            throw self::invalidTokenResponse();
        }
        $list = new WpAccessTokenList();
        foreach ($data->_embedded->tokens as $item) {
            if (!is_object($item)) {
                throw self::invalidTokenResponse();
            }
            $list->tokens[] = self::mapToken($item);
        }
        $list->responseHeaders = self::filterTokenHeaders($headers);
        return $list;
    }

    public static function mapTokenDeleteResponse(array $headers): WpAccessTokenDeleteResult
    {
        return new WpAccessTokenDeleteResult(204, self::filterTokenHeaders($headers));
    }

    private static function tokenObject(string $rawResponse): object
    {
        $data = json_decode($rawResponse);
        if (json_last_error() !== JSON_ERROR_NONE || !is_object($data)) {
            throw self::invalidTokenResponse();
        }
        return $data;
    }

    private static function mapToken(object $data): WpAccessToken
    {
        if (!isset($data->_links) || !is_object($data->_links)) {
            throw self::invalidTokenResponse();
        }
        $token = new WpAccessToken();
        $token->tokenId = self::tokenString($data, 'tokenId');
        if ($token->tokenId !== null && !preg_match('/\A[0-9A-HJ-NP-Z]{15,21}\z/D', $token->tokenId)) {
            throw self::invalidTokenResponse();
        }
        $token->description = self::tokenString($data, 'description');
        $token->tokenExpiryDateTime = self::tokenString($data, 'tokenExpiryDateTime');
        $token->namespace = self::tokenString($data, 'namespace');

        if (property_exists($data, 'tokenPaymentInstrument')) {
            if (!is_object($data->tokenPaymentInstrument)) {
                throw self::invalidTokenResponse();
            }
            $token->tokenType = self::tokenString($data->tokenPaymentInstrument, 'type');
            $token->tokenHref = self::tokenString($data->tokenPaymentInstrument, 'href');
        }
        if (property_exists($data->_links, 'tokens:token')) {
            $link = $data->_links->{'tokens:token'};
            if (!is_object($link)) {
                throw self::invalidTokenResponse();
            }
            $token->tokenLinkHref = self::tokenString($link, 'href');
        }

        if (!property_exists($data, 'paymentInstrument')) {
            return $token;
        }
        $instrument = $data->paymentInstrument;
        if (!is_object($instrument)) {
            throw self::invalidTokenResponse();
        }
        $type = self::tokenString($instrument, 'type');
        $token->paymentInstrumentType = $type;
        $isMasked = $type === 'card/masked';
        $isNetwork = in_array($type, ['card/network', 'card/network+masked'], true);
        if (!$isMasked && !$isNetwork) {
            return $token;
        }
        $token->brand = self::tokenString($instrument, 'brand');
        $token->last4Digits = self::tokenString($instrument, 'last4Digits');
        if ($token->last4Digits !== null && strlen($token->last4Digits) !== 4) {
            throw self::invalidTokenResponse();
        }
        $expiry = null;
        if (property_exists($instrument, 'cardExpiryDate')) {
            $expiry = $instrument->cardExpiryDate;
            if (!is_object($expiry) ||
                (property_exists($expiry, 'month') &&
                    (!is_int($expiry->month) || $expiry->month < 1 || $expiry->month > 12)) ||
                (property_exists($expiry, 'year') && (!is_int($expiry->year) || $expiry->year > 9999))) {
                throw self::invalidTokenResponse();
            }
        }
        $month = $expiry->month ?? null;
        $year = $expiry->year ?? null;
        if ($isMasked) {
            $token->cardExpiryMonth = $month;
            $token->cardExpiryYear = $year;
        } else {
            $token->networkType = self::tokenString($instrument, 'networkType');
            $token->networkTokenExpiryMonth = $month;
            $token->networkTokenExpiryYear = $year;
        }
        return $token;
    }

    private static function tokenString(object $data, string $name): ?string
    {
        if (!property_exists($data, $name)) {
            return null;
        }
        if (!is_string($data->$name)) {
            throw self::invalidTokenResponse();
        }
        return $data->$name;
    }

    private static function invalidTokenResponse(): MessageException
    {
        return new MessageException('Invalid WP Access token response.');
    }

    public static function mapCreateTransactionResponse(string $rawResponse): AccessHPPResponse
    {
        $parsed = json_decode($rawResponse);
        if (json_last_error() !== JSON_ERROR_NONE || !is_object($parsed)) {
            throw new ApiException('Unable to parse WP Access create-transaction response as JSON.');
        }

        $response = new AccessHPPResponse();
        $response->rawResponse = json_decode($rawResponse, true) ?? [];
        $response->selfLink = $parsed->_links->self->href ?? null;
        $response->redirectUrl = $parsed->url ?? null;

        return $response;
    }
}
