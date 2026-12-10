<?php
/**
 * For WooCommerce 3.4 and above, the class should match the class ID string
 * under the addGateways function in the main plugin file
 */

namespace Cynder\WP;

use WC_Payment_Gateway;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}


class Cynder_Hosted_Plugin_Webhook_Handler extends WC_Payment_Gateway
{
    /**
     * Singleton
     * 
     * @var self The reference the *Singleton* instance of this class
     */
    private static $_instance;

    /**
     * Order meta holding the IDs of paid events already applied to that order, so a replayed
     * delivery is ignored. PayMongo does not document a signature timestamp window, and retries
     * can span hours, so replays are rejected by event ID (as PayMongo recommends) rather than
     * by age. Stored per order: durable, and removed with the order.
     */
    const PROCESSED_EVENTS_META = '_paymongo_hcp_processed_events';
    const PROCESSED_EVENTS_MAX = 25;

    /** Outcomes of processWebhook(). */
    const RESULT_HANDLED = 'handled';
    const RESULT_IGNORED = 'ignored';
    const RESULT_BUSY = 'busy';

	private $agent;

    protected $testmode;
    protected $public_key;
    protected $secret_key;
    protected $webhook_secret;
    protected $sendInvoice;
    protected $debugMode;
    protected $utils;

    /**
     * Returns the *Singleton* instance of this class.
     *
     * @return self The *Singleton* instance.
     */
    public static function getInstance()
    {
        if (null === self::$_instance) {
            self::$_instance = new self();
        }

        return self::$_instance;
    }

    /**
     * Starting point of the webhook handler
     * 
     * @since 1.0.0
     */
    public function __construct()
    {
        $this->id = \Cynder\WP\Cynder_Hosted_Checkout_Plugin_Gateway::PLUGIN_ID;
        $this->agent = 'cynder_' . $this->id;

        /** Get all of the plugin's settings */
        $hcp_settings = get_option('woocommerce_' . $this->id . '_settings', []);

        $testMode = isset($hcp_settings['test_mode']) ? $hcp_settings['test_mode'] : 'no';
        $this->testmode = ($testMode === 'yes') ? true : false;

        $pkKey = $this->testmode ? 'test_public_key' : 'public_key';
        $skKey = $this->testmode ? 'test_secret_key' : 'secret_key';

        $wsKey = $this->testmode ? 'test_webhook_skey' : 'webhook_skey';

        // wp-config.php constants take precedence over stored keys (resolved by the gateway).
        $this->public_key = \Cynder\WP\Cynder_Hosted_Checkout_Plugin_Gateway::resolve_key_value($pkKey, $hcp_settings);
        $this->secret_key = \Cynder\WP\Cynder_Hosted_Checkout_Plugin_Gateway::resolve_key_value($skKey, $hcp_settings);
        $this->webhook_secret = \Cynder\WP\Cynder_Hosted_Checkout_Plugin_Gateway::resolve_key_value($wsKey, $hcp_settings);

        $sendInvoice = isset($hcp_settings['send_invoice']) ? $hcp_settings['send_invoice'] : 'no';
        $this->sendInvoice = ($sendInvoice === 'yes') ? true : false;

        $debugMode = isset($hcp_settings['debug_mode']) ? $hcp_settings['debug_mode'] : 'no';
        $this->debugMode = ($debugMode === 'yes') ? true : false;

        add_action(
            'woocommerce_api_' . $this->id,
            array($this, 'checkForWebhook')
        );

        add_filter(
            'woocommerce_order_data_store_cpt_get_orders_query',
            array($this, 'queryOrderBySource'),
            10,
            2
        );

        add_filter(
            'woocommerce_order_query_args',
            array($this, 'queryOrderBySourceHpos'),
            10,
            1
        );

        $this->utils = new Utils();
    }

    /**
     * Check incoming request for PayMongo request data
     * 
     * @since 1.0.0
     * 
     * @return void
     */
    public function checkForWebhook()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- This is an external webhook endpoint; CSRF verification is handled via HMAC signature below.
        if (
            ('POST' !== (isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : ''))
            || !isset($_GET['wc-api'])
            || ($this->id !== sanitize_text_field(wp_unslash($_GET['wc-api'])))
        ) {
            status_header(400);
            die();
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended

        $requestBody = file_get_contents('php://input');
        $requestHeaders = $this->getRequestHeaders();

        if ($this->debugMode) {
            $loggedHeaders = $requestHeaders;
            if (isset($loggedHeaders['paymongo-signature'])) {
                $loggedHeaders['paymongo-signature'] = '[redacted]';
            }
            wc_get_logger()->log('info', '[checkForWebhook] Headers ' . wc_print_r($loggedHeaders, true));
        }

        // Validate it to make sure it is legit.
        if ($this->isValidRequest($requestBody, $requestHeaders)) {
            // Separate request body into usable data
            $decoded = json_decode($requestBody, true);

            if (!is_array($decoded) || !isset($decoded['data']['attributes'])) {
                wc_get_logger()->log('error', '[checkForWebhook] Invalid JSON payload or missing attributes. Payload: ' . strlen((string) $requestBody));
                status_header(400);
                die();
            }

            $eventData = $decoded['data']['attributes'];
            $eventType = isset($eventData['type']) ? sanitize_text_field((string) $eventData['type']) : '';
            $resourceData = $eventData['data'] ?? [];
            $resourceAttributes = $resourceData['attributes'] ?? [];
            $resourceId = isset($resourceData['id']) ? sanitize_text_field((string) $resourceData['id']) : '';
            $resourceMetadata = $resourceAttributes['metadata'] ?? [];

            if (isset($resourceMetadata['order_id'])) {
                $resourceMetadata['order_id'] = sanitize_text_field((string) $resourceMetadata['order_id']);
            }

            if (isset($resourceAttributes['reference_number'])) {
                $resourceAttributes['reference_number'] = sanitize_text_field((string) $resourceAttributes['reference_number']);
            }

            $paymentIntentId = isset($resourceAttributes['payment_intent_id']) ? sanitize_text_field((string) $resourceAttributes['payment_intent_id']) : null;
            if (!$paymentIntentId && isset($resourceAttributes['payment_intent']['id'])) {
                $paymentIntentId = sanitize_text_field((string) $resourceAttributes['payment_intent']['id']);
            }

            $order = $this->findOrderForEvent($resourceData, $resourceAttributes, $resourceMetadata, $paymentIntentId);

            // If order lookup fails, log silently and return HTTP 200 to prevent retry loops
            if (!$order) {
                wc_get_logger()->log('info', sprintf(
                    '[checkForWebhook] No order found for event %s with resource ID %s. Returning 200.',
                    sanitize_text_field((string) $eventType),
                    sanitize_text_field((string) $resourceId)
                ));
                status_header(200);
                die();
            }

            // A lookup only says which order the event points at, not that the event is that order's:
            // PayMongo sends every event on the account (Storefront, Payment Pages, other sites) to
            // this URL. Require proof before touching the order.
            if (!$this->eventBelongsToOrder($order, $resourceData, $resourceMetadata, $paymentIntentId)) {
                wc_get_logger()->log('warning', sprintf(
                    '[checkForWebhook] Event %s, resource ID %s does not belong to order %d (not its checkout session, payment intent or order metadata). Ignoring.',
                    sanitize_text_field((string) $eventType),
                    sanitize_text_field((string) $resourceId),
                    $order->get_id()
                ));
                status_header(200);
                die();
            }

            // If payload includes our identifying metadata, validate it to avoid processing events from other integrations.
            // site_url is only present on sessions created since it was added, so older sessions fall back to store_name.
            $shopName = get_bloginfo('name');
            if (
                (
                    isset($resourceMetadata['agent'], $resourceMetadata['store_name'])
                    && (
                        $resourceMetadata['agent'] !== $this->agent
                        || $resourceMetadata['store_name'] !== $shopName
                    )
                )
                || (
                    isset($resourceMetadata['site_url'])
                    && !Utils::isThisSite($resourceMetadata['site_url'])
                )
            ) {
                // Warning, not info: a paid event dropped here means a customer paid and the order was not updated.
                wc_get_logger()->log('warning', sprintf(
                    '[checkForWebhook] Ignoring webhook not created by this plugin/site. Event %s, resource ID %s, session site %s, this site %s',
                    sanitize_text_field((string) $eventType),
                    sanitize_text_field((string) $resourceId),
                    sanitize_text_field((string) ($resourceMetadata['site_url'] ?? '')),
                    sanitize_text_field(Utils::canonicalSiteUrl())
                ));
                status_header(200);
                die();
            }

            // Only process orders created with this gateway to avoid updating unrelated orders.
            if ($order->get_payment_method() !== $this->id) {
                wc_get_logger()->log('info', sprintf(
                    '[checkForWebhook] Matched order %d but payment method is %s. Ignoring.',
                    $order->get_id(),
                    sanitize_text_field($order->get_payment_method())
                ));
                status_header(200);
                die();
            }

            $result = $this->processWebhook($decoded, $eventData, $resourceData, $resourceAttributes, $paymentIntentId, $resourceMetadata, $order);

            if ($result === self::RESULT_BUSY) {
                // Another request is updating this order. Ask PayMongo to retry; the retry is cheap
                // because the order status and event ID checks make it a no-op once the order is done.
                header('Retry-After: 30');
                status_header(503);
                die();
            }

            status_header(200);
            die();
        } else {
            wc_get_logger()->log('error', '[checkForWebhook] Signature verification failed. Payload length: ' . strlen((string) $requestBody));

            if (!empty($this->webhook_secret) && isset($requestHeaders['paymongo-signature']) && false === get_transient($this->id . '_webhook_verification_failed')) {
                set_transient($this->id . '_webhook_verification_failed', true, 60 * 60); // Store for 1 hour
            }

            status_header(401);
            die();
        }
    }

    /**
     * Finds the order an event points at. A pointer is not proof of ownership: callers must also
     * pass the result through eventBelongsToOrder().
     *
     * @param array       $resourceData       The core resource data from the payload
     * @param array       $resourceAttributes The attributes of the resource data
     * @param array       $resourceMetadata   The metadata attached to the resource
     * @param string|null $paymentIntentId    The extracted payment intent ID
     *
     * @return WC_Order|false
     */
    public function findOrderForEvent($resourceData, $resourceAttributes, $resourceMetadata, $paymentIntentId)
    {
        $order = false;
        $resourceId = isset($resourceData['id']) ? sanitize_text_field((string) $resourceData['id']) : '';

        // Attempt match via reference_number
        if (!empty($resourceAttributes['reference_number']) && ctype_digit((string) $resourceAttributes['reference_number'])) {
            $order = wc_get_order(absint($resourceAttributes['reference_number']));
        }

        // Attempt match via order_id in metadata
        if (!$order && !empty($resourceMetadata['order_id'])) {
            $order = wc_get_order(absint($resourceMetadata['order_id']));
        }

        // Attempt match via Session ID for checkout_session webhooks
        if (!$order && ($resourceData['type'] ?? '') === 'checkout_session') {
            $order = $this->findOrderByMetaValue($this->id . '_checkout_session_id', $resourceId);

            if (!$order) {
                $order = $this->findOrderByMetaValue($this->id . '_checkout_id', $resourceId);
            }
        }

        // Attempt match via payment_intent_id
        if (!$order && $paymentIntentId) {
            $order = $this->findOrderByMetaValue($this->id . '_payment_intent_id', (string) $paymentIntentId);
        }

        return $order ? $order : false;
    }

    /**
     * Finds the order whose meta $key equals $value, or false.
     *
     * Uses meta_key/meta_value, which both order storages honour. A meta_query argument is silently
     * dropped by wc_get_orders() on legacy (posts) storage, which turns "no match" into "the newest
     * order". The result is also re-checked against the order's own meta, so an ignored filter can
     * never hand back an unrelated order.
     *
     * @param string $key   Order meta key
     * @param string $value Value to match; an empty value never matches
     *
     * @return WC_Order|false
     */
    public function findOrderByMetaValue($key, $value)
    {
        $value = (string) $value;
        if ($key === '' || $value === '') {
            return false;
        }

        $orders = wc_get_orders([ // lint-allow: wc_get_orders (findOrderByMetaValue)
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Lookup strictly limited to 1 result.
            'meta_key' => $key,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Lookup strictly limited to 1 result.
            'meta_value' => $value,
            'limit' => 1,
        ]);

        if (empty($orders) || !($orders[0] instanceof WC_Order)) {
            return false;
        }

        return ((string) $orders[0]->get_meta($key) === $value) ? $orders[0] : false;
    }

    /**
     * Whether an event is provably this order's: it is for the order's own checkout session or
     * payment intent, or it carries our agent and this order's ID (and, when present, this site's URL) in its
     * metadata (which keeps an older session of the same order working; its amount is checked when the payment is applied).
     *
     * @param WC_Order    $order            The order the lookup returned
     * @param array       $resourceData     The core resource data from the payload
     * @param array       $resourceMetadata The metadata attached to the resource
     * @param string|null $paymentIntentId  The extracted payment intent ID
     *
     * @return bool
     */
    public function eventBelongsToOrder($order, $resourceData, $resourceMetadata, $paymentIntentId)
    {
        $resourceId = isset($resourceData['id']) ? (string) $resourceData['id'] : '';

        if ($resourceId !== '' && ($resourceData['type'] ?? '') === 'checkout_session') {
            foreach (['_checkout_session_id', '_checkout_id'] as $suffix) {
                if ((string) $order->get_meta($this->id . $suffix) === $resourceId) {
                    return true;
                }
            }
        }

        $paymentIntentId = (string) $paymentIntentId;
        if ($paymentIntentId !== '' && (string) $order->get_meta($this->id . '_payment_intent_id') === $paymentIntentId) {
            return true;
        }

        if (!isset($resourceMetadata['agent'], $resourceMetadata['order_id'])
            || (string) $resourceMetadata['agent'] !== $this->agent
            || (string) $resourceMetadata['order_id'] !== (string) $order->get_id()) {
            return false;
        }

        // Another site on the same PayMongo account can send our agent and a colliding order ID,
        // so when the session says which site made it, that site must be this one.
        // Older sessions without site_url are still checked by store_name downstream.
        if (!empty($resourceMetadata['site_url']) && !Utils::isThisSite($resourceMetadata['site_url'])) {
            return false;
        }

        return true;
    }

    /**
     * Actual Processing of webhook request
     * 
     * @param array        $decoded            The full decoded JSON request body
     * @param array        $eventData          The event attributes from the payload
     * @param array        $resourceData       The core resource data from the payload
     * @param array        $resourceAttributes The attributes of the resource data
     * @param string|null  $paymentIntentId    The extracted payment intent ID
     * @param array        $resourceMetadata   The metadata attached to the resource
     * @param WC_Order     $order              The matched WooCommerce order instance
     * 
     * @return string One of the RESULT_* constants. RESULT_BUSY means the event was not applied and
     *                 should be retried by PayMongo.
     * 
     * @link  https://developers.paymongo.com/docs/webhooks-2#section-2-respond-to-the-webhook-event
     * @since 1.0.0
     */
    public function processWebhook($decoded, $eventData, $resourceData, $resourceAttributes, $paymentIntentId, $resourceMetadata, $order)
    {
        $eventType = $eventData['type'] ?? '';

        $validEventTypes = [
            'payment.paid',
            'checkout_session.payment.paid',
            'payment.failed',
        ];

        if (!in_array($eventType, $validEventTypes, true)) {
            wc_get_logger()->log('info', sprintf(
                '[processWebhook] Passthrough/Unhandled event type %s',
                sanitize_text_field((string) $eventType)
            ));
            return self::RESULT_IGNORED;
        }

        if ($this->debugMode) {
            // Log identifiers only; the full payload carries customer billing details.
            wc_get_logger()->log('info', sprintf(
                '[processWebhook] Webhook event %s (%s) for resource %s',
                sanitize_text_field((string) ($decoded['data']['id'] ?? '')),
                sanitize_text_field((string) $eventType),
                sanitize_text_field((string) ($resourceData['id'] ?? ''))
            ));
        }

        $order_id = $order->get_id();

        // Update intent ID if mismatch
        if ($paymentIntentId && $order->get_meta($this->id . '_payment_intent_id') !== $paymentIntentId) {
            $order->update_meta_data($this->id . '_payment_intent_id', $paymentIntentId);
            $order->save_meta_data();
        }

        if ($eventType === 'payment.paid' || $eventType === 'checkout_session.payment.paid') {
            // Serialize with other webhooks and the manual verify action for this order. If the lock
            // is busy, do not drop the event: report it so PayMongo retries after the holder is done.
            if (!$this->utils->acquireOrderLock($order_id)) {
                wc_get_logger()->log('info', sprintf(
                    '[processWebhook] Order %d is being updated by another request. Asking PayMongo to retry.',
                    $order_id
                ));
                return self::RESULT_BUSY;
            }

            try {
                $eventId = isset($decoded['data']['id']) ? sanitize_text_field((string) $decoded['data']['id']) : '';
                $this->processPaidEvent($eventId, $eventType, $resourceData, $resourceAttributes, $resourceMetadata, $order_id);
            } finally {
                $this->utils->releaseOrderLock($order_id);
            }

            return self::RESULT_HANDLED;
        }

        if ($eventType === 'payment.failed') {
            wc_get_logger()->log('info', sprintf(
                '[processWebhook] event: payment.failed for order ID %d',
                $order_id
            ));

            // Skip update if already processing, completed, held for review, or already failed/cancelled
            if ($order->has_status(['failed', 'cancelled', 'processing', 'completed', 'on-hold'])) {
                return self::RESULT_HANDLED;
            }

            // Extract the failure reason
            $reason = 'not specified';

            // Check for failure reason in the root attributes (if webhook payload is a direct payment)
            if (!empty($resourceAttributes['failed_message'])) {
                $reason = sanitize_text_field((string) $resourceAttributes['failed_message']);
            } elseif (!empty($resourceAttributes['errors']) && is_array($resourceAttributes['errors']) && isset($resourceAttributes['errors'][0]['detail'])) {
                $reason = sanitize_text_field((string) $resourceAttributes['errors'][0]['detail']);
            }

            // Check for failure reason in payments array (if webhook payload is a checkout_session)
            if (!empty($resourceAttributes['payments']) && isset($resourceAttributes['payments'][0])) {
                $paymentObj = $resourceAttributes['payments'][0];
                if (!empty($paymentObj['attributes']['failed_message'])) {
                    $reason = sanitize_text_field((string) $paymentObj['attributes']['failed_message']);
                } elseif (!empty($paymentObj['attributes']['errors']) && is_array($paymentObj['attributes']['errors']) && isset($paymentObj['attributes']['errors'][0]['detail'])) {
                    $reason = sanitize_text_field((string) $paymentObj['attributes']['errors'][0]['detail']);
                }
            }

            // Format the specific note text
            $note = sprintf('Payment failed via PayMongo. Reason: %s', sanitize_text_field((string) $reason));

            // Update status to 'failed' and write the order note simultaneously
            $order->update_status('failed', $note, true);

            $amount = $resourceAttributes['amount'] ?? 0;
            $method = $resourceAttributes['source']['type'] ?? '';
            $paymentId = $resourceData['id'] ?? '';

            // Override with actual payment details if nested inside a checkout_session payload
            if (isset($paymentObj)) {
                $paymentId = $paymentObj['id'] ?? $paymentId;
                $amount = $paymentObj['attributes']['amount'] ?? $amount;
                $method = $paymentObj['attributes']['source']['type'] ?? $method;
            }

            // Ensure the action hook fires with the actual payment resource, not the session resource
            $actionResource = isset($paymentObj) ? $paymentObj : $resourceData;
            $this->utils->callAction('cynder_paymongo_failed_payment', $actionResource);

            return self::RESULT_HANDLED;
        }

        return self::RESULT_IGNORED;
    }

    /**
     * Completes an order for a paid event. Must be called while holding the order lock.
     *
     * @param string $eventId            PayMongo event ID (used to ignore replayed deliveries)
     * @param string $eventType          payment.paid or checkout_session.payment.paid
     * @param array  $resourceData       The core resource data from the payload
     * @param array  $resourceAttributes The attributes of the resource data
     * @param array  $resourceMetadata   The metadata attached to the resource
     * @param int    $order_id           The matched WooCommerce order ID
     *
     * @return void
     */
    protected function processPaidEvent($eventId, $eventType, $resourceData, $resourceAttributes, $resourceMetadata, $order_id)
    {
        // Re-read the order now that we hold the lock; another request may have completed it.
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        $processed = (array) $order->get_meta(self::PROCESSED_EVENTS_META);
        if ($eventId !== '' && in_array($eventId, $processed, true)) {
            wc_get_logger()->log('info', sprintf('[processWebhook] Event %s was already applied to order %d. Ignoring replay.', $eventId, $order_id));
            return;
        }

        $this->applyPaidEvent($order, $eventType, $resourceData, $resourceAttributes, $resourceMetadata);

        // Remember the event only once it has been fully handled; an exception above leaves it
        // unrecorded so PayMongo's retry is processed.
        if ($eventId !== '') {
            $order = wc_get_order($order_id);
            if ($order) {
                $processed = array_slice(array_merge(array_filter($processed, 'is_string'), array($eventId)), -self::PROCESSED_EVENTS_MAX);
                $order->update_meta_data(self::PROCESSED_EVENTS_META, $processed);
                $order->save_meta_data();
            }
        }
    }

    /**
     * @param \WC_Order $order The order, freshly read under the lock.
     */
    private function applyPaidEvent($order, $eventType, $resourceData, $resourceAttributes, $resourceMetadata)
    {
        $order_id = $order->get_id();

        // Extract Payment Details
        $amount = $resourceAttributes['amount'] ?? null;
        $currency = $resourceAttributes['currency'] ?? '';
        $method = $resourceAttributes['source']['type'] ?? '';
        $paymentId = $resourceData['id'] ?? '';
        $ref = $resourceAttributes['reference_number'] ?? '';

        if ($eventType === 'checkout_session.payment.paid') {
            if (!empty($resourceAttributes['payments']) && isset($resourceAttributes['payments'][0])) {
                $paymentObj = $resourceAttributes['payments'][0];
                $paymentId = $paymentObj['id'] ?? $paymentId;
                $amount = $paymentObj['attributes']['amount'] ?? $amount;
                $currency = $paymentObj['attributes']['currency'] ?? $currency;
                $method = $paymentObj['attributes']['source']['type'] ?? $method;
            }
        }

        // A payment that lands after the order was cancelled (e.g. hold-stock timeout) needs a human.
        if ($order->has_status('cancelled')) {
            wc_get_logger()->log('error', sprintf(
                '[processWebhook] Payment %s received for cancelled order %d. Not reopening the order; review and refund if needed.',
                sanitize_text_field((string) $paymentId),
                $order_id
            ));
            $order->add_order_note(sprintf(
                /* translators: %s: PayMongo payment ID */
                __('PayMongo reported a successful payment (%s) after this order was cancelled. The order was not reopened. Please review and refund the customer if needed.', 'paymongo-hosted-checkout-for-woocommerce'),
                sanitize_text_field((string) $paymentId)
            ));
            return;
        }

        // Idempotency: skip if the order is already "Processing" or beyond, or already held for this same payment
        if (!$this->utils->isOrderOpenForPayment($order, (string) $paymentId)) {
            // A repeat of the same payment is idempotent. A *different* payment on a paid order is a
            // double charge (e.g. a second tab paid before the old session expired) and needs a human.
            $existingPaymentId = (string) $order->get_transaction_id();
            if (
                (string) $paymentId !== ''
                && $existingPaymentId !== ''
                && $existingPaymentId !== (string) $paymentId
                && $order->has_status(array('processing', 'completed'))
            ) {
                wc_get_logger()->log('warning', sprintf(
                    '[processWebhook] Additional payment %s received for order %d, already paid by %s.',
                    sanitize_text_field((string) $paymentId),
                    $order_id,
                    sanitize_text_field($existingPaymentId)
                ));
                $order->add_order_note(sprintf(
                    /* translators: 1: new PayMongo payment ID, 2: existing PayMongo payment ID */
                    __('PayMongo reported an additional successful payment (%1$s) for an order already paid by %2$s. Please review and refund the duplicate.', 'paymongo-hosted-checkout-for-woocommerce'),
                    sanitize_text_field((string) $paymentId),
                    sanitize_text_field($existingPaymentId)
                ));
                return;
            }

            wc_get_logger()->log('info', sprintf(
                '[processWebhook] Order %d already processed. Status: %s. Skipping update.',
                $order_id,
                sanitize_text_field($order->get_status())
            ));
            return;
        }

        wc_get_logger()->log('info', sprintf(
            '[processWebhook] Processing successful payment event for order %d',
            $order_id
        ));

        if (empty($ref)) {
            $ref = $resourceMetadata['order_id'] ?? $order_id;
        }

        $amountFormatted = number_format((is_numeric($amount) ? (int) $amount : 0) / 100, 2, '.', ',');

        if (!empty($method)) {
            $order->update_meta_data($this->id . '_source_type', sanitize_key($method));
            $order->save_meta_data();
        }

        // Never complete an order for less than its total, or in another currency. This also covers
        // a customer paying an older, cheaper checkout session for an order whose cart has since grown.
        $mismatch = $this->utils->getPaymentMismatch($order, $amount, (string) $currency);
        if ($mismatch !== '') {
            wc_get_logger()->log('error', sprintf(
                '[processWebhook] Payment %s does not match order %d: %s',
                sanitize_text_field((string) $paymentId),
                $order_id,
                $mismatch
            ));
            $this->utils->holdMismatchedPayment($order, (string) $paymentId, $amount, $mismatch);
            return;
        }

        $hcp_settings = get_option('woocommerce_' . $this->id . '_settings', array());
        $this->utils->noteOverpayment($order, $amount, is_array($hcp_settings) && ($hcp_settings['pass_on_fees'] ?? 'no') === 'yes');

        // Add custom private order note based on exact AC requirements
        $note = sprintf(
            'Payment confirmed by PayMongo. Payment ID: %s, Reference: %s, Method: %s, Amount: ₱%s',
            sanitize_text_field((string) $paymentId),
            sanitize_text_field((string) $ref),
            sanitize_text_field((string) $method),
            sanitize_text_field((string) $amountFormatted)
        );
        $order->add_order_note($note);

        // Use the utility method to complete payment, which calls payment_complete()
        // natively setting the order to 'processing', reducing stock, logging paid dates, and handling invoices.
        $this->utils->completeOrder($order, $paymentId, $this->sendInvoice);

        $actionResource = ($eventType === 'checkout_session.payment.paid' && isset($paymentObj)) ? $paymentObj : $resourceData;
        $this->utils->callAction('cynder_paymongo_successful_payment', $actionResource);
    }

    /**
     * Checks if request is from paymongo servers
     * 
     * @param string $payload Source data from event data sent by paymongo
     * @param array $headers Request headers
     * 
     * @return bool
     * 
     * @link  https://developers.paymongo.com/docs/webhooks-2#section-3-securing-a-webhook-optional-but-highly-recommended
     * @since 1.0.0
     */
    public function isValidRequest($payload, $headers)
    {
        // get saved webhook secret
        $webhookSecret = $this->webhook_secret;

        if (empty($webhookSecret)) {
            wc_get_logger()->log('error', '[isValidRequest] Webhook signature verification failed: webhook secret is empty or not configured.');
            return false;
        }

        // manually created raw signature
        $rawSignature = $this->assembleSignature($payload, $headers);

        // Signature values are never logged: the computed HMAC is a valid signature for this body.
        $encryptedSignature = hash_hmac('sha256', $rawSignature, $webhookSecret);

        $requestSignature = $this->testmode ?
            $this->getFromPayMongoSignature('test', $headers)
            : $this->getFromPayMongoSignature('live', $headers);

        return hash_equals((string) $encryptedSignature, (string) $requestSignature);
    }

    /**
     * Combines timestamp and payload to be hashed
     * 
     * @param string $payload Source data from event data sent by paymongo
     * @param array $headers request headers
     * 
     * @return string
     * 
     * @link  https://developers.paymongo.com/docs/webhooks-2#section-3-securing-a-webhook-optional-but-highly-recommended
     * @since 1.0.0
     */
    public function assembleSignature($payload, $headers)
    {
        $timestamp = $this->getFromPayMongoSignature('timestamp', $headers);

        $raw = $timestamp . '.' . $payload;

        return $raw;
    }

    /**
     * Get Property from PayMongo-Signature Header
     *
     * @param string $key     values('timestamp', 'live', 'test')
     * @param array  $headers request headers
     * @return string
     * @link  https://developers.paymongo.com/docs/webhooks-2#section-3-securing-a-webhook-optional-but-highly-recommended
     * @since 1.0.0
     */
    public function getFromPayMongoSignature($key, $headers)
    {
        // Guard against missing header
        if (!isset($headers["paymongo-signature"])) {
            return '';
        }

        $signature = $headers["paymongo-signature"];
        $explodedSignature = explode(',', $signature);

        $parsedSignatures = array();

        // Dynamically parse all comma-delimited key/value pairs
        foreach ($explodedSignature as $sigPart) {
            $parts = explode('=', trim($sigPart), 2);
            if (count($parts) === 2) {
                $parsedSignatures[$parts[0]] = $parts[1];
            }
        }

        // Map our internal keys to PayMongo's actual signature keys
        $paymongoKeys = array(
            'timestamp' => 't',
            'test' => 'te',
            'live' => 'li'
        );

        if (isset($paymongoKeys[$key]) && isset($parsedSignatures[$paymongoKeys[$key]])) {
            return $parsedSignatures[$paymongoKeys[$key]];
        }

        return '';
    }

    /** 
     * Gets request headers
     *
     * @return array
     * 
     * @since 1.0.0
     */
    public function getRequestHeaders()
    {
        $headers = array();

        if (!function_exists('getallheaders')) {
            foreach ($_SERVER as $name => $value) {
                if ('HTTP_' === substr($name, 0, 5)) {
                    $headerKey = str_replace(
                        ' ',
                        '-',
                        strtolower(str_replace('_', ' ', substr($name, 5)))
                    );
                    $headers[$headerKey] = wp_unslash($value);
                }
            }
        } else {
            $originalHeaders = getallheaders();

            foreach ((array) $originalHeaders as $key => $value) {
                $headers[strtolower($key)] = $value;
            }
        }

        return $headers;
    }

    /** 
     * Get Order by meta values
     *
     * @param string $metaKey Metadata key
     * @param string $metaValue Metadata value
     *
     * @return WC_Order|false
     *
     * @since 1.5.0
     */
    public function getOrderByMeta($metaKey, $metaValue)
    {
        $order = $this->findOrderByMetaValue((string) $metaKey, (string) $metaValue);

        if (!$order) {
            wc_get_logger()->log('error', sprintf(
                '[getOrderByMeta] Failed to find order with metadata ID %s %s',
                sanitize_text_field((string) $metaKey),
                sanitize_text_field((string) $metaValue)
            ));
            return false;
        }

        return $order;
    }

    public function queryOrderBySource($query, $query_vars)
    {
        // Map the custom query variables to the actual stored meta keys
        $metaKeyMapping = [
            'source_id'                  => $this->id . '_source_id',
            'paymongo_payment_intent_id' => $this->id . '_payment_intent_id',
        ];

        foreach ($metaKeyMapping as $queryVar => $metaKey) {
            if (!empty($query_vars[$queryVar])) {
                // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Required to map custom gateway variables to WC queries.
                $query['meta_query'] = isset($query['meta_query']) ? $query['meta_query'] : [];
                $query['meta_query'][] = array(
                    'key' => $metaKey,
                    'value' => sanitize_text_field($query_vars[$queryVar]),
                );
                // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
            }
        }

        return $query;
    }

    /**
     * Map custom query variables to meta_query for HPOS (High-Performance Order Storage).
     *
     * @param array $args The arguments passed to WC_Order_Query.
     * @return array
     */
    public function queryOrderBySourceHpos($args)
    {
        // Map the custom query variables to the actual stored meta keys
        $metaKeyMapping = [
            'source_id'                  => $this->id . '_source_id',
            'paymongo_payment_intent_id' => $this->id . '_payment_intent_id',
        ];

        foreach ($metaKeyMapping as $queryVar => $metaKey) {
            if (!empty($args[$queryVar])) {
                // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Required to map custom gateway variables to HPOS queries.
                $args['meta_query'] = isset($args['meta_query']) ? $args['meta_query'] : [];
                $args['meta_query'][] = array(
                    'key'   => $metaKey,
                    'value' => sanitize_text_field($args[$queryVar]),
                );
                unset($args[$queryVar]);
                // phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
            }
        }
        return $args;
    }
}

Cynder_Hosted_Plugin_Webhook_Handler::getInstance();