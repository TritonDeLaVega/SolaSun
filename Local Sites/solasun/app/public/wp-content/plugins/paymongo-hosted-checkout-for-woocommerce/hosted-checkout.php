<?php
/**
 * Plugin Name:     PayMongo Hosted Checkout for WooCommerce
 * Description:     Accept Cards, GCash, GrabPay, Maya, and more — all through a single PayMongo Hosted Checkout integration for WooCommerce.
 * Author:          Cynder
 * Author URI:      https://www.cynder.io
 * Version:         1.3.2
 * Requires Plugins: woocommerce
 * Requires PHP:    7.4
 * Text Domain:     paymongo-hosted-checkout-for-woocommerce
 * License:         GPLv2 or later
 * License URI:     https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package         Cynder_Wp
 */

namespace Cynder\WP\PayMongo;

use WC_Order;
use WC_Payment_Gateway;

require plugin_dir_path(__FILE__) . '/vendor/autoload.php';

/**
 * Prevents direct access of the file from a file browser in case the
 * .htaccess restrictions are messed up for the WordPress instance
 */
if (!defined('ABSPATH')) {
	exit;
}

const PLUGIN_ID     = 'paymongo_hcp';
const GATEWAY_CLASS = '\Cynder\WP\Cynder_Hosted_Checkout_Plugin_Gateway';
const CLIENT_CLASS  = '\Cynder\WP\Cynder_Hosted_Checkout_Plugin_Client';

/**
 * Lifecycle Hooks
 */
function cynder_hcpw_activate_plugin()
{
	/**
	 * Do something after activating the plugin post-installation
	 *
	 * NOTE: This only runs after clicking the button Activate post-installation
	 */
}
register_activation_hook(__FILE__, __NAMESPACE__ . '\cynder_hcpw_activate_plugin');

function cynder_hcpw_deactivate_plugin()
{
	/**
	 * Preserve settings upon deactivation
	 * We do not delete 'woocommerce_paymongo_hcp_settings' here.
	 */

	// Unschedule the asynchronous capability refresh event to prevent orphaned cron jobs
	wp_clear_scheduled_hook(PLUGIN_ID . '_refresh_capabilities_async');
}
register_deactivation_hook(__FILE__, __NAMESPACE__ . '\cynder_hcpw_deactivate_plugin');

function cynder_hcpw_uninstall()
{
	/**
	 * Clean up all options/settings when the plugin is uninstalled
	 */
	delete_option('woocommerce_' . PLUGIN_ID . '_settings');

	// Unschedule the asynchronous capability refresh event to prevent orphaned cron jobs
	wp_clear_scheduled_hook(PLUGIN_ID . '_refresh_capabilities_async');
}
register_uninstall_hook(__FILE__, __NAMESPACE__ . '\cynder_hcpw_uninstall');

/**
 * Dependency & Notice Hooks
 */
function check_woocommerce_dependency()
{
	if (!class_exists('WooCommerce')) {
		if (!function_exists('deactivate_plugins')) {
			require_once constant('ABSPATH') . 'wp-admin/includes/plugin.php';
		}

		deactivate_plugins(plugin_basename(__FILE__));

		set_transient(PLUGIN_ID . '_woocommerce_inactive', true);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- We are only unsetting a URL variable to hide a UI message; no sensitive action or database change is occurring.
		if (isset($_GET['activate'])) {
			unset($_GET['activate']);
		}
	}
}
add_action('admin_init', __NAMESPACE__ . '\check_woocommerce_dependency');

function webhook_failure_notice()
{
	if (!current_user_can('manage_woocommerce')) {
		return;
	}

	if (get_transient(PLUGIN_ID . '_webhook_verification_failed')) {
		// Delete it immediately so it only shows once
		delete_transient(PLUGIN_ID . '_webhook_verification_failed');
		?>
		<div class="error notice is-dismissible">
			<p><?php esc_html_e('Security Alert: A PayMongo webhook request failed signature verification and was rejected (HTTP 401). Please verify your webhook secret keys in the gateway settings.', 'paymongo-hosted-checkout-for-woocommerce'); ?>
			</p>
		</div>
		<?php
	}
}
add_action('admin_notices', __NAMESPACE__ . '\webhook_failure_notice');

function woocommerce_inactive_notice()
{
	if (get_transient(PLUGIN_ID . '_woocommerce_inactive')) {
		delete_transient(PLUGIN_ID . '_woocommerce_inactive');
		?>
		<div class="error notice is-dismissible">
			<p><?php esc_html_e('PayMongo Hosted Checkout for WooCommerce requires WooCommerce to be installed and active. The plugin has been automatically deactivated.', 'paymongo-hosted-checkout-for-woocommerce'); ?>
			</p>
		</div>
		<?php
	}
}
add_action('admin_notices', __NAMESPACE__ . '\woocommerce_inactive_notice');

/**
 * Plugin Initialization
 */
function cynder_hcpw_load_plugin()
{
	if (!class_exists('PayMongo_HCPW_Plugin')):
		class PayMongo_HCPW_Plugin
		{
			private static $_instance;

			public static function getInstance()
			{
				if (null === self::$_instance) {
					self::$_instance = new self();
				}

				return self::$_instance;
			}

			public function __construct()
			{

			}

			public static function checkUpdate()
			{
				if (!is_plugin_active(plugin_basename(__FILE__)))
					return;

				if (!defined('IFRAME_REQUEST')) {
					// TO-DO: Create update function for updating version
				}
			}
		}

		PayMongo_HCPW_Plugin::getInstance();
	endif;

}

add_action('admin_init', __NAMESPACE__ . '\cynder_hcpw_load_plugin');

/**
 * Gateway Registration and Initialization
 */
function cynder_hcpw_gateway_init()
{
	if (!class_exists('WC_Payment_Gateway')) {
		return;
	}

	include_once dirname(__FILE__) . '/src/HostedCheckoutPluginGateway.php';

	if (!defined('CYNDER_HOSTED_CHECKOUT_PLUGIN_VERSION')) {
        define('CYNDER_HOSTED_CHECKOUT_PLUGIN_VERSION', '1.3.2');
    }

	if (!class_exists(__NAMESPACE__ . '\My_Payment_Service')):
		class My_Payment_Service
		{
			private static $_instance;

			public static function getInstance()
			{
				if (null === self::$_instance) {
					self::$_instance = new self();
				}
				return self::$_instance;
			}

			private function __clone()
			{

			}

			public function __wakeup()
			{

			}

			private function __construct()
			{
				add_action('admin_init', array($this, 'install'));

				/** Initialize the payment service class */
				$this->init();
			}

			public function init()
			{
				/**
				 * For WooCommerce version 3.4 onwards, this is the hook that adds your
				 * payment method to the available payment methods in WooCommerce
				 */
				include_once dirname(__FILE__) . '/src/Hosted_Checkout_Plugin_Webhook_Handlers.php';
				add_filter('woocommerce_payment_gateways', array($this, 'addGateways'));

				/**
				 * For WooCommerce version 3.3 and below, this is the hook that adds your
				 * payment method to the available payment methods in WooCommerce
				 */
				if (version_compare(WC_VERSION, '3.4', '<')) {
					add_filter('woocommerce_get_sections_checkout', array($this, 'filterGatewayOrderAdmin'));
				}
			}

			public function addGateways($methods)
			{
				$methods[] = GATEWAY_CLASS;
				return $methods;
			}

			public function filterGatewayOrderAdmin($sections)
			{
				/** Take note of this gateway ID string */
				unset($sections[PLUGIN_ID]);
				$sections[PLUGIN_ID] = esc_html__('PayMongo Hosted Checkout', 'paymongo-hosted-checkout-for-woocommerce');
				return $sections;
			}

			public function install()
			{
				if (!is_plugin_active(plugin_basename(__FILE__))) {
					return;
				}
			}
		}

		My_Payment_Service::getInstance();
	endif;

	add_action('wp_ajax_'.PLUGIN_ID .'_reveal_key', function () {
		$class = GATEWAY_CLASS;
        $gateway = $class::getInstance();
        $gateway->ajax_reveal_key();
    });

    add_action(PLUGIN_ID . '_refresh_capabilities_async', function () {
        if (class_exists(GATEWAY_CLASS)) {
			$class = GATEWAY_CLASS;
            $gateway = $class::getInstance();
            $gateway->async_refresh_capabilities();
        }
    });

	add_filter('woocommerce_order_actions', __NAMESPACE__ . '\add_verify_payment_action', 10, 2);
    add_action('woocommerce_order_action_' . PLUGIN_ID . '_verify_payment', __NAMESPACE__ . '\process_verify_payment');

    add_filter('woocommerce_order_actions', __NAMESPACE__ . '\add_full_refund_action', 10, 2);
    add_action('woocommerce_order_action_' . PLUGIN_ID . '_full_refund', __NAMESPACE__ . '\process_full_refund_action');
}
add_action('plugins_loaded', __NAMESPACE__ . '\cynder_hcpw_gateway_init', 11);

/**
 * Order Actions: Verify Payment
 */
function add_verify_payment_action($actions, $order = null)
{
	if (!$order && isset($GLOBALS['theorder'])) {
		$order = $GLOBALS['theorder'];
	}

	// Visible only for PayMongo orders that a payment could still complete: pending, failed, or on hold.
	if (
		$order instanceof WC_Order
		&& $order->get_payment_method() === PLUGIN_ID
		&& $order->has_status(array('pending', 'failed', 'on-hold'))
		&& current_user_can('edit_shop_order', $order->get_id())
	) {
		$actions[PLUGIN_ID . '_verify_payment'] = __('Verify Payment with PayMongo', 'paymongo-hosted-checkout-for-woocommerce');
	}

	return $actions;
}

function process_verify_payment($order)
{
	$agent = 'cynder_' . PLUGIN_ID;

	if (!($order instanceof WC_Order) || $order->get_payment_method() !== PLUGIN_ID || !$order->has_status(array('pending', 'failed', 'on-hold'))) {
		return;
	}

	if (!current_user_can('edit_shop_order', $order->get_id())) {
		return;
	}
	$notice_key = PLUGIN_ID . '_verify_notice_' . get_current_user_id() . '_' . $order->get_id();
	// Clear any previous notice so stale messages aren't shown after a later attempt.
	delete_transient($notice_key);

	$nonce = '';
	if (isset($_POST['woocommerce_meta_nonce'])) {
		$nonce = sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce']));
	} elseif (isset($_POST['_wpnonce'])) {
		$nonce = sanitize_text_field(wp_unslash($_POST['_wpnonce']));
	} elseif (isset($_GET['_wpnonce'])) {
		$nonce = sanitize_text_field(wp_unslash($_GET['_wpnonce']));
	}

	if (!wp_verify_nonce($nonce, 'woocommerce_save_data') && !wp_verify_nonce($nonce, 'update-order_' . $order->get_id())) {
		set_transient($notice_key, array('message' => __('Unable to verify payment: security check failed. Please refresh the page and try again.', 'paymongo-hosted-checkout-for-woocommerce'), 'type' => 'error'), 45);
		return;
	}

	// Instantiate Gateway & Client to communicate with PayMongo API
	$class = GATEWAY_CLASS;
	$gateway = $class::getInstance();
	$secret_key = $gateway->get_active_secret_key();

	if (empty($secret_key)) {
		set_transient($notice_key, array('message' => __('API Secret Key is missing.', 'paymongo-hosted-checkout-for-woocommerce'), 'type' => 'error'), 45);
		return;
	}

	$client_class = CLIENT_CLASS;
	$client = new $client_class($secret_key);

	// Retrieve a PayMongo payment ID.
	// Webhooks store the payment ID as the transaction ID during payment_complete().
	$payment_id = $order->get_transaction_id();

	// If transaction_id is empty, attempt to resolve the payment ID from the stored checkout session.
	if (empty($payment_id)) {
		$session_id = $order->get_meta($gateway->id . '_checkout_session_id');
		if (!empty($session_id)) {
			// Use the client method to retrieve the session
			$session_body = $client->retrieveCheckoutSession($session_id);

			// Handle potential errors natively using the parsed response
			if (!is_array($session_body) || isset($session_body['error'])) {
				set_transient($notice_key, array('message' => __('Unable to verify payment: failed to retrieve checkout session from PayMongo.', 'paymongo-hosted-checkout-for-woocommerce'), 'type' => 'error'), 45);
				return;
			}

			if (isset($session_body['data']['attributes']['payments'][0]['id'])) {
				$payment_id = (string) $session_body['data']['attributes']['payments'][0]['id'];
			}
		}
	}

	if (empty($payment_id)) {
		set_transient($notice_key, array('message' => __('Unable to verify payment: PayMongo payment ID not found yet for this order.', 'paymongo-hosted-checkout-for-woocommerce'), 'type' => 'warning'), 45);
		return;
	}

	// Call GET /v1/payments/{payment_id} using stored payment ID
	$response = $client->retrievePayment($payment_id);

	// Check if the API response is valid and the status is "paid"
	if (!is_array($response) || isset($response['error'])) {
		set_transient($notice_key, array('message' => __('Failed to verify payment with PayMongo. Please try again later.', 'paymongo-hosted-checkout-for-woocommerce'), 'type' => 'error'), 45);
		return;
	}

	$attrs = $response['data']['attributes'] ?? null;
	if (!is_array($attrs) || empty($attrs['status'])) {
		set_transient($notice_key, array('message' => __('Failed to verify payment with PayMongo: unexpected API response.', 'paymongo-hosted-checkout-for-woocommerce'), 'type' => 'error'), 45);
		return;
	}

	// Best-effort validation: if PayMongo metadata/reference_number is present, ensure it matches this plugin/site/order.
	$metadata = $attrs['metadata'] ?? null;
	if (is_array($metadata)) {
		$shop_name = get_bloginfo('name');
		if (
			(isset($metadata['agent']) && $metadata['agent'] !== $agent)
			|| (isset($metadata['store_name']) && (string) $metadata['store_name'] !== (string) $shop_name)
			|| (isset($metadata['site_url']) && !\Cynder\WP\Utils::isThisSite($metadata['site_url']))
			|| (isset($metadata['order_id']) && (string) $metadata['order_id'] !== (string) $order->get_id())
		) {
			set_transient($notice_key, array('message' => __('Unable to verify payment: PayMongo payment metadata does not match this order/site.', 'paymongo-hosted-checkout-for-woocommerce'), 'type' => 'error'), 45);
			return;
		}
	}

	$reference_number = $attrs['reference_number'] ?? '';
	if ($reference_number !== '' && (string) $reference_number !== (string) $order->get_id()) {
		set_transient($notice_key, array('message' => __('Unable to verify payment: PayMongo payment reference does not match this order.', 'paymongo-hosted-checkout-for-woocommerce'), 'type' => 'error'), 45);
		return;
	}

	$status = (string) $attrs['status'];

	if ($status === 'paid') {
		$utils = new \Cynder\WP\Utils();

		// Serialize with the webhook handler so the order is not completed twice.
		if (!$utils->acquireOrderLock($order->get_id())) {
			set_transient($notice_key, array('message' => __('This order is being updated by a PayMongo webhook right now. Please refresh in a moment.', 'paymongo-hosted-checkout-for-woocommerce'), 'type' => 'warning'), 45);
			return;
		}

		try {
			// Same rules as the webhook: decide on a fresh read of the order, under the lock.
			$fresh_order = wc_get_order($order->get_id());
			if (!$fresh_order || !$utils->isOrderOpenForPayment($fresh_order, $payment_id)) {
				set_transient($notice_key, array('message' => __('This order has already been updated.', 'paymongo-hosted-checkout-for-woocommerce'), 'type' => 'warning'), 45);
				return;
			}

			$mismatch = $utils->getPaymentMismatch($fresh_order, $attrs['amount'] ?? null, (string) ($attrs['currency'] ?? ''));
			if ($mismatch !== '') {
				$utils->holdMismatchedPayment($fresh_order, $payment_id, $attrs['amount'] ?? null, $mismatch);
				set_transient($notice_key, array('message' => __('The PayMongo payment does not match this order total or currency, so the order was put on hold. See the order notes.', 'paymongo-hosted-checkout-for-woocommerce'), 'type' => 'error'), 45);
				return;
			}

			$utils->noteOverpayment($fresh_order, $attrs['amount'] ?? null, $gateway->get_option('pass_on_fees') === 'yes');

			$fresh_order->add_order_note(__('Payment confirmed via manual PayMongo verification.', 'paymongo-hosted-checkout-for-woocommerce'));

			$source_type = $attrs['source']['type'] ?? '';
			if (!empty($source_type)) {
				$fresh_order->update_meta_data($gateway->id . '_source_type', sanitize_key($source_type));
				$fresh_order->save_meta_data();
			}

			$fresh_order->payment_complete($payment_id);
		} finally {
			$utils->releaseOrderLock($order->get_id());
		}

		set_transient($notice_key, array('message' => __('Payment successfully verified and order updated.', 'paymongo-hosted-checkout-for-woocommerce'), 'type' => 'success'), 45);
	} else {
		set_transient($notice_key, array('message' => __('Payment not yet confirmed by PayMongo.', 'paymongo-hosted-checkout-for-woocommerce'), 'type' => 'warning'), 45);
	}
}

function display_order_action_notices()
{
	$screen = get_current_screen();
	if (!$screen) {
		return;
	}

	$order_id = 0;

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only check used purely for UI notice display targeting.
	if ($screen->id === 'woocommerce_page_wc-orders' && isset($_GET['id'])) {
		$order_id = absint(wp_unslash($_GET['id']));
	}
	elseif ($screen->id === 'shop_order' && isset($_GET['post'])) {
		$order_id = absint(wp_unslash($_GET['post']));
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	if ($order_id > 0 && current_user_can('edit_shop_order', $order_id)) {
		// List of transient prefixes to check
		$notices_to_check = array(
			PLUGIN_ID . '_verify_notice_',
			PLUGIN_ID . '_refund_notice_'
		);

		foreach ($notices_to_check as $prefix) {
			$transient_key = $prefix . get_current_user_id() . '_' . $order_id;
			$notice_data = get_transient($transient_key);

			if ($notice_data) {
				// Delete immediately so it only shows once per action trigger
				delete_transient($transient_key);

				// Backwards compatibility for old string-based transients
				if (is_string($notice_data)) {
					$message = $notice_data;
					$type = 'warning';
				} elseif (is_array($notice_data)) {
					$message = $notice_data['message'] ?? '';
					$type = $notice_data['type'] ?? 'warning';
				} else {
					continue;
				}

				if (!empty($message)) {
					// Determine the correct notice class based on type ('error', 'warning', 'success', 'info')
					$notice_class = 'notice-' . sanitize_html_class($type);
					?>
					<div class="notice <?php echo esc_attr($notice_class); ?> is-dismissible">
						<p>
							<?php echo esc_html($message); ?>
						</p>
					</div>
					<?php
				}
			}
		}
	}
}
add_action('admin_notices', __NAMESPACE__ . '\display_order_action_notices');

function maya_refund_notice($order)
{
	if (!($order instanceof WC_Order) || !current_user_can('edit_shop_order', $order->get_id()) || $order->get_payment_method() !== PLUGIN_ID) {
		return;
	}

	// Fetch the cached source type. Avoid making any remote API calls during page render.
	$source_type = (string) $order->get_meta($order->get_payment_method() . '_source_type');

	// Only show refund-related warnings when the order still has a refundable balance.
	$remaining_refundable = round(
		max(0.0, (float) $order->get_total() - (float) $order->get_total_refunded()),
		wc_get_price_decimals()
	);

	if ($remaining_refundable <= 0) {
		return;
	}

	// PayMongo uses 'paymaya' as the source type string for Maya
	if ($source_type === 'paymaya') {
		echo '<div class="notice notice-warning inline" style="margin: 10px 0 0;">';
		echo '<p><strong>' . esc_html__('Maya Note:', 'paymongo-hosted-checkout-for-woocommerce') . '</strong> ' . esc_html__('Maya restricts multiple partial refunds on the same day. Subsequent partial refunds issued today may be delayed or rejected.', 'paymongo-hosted-checkout-for-woocommerce') . '</p>';
		echo '</div>';
	}
}
add_action('woocommerce_admin_order_data_after_payment_info', __NAMESPACE__ . '\maya_refund_notice');

function brankas_refund_notice($order)
{
	if (!($order instanceof WC_Order) || !current_user_can('edit_shop_order', $order->get_id()) || $order->get_payment_method() !== PLUGIN_ID) {
		return;
	}

	// Fetch the cached source type.
	$source_type = (string) $order->get_meta($order->get_payment_method() . '_source_type');

	// Only show refund-related warnings when the order still has a refundable balance.
	$remaining_refundable = round(
		max(0.0, (float) $order->get_total() - (float) $order->get_total_refunded()),
		wc_get_price_decimals()
	);

	if ($remaining_refundable <= 0) {
		return;
	}

	// The three targeted Brankas payment methods
	$brankas_methods = array('brankas_bdo', 'brankas_landbank', 'brankas_metrobank');

	if (in_array($source_type, $brankas_methods, true)) {
		echo '<div class="notice notice-info inline" style="margin: 10px 0 0;">';
		echo '<p><strong>' . esc_html__('Refund Note:', 'paymongo-hosted-checkout-for-woocommerce') . '</strong> ' . esc_html__('Refunds for this payment method will be deposited to your merchant account. You must settle the refund directly with the customer.', 'paymongo-hosted-checkout-for-woocommerce') . '</p>';
		echo '</div>';
	}
}
add_action('woocommerce_admin_order_data_after_payment_info', __NAMESPACE__ . '\brankas_refund_notice');

/**
 * Add the custom action to the WooCommerce "Order actions" dropdown
 */
function add_full_refund_action($actions, $order = null)
{
	if (!$order && isset($GLOBALS['theorder'])) {
		$order = $GLOBALS['theorder'];
	}

	if (!($order instanceof WC_Order) || !current_user_can('edit_shop_order', $order->get_id())) {
		return $actions;
	}

	$remaining_refundable = round(
		max(0.0, (float) $order->get_total() - (float) $order->get_total_refunded()),
		wc_get_price_decimals()
	);

	// Only show if the payment method is PayMongo, there's a refundable balance, a PayMongo payment ID exists,
	// and the source type is not known to be non-refundable.
	$source_type = (string) $order->get_meta($order->get_payment_method() . '_source_type');
	$non_refundable_method = in_array($source_type, array('qrph', 'dob_ubp'), true);
	if ($order->get_payment_method() === PLUGIN_ID && $remaining_refundable > 0 && $order->get_transaction_id() && !$non_refundable_method) {
		$actions[PLUGIN_ID . '_full_refund'] = __('Issue Full PayMongo Refund', 'paymongo-hosted-checkout-for-woocommerce');
	}

	return $actions;
}

/**
 * Process the full refund when the action is selected and executed
 */
function process_full_refund_action($order)
{
	if (!($order instanceof WC_Order) || $order->get_payment_method() !== PLUGIN_ID || !current_user_can('edit_shop_order', $order->get_id())) {
		return;
	}

	$notice_key = PLUGIN_ID . '_refund_notice_' . get_current_user_id() . '_' . $order->get_id();

	$nonce = '';
	if (isset($_POST['woocommerce_meta_nonce'])) {
		$nonce = sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce']));
	} elseif (isset($_POST['_wpnonce'])) {
		$nonce = sanitize_text_field(wp_unslash($_POST['_wpnonce']));
	} elseif (isset($_GET['_wpnonce'])) {
		$nonce = sanitize_text_field(wp_unslash($_GET['_wpnonce']));
	}

	if (!wp_verify_nonce($nonce, 'woocommerce_save_data') && !wp_verify_nonce($nonce, 'update-order_' . $order->get_id())) {
		$msg = __('One-click full refund failed: security check failed. Please refresh the page and try again.', 'paymongo-hosted-checkout-for-woocommerce');
		$order->add_order_note($msg);
		set_transient($notice_key, array('message' => $msg, 'type' => 'error'), 45);
		return;
	}

	$amount_to_refund = round(
		max(0.0, (float) $order->get_total() - (float) $order->get_total_refunded()),
		wc_get_price_decimals()
	);

	if ($amount_to_refund <= 0) {
		$msg = __('Cannot issue full refund: No refundable balance remains.', 'paymongo-hosted-checkout-for-woocommerce');
		$order->add_order_note($msg);
		set_transient($notice_key, array('message' => $msg, 'type' => 'error'), 45);
		return;
	}

	// Create the refund programmatically.
	// Setting 'refund_payment' to true tells WooCommerce to automatically trigger
	// your gateway's process_refund() method.
	$refund = wc_create_refund(array(
		'amount' => $amount_to_refund,
		'reason' => __('Full refund requested via one-click Order Action.', 'paymongo-hosted-checkout-for-woocommerce'),
		'order_id' => $order->get_id(),
		'refund_payment' => true
	));

	if (is_wp_error($refund)) {
		// Log the error as an order note and trigger an admin UI error notice
		$msg = sprintf(
			/* translators: %s: error message */
			__('One-click full refund failed: %s', 'paymongo-hosted-checkout-for-woocommerce'),
			$refund->get_error_message()
		);
		$order->add_order_note($msg);
		set_transient($notice_key, array('message' => $msg, 'type' => 'error'), 45);
	} else {
		// Log success and trigger a success UI notice
		$msg = __('Full refund successfully issued via PayMongo.', 'paymongo-hosted-checkout-for-woocommerce');
		$order->add_order_note($msg);
		set_transient($notice_key, array('message' => $msg, 'type' => 'success'), 45);
	}
}
