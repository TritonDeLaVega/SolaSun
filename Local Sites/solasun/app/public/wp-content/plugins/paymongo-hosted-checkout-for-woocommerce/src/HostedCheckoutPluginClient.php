<?php

/**
 * For WooCommerce 3.4 and above, the class should match the class ID string
 * under the addGateways function in the main plugin file
 */

namespace Cynder\WP;

if (!defined('ABSPATH')) {
    exit;
}

class Cynder_Hosted_Checkout_Plugin_Client
{
    const API_V1_URL = 'https://api.paymongo.com/v1';
    const API_V2_URL = 'https://api.paymongo.com/v2';
    const API_WEBHOOK_URL = self::API_V1_URL . '/webhooks';
    const API_PAYMENTS_URL = self::API_V1_URL . '/payments';
    const API_REFUNDS_URL = self::API_V1_URL . '/refunds';
    const API_CHECKOUT_SESSIONS_URL = self::API_V2_URL . '/checkout_sessions';

    protected $secret_key;

    public function __construct($secret_key)
    {
        $this->secret_key = $secret_key;
    }

    private function getHeaders($additionalHeaders = [])
    {
        $plugin_version = defined('CYNDER_HOSTED_CHECKOUT_PLUGIN_VERSION') ? CYNDER_HOSTED_CHECKOUT_PLUGIN_VERSION : 'unknown';

        $baseHeaders = array(
            'Authorization' => 'Basic ' . base64_encode($this->secret_key . ':'),
            'Content-Type' => 'application/json',
            'x-paymongo-sdk' => 'woocommerce-v' . $plugin_version
        );

        return array_merge($baseHeaders, $additionalHeaders);
    }

    private function handleResponse($response)
    {
        if (is_wp_error($response)) {
            return array(
                'error' => $response->get_error_message()
            );
        }

        if (wp_remote_retrieve_response_code($response) >= 400) {
            return array(
                'error' => json_decode($response['body'], true)
            );
        }

        if (!is_wp_error($response)) {
            $code = (int) wp_remote_retrieve_response_code($response);
            $body = (string) wp_remote_retrieve_body($response);
            // Some endpoints may return 204 No Content (or an empty body) on success.
            if ($code >= 200 && $code < 300 && trim($body) === '') {
                return array();
            }
        }

        $body = json_decode($response['body'], true);

        return $body;
    }

    public function retrieveWebhooks()
    {
        $requestArgs = array(
            'headers' => $this->getHeaders()
        );

        $response = wp_remote_get(self::API_WEBHOOK_URL, $requestArgs);

        return $this->handleResponse($response);
    }

    public function deleteWebhook(string $id)
    {
        $requestArgs = array(
            'method' => 'POST',
            'headers' => $this->getHeaders()
        );

        $response = wp_remote_post(self::API_WEBHOOK_URL . '/' . rawurlencode((string) $id) . '/disable', $requestArgs);

        return $this->handleResponse($response);
    }

    public function createWebhook(array $events, string $callbackUrl)
    {
        $requestArgs = array(
            'body' => json_encode(
                array(
                    'data' => array(
                        'attributes' => array(
                            'url' => $callbackUrl,
                            'events' => $events,
                        ),
                    ),
                )
            ),
            'method' => 'POST',
            'headers' => $this->getHeaders()
        );

        $response = wp_remote_post(self::API_WEBHOOK_URL, $requestArgs);

        return $this->handleResponse($response);
    }

    public function retrievePayment(string $payment_id)
    {
        $payment_id = rawurlencode((string) $payment_id);

        $requestArgs = array(
            'headers' => $this->getHeaders(),
            'timeout' => 10
        );

        $response = wp_remote_get(self::API_PAYMENTS_URL . '/' . $payment_id, $requestArgs);

        return $this->handleResponse($response);
    }

    public function retrieveCheckoutSession($session_id)
    {
        $session_id = rawurlencode((string) $session_id);

        $requestArgs = array(
            'headers' => $this->getHeaders(),
            'timeout' => 10
        );

        // Checkout Sessions use the v2 API endpoint
        $response = wp_remote_get(self::API_CHECKOUT_SESSIONS_URL . '/' . $session_id, $requestArgs);

        return $this->handleResponse($response);
    }

    public function createRefund(int $amount, string $payment_id, string $reason, string $notes = '')
    {
        // Define base attributes
        $attributes = array(
            'amount' => (int) $amount,
            'payment_id' => (string) $payment_id,
            'reason' => (string) $reason,
        );

        // Only attach notes if the merchant actually typed a refund message
        $notes = (string) $notes;
        if (trim($notes) !== '') {
            $attributes['notes'] = $notes;
        }

        $requestArgs = array(
            'body' => json_encode(
                array(
                    'data' => array(
                        'attributes' => $attributes,
                    ),
                )
            ),
            'method' => 'POST',
            'headers' => $this->getHeaders(),
            'timeout' => 10
        );

        $response = wp_remote_post(self::API_REFUNDS_URL, $requestArgs);

        return $this->handleResponse($response);
    }

    public function expireCheckoutSession(string $session_id)
    {
        $session_id = rawurlencode((string) $session_id);

        $requestArgs = array(
            'method' => 'POST',
            'headers' => $this->getHeaders(),
            'timeout' => 10
        );

        $response = wp_remote_post(self::API_V1_URL . '/checkout_sessions/' . $session_id . '/expire', $requestArgs);

        return $this->handleResponse($response);
    }

    /**
     * Retrieve merchant account payment method capabilities.
     * @return array|null Parsed response array (may include an 'error' key), an empty array on success with no body, or null if the response body is not valid JSON.
     */
    public function retrieveAccountCapabilities()
    {
        $requestArgs = array(
            'headers' => $this->getHeaders(),
            'timeout' => 10
        );

        $response = wp_remote_get(self::API_V1_URL . '/merchants/capabilities/payment_methods', $requestArgs);

        return $this->handleResponse($response);
    }
}
