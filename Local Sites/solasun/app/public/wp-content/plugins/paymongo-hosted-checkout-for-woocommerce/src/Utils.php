<?php

namespace Cynder\WP;

class Utils {
    public function log($level, $message) {
        wc_get_logger()->log($level, $message);
    }

    public function addNotice($level, $message) {
        wc_add_notice($message, $level);
    }

    public function humanize($message) {
        return wc_print_r($message, true);
    }

    public function callAction($action, ...$args) {
        call_user_func_array('do_action', array_merge([$action], $args));
    }

    public function sendInvoice($order_id) {
        global $woocommerce;
        $woocommerce->mailer()->emails['WC_Email_Customer_Invoice']->trigger($order_id);
    }

    public function reduceStockLevels($order_id) {
         wc_reduce_stock_levels($order_id);
    }

    public function emptyCart() {
        global $woocommerce;
        $woocommerce->cart->empty_cart();
    }

    /** @var array<int,string> Lock values this instance holds, keyed by order ID. */
    private $held_locks = array();

    /**
     * Takes a short-lived per-order lock so concurrent webhooks (or a webhook and a manual
     * verify) cannot complete the same order twice. INSERT IGNORE on the unique option_name
     * is atomic, unlike add_option(). A lock older than its TTL is treated as abandoned.
     *
     * The stored value is "<expiry>:<token>"; the token lets releaseOrderLock() delete only
     * the lock this instance took, never one a later request took over after expiry.
     *
     * @return bool True if the lock was acquired.
     */
    public function acquireOrderLock($order_id, $ttl = 60) {
        global $wpdb;

        $order_id = absint($order_id);
        $name = 'paymongo_hcp_lock_' . $order_id;
        $value = (time() + (int) $ttl) . ':' . wp_generate_password(16, false);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock; must bypass the options cache.
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $name,
                $value
            ));

            if ($inserted) {
                $this->held_locks[$order_id] = $value;
                return true;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock; must bypass the options cache.
            $existing = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));

            // (int) of "<expiry>:<token>" is the expiry; a bare timestamp value works the same way.
            if ($existing === null || (int) $existing >= time()) {
                return false;
            }

            // Only delete the exact stale lock we read, so a lock taken meanwhile is left alone.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock; must bypass the options cache.
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $existing));
        }

        return false;
    }

    /**
     * Releases a lock taken by this instance. A lock that expired and was taken over by another
     * request is left alone.
     */
    public function releaseOrderLock($order_id) {
        global $wpdb;

        $order_id = absint($order_id);
        if (!isset($this->held_locks[$order_id])) {
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock; must bypass the options cache.
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
            'paymongo_hcp_lock_' . $order_id,
            $this->held_locks[$order_id]
        ));
        unset($this->held_locks[$order_id]);
    }

    /**
     * Whether a paid payment may complete this order. Shared by the webhook and the admin
     * "Verify Payment" action so the two cannot disagree. Call it while holding the order lock.
     *
     * Open: pending, failed (a payment that later succeeded), and on-hold for a *different*
     * payment (e.g. underpaid first, paid in full later). Not open: processing, completed,
     * refunded, cancelled, or on-hold for this same payment.
     *
     * @param \WC_Order $order
     * @param string    $payment_id PayMongo payment ID being applied.
     */
    public function isOrderOpenForPayment($order, $payment_id) {
        if ($order->has_status(array('processing', 'completed', 'refunded', 'cancelled'))) {
            return false;
        }

        if ($order->has_status('on-hold') && $payment_id !== '' && $order->get_transaction_id() === (string) $payment_id) {
            return false;
        }

        return true;
    }

    /**
     * Puts an order on hold for a payment that does not match it, with an explanatory note.
     *
     * @param \WC_Order $order
     * @param string    $payment_id
     * @param int|string $amount_cents Amount PayMongo reported, in centavos (may be non-numeric).
     * @param string    $mismatch   Reason from getPaymentMismatch().
     */
    public function holdMismatchedPayment($order, $payment_id, $amount_cents, $mismatch) {
        $order->set_transaction_id(sanitize_text_field((string) $payment_id));
        $order->update_status('on-hold', sprintf(
            /* translators: 1: PayMongo payment ID, 2: amount paid, 3: mismatch reason */
            __('PayMongo payment %1$s (₱%2$s) was received but does not match this order: %3$s The order was put on hold for review.', 'paymongo-hosted-checkout-for-woocommerce'),
            sanitize_text_field((string) $payment_id),
            number_format((is_numeric($amount_cents) ? (int) $amount_cents : 0) / 100, 2, '.', ','),
            $mismatch
        ));
    }

    /**
     * Reduces a site URL to "host/path" (lowercase, no scheme, no leading www.) so the same site
     * compares equal across http/https and www differences.
     */
    public static function normalizeSiteUrl($url) {
        $parts = wp_parse_url(trim((string) $url));
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }

        $host = strtolower((string) $parts['host']);
        if (strpos($host, 'www.') === 0) {
            $host = substr($host, 4);
        }

        return $host . untrailingslashit($parts['path'] ?? '');
    }

    /**
     * This site's canonical URL. Unfiltered on purpose: language and multisite plugins (WPML,
     * Polylang) and some proxy setups rewrite home_url() per request, so a session created on
     * /fil/ would not match a webhook that arrives with no language context.
     */
    public static function canonicalSiteUrl() {
        $url = (string) get_option('home');
        if ($url === '') {
            $url = home_url();
        }

        return untrailingslashit($url);
    }

    /**
     * Whether a site_url taken from PayMongo metadata is this site.
     */
    public static function isThisSite($url) {
        return self::normalizeSiteUrl($url) === self::normalizeSiteUrl(self::canonicalSiteUrl());
    }

    /**
     * Leaves a note when PayMongo reports more than the order total. The payment is still accepted
     * (passed-on fees legitimately raise it), but a shrunken cart paid through an older, dearer
     * session lands here too, so the merchant gets a trace to act on.
     *
     * @param \WC_Order  $order
     * @param int|string $amount_cents Amount PayMongo reports as paid, in centavos.
     * @param bool       $pass_on_fees Whether "Pass on Fees" is enabled; the overage is expected then, so no note.
     */
    public function noteOverpayment($order, $amount_cents, $pass_on_fees = false) {
        if ($pass_on_fees) {
            return;
        }

        $expected_cents = (int) round((float) $order->get_total() * 100);
        if (!is_numeric($amount_cents) || (int) $amount_cents <= $expected_cents) {
            return;
        }

        $order->add_order_note(sprintf(
            /* translators: 1: amount paid, 2: order total, 3: difference */
            __('PayMongo payment (₱%1$s) exceeds the order total (₱%2$s) by ₱%3$s. Review for a partial refund.', 'paymongo-hosted-checkout-for-woocommerce'),
            number_format((int) $amount_cents / 100, 2, '.', ','),
            number_format($expected_cents / 100, 2, '.', ','),
            number_format(((int) $amount_cents - $expected_cents) / 100, 2, '.', ',')
        ));
    }

    /**
     * Checks a PayMongo payment against the order it is about to complete.
     *
     * The paid amount may exceed the order total when processing fees are passed on to the
     * customer, so only an underpayment is rejected.
     *
     * @param \WC_Order $order
     * @param int|string $amount_cents Amount PayMongo reports as paid, in centavos.
     * @param string     $currency     Currency PayMongo reports; empty counts as a mismatch.
     *
     * @return string Reason the payment does not match, or an empty string when it does.
     */
    public function getPaymentMismatch($order, $amount_cents, $currency = '') {
        $expected_cents = (int) round((float) $order->get_total() * 100);

        if (!is_numeric($amount_cents) || (int) $amount_cents < $expected_cents) {
            return sprintf(
                /* translators: 1: amount paid in centavos (or the word "missing"), 2: order total in centavos */
                __('Paid amount (%1$s centavos) is less than the order total (%2$d centavos).', 'paymongo-hosted-checkout-for-woocommerce'),
                is_numeric($amount_cents) ? (string) (int) $amount_cents : _x('missing', 'payment amount not reported by PayMongo', 'paymongo-hosted-checkout-for-woocommerce'),
                $expected_cents
            );
        }

        // Fail closed: PayMongo Hosted Checkout only charges in PHP, so the payment must say it is
        // PHP (a missing currency is a mismatch) and the order must be a PHP order. Comparing both
        // to PHP, not to each other, stops a PHP payment from completing e.g. a USD order with the
        // same numeric total.
        $paid_currency = strtoupper((string) $currency);
        $order_currency = strtoupper((string) $order->get_currency());
        $required = Cynder_Hosted_Checkout_Plugin_Gateway::CURRENCY;

        if ($order_currency !== $required) {
            return sprintf(
                /* translators: 1: order currency code, e.g. USD, 2: required currency code (PHP, Philippine pesos) */
                __('The order is in %1$s, but PayMongo only accepts payments in %2$s.', 'paymongo-hosted-checkout-for-woocommerce'),
                sanitize_text_field($order_currency),
                $required
            );
        }

        if ($paid_currency === '') {
            return sprintf(
                /* translators: %s: required currency code (PHP, Philippine pesos) */
                __('PayMongo did not report the payment currency, so it could not be confirmed as %s.', 'paymongo-hosted-checkout-for-woocommerce'),
                $required
            );
        }

        if ($paid_currency !== $required) {
            return sprintf(
                /* translators: 1: currency code PayMongo reported, 2: required currency code (PHP, Philippine pesos) */
                __('PayMongo reported the payment in %1$s, not %2$s.', 'paymongo-hosted-checkout-for-woocommerce'),
                sanitize_text_field($paid_currency),
                $required
            );
        }

        return '';
    }

    public function completeOrder($order, $payment_id, $send_invoice) {
        global $woocommerce;
        $order_id = $order->get_id();

        // payment_complete() already reduces stock (respecting woocommerce_payment_complete_reduce_order_stock).
        $order->payment_complete($payment_id);

        if ($send_invoice) {
            $woocommerce->mailer()->emails['WC_Email_Customer_Invoice']->trigger($order_id);
        }
    }
}