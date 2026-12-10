<?php

/**
 * For WooCommerce 3.4 and above, the class should match the class ID string
 * under the addGateways function in the main plugin file
 */

namespace Cynder\WP;

use WC_Payment_Gateway;

if (!defined('ABSPATH')) {
    exit;
}

$cynder_hcpw_file_dir = dirname(__FILE__);
include_once $cynder_hcpw_file_dir . '/HostedCheckoutPluginClient.php';

const CYNDER_HOSTED_CHECKOUT_OVERRIDABLE_WEBHOOKS = array(
    'checkout_session.payment.paid',
    'payment.paid',
    'payment.failed',
);

class Cynder_Hosted_Checkout_Plugin_Gateway extends WC_Payment_Gateway
{
    const PLUGIN_ID = 'paymongo_hcp';
    const API_URL = 'https://api.paymongo.com/v2/checkout_sessions';

    /** The only currency PayMongo Hosted Checkout charges in. */
    const CURRENCY = 'PHP';

    /**
     * Optional wp-config.php constants that override the stored API keys, so the keys can be kept
     * out of the database (and out of DB backups/exports). A defined, non-empty constant wins.
     */
    const KEY_CONSTANTS = array(
        'public_key' => 'PAYMONGO_HCP_PUBLIC_KEY',
        'secret_key' => 'PAYMONGO_HCP_SECRET_KEY',
        'test_public_key' => 'PAYMONGO_HCP_TEST_PUBLIC_KEY',
        'test_secret_key' => 'PAYMONGO_HCP_TEST_SECRET_KEY',
        'webhook_skey' => 'PAYMONGO_HCP_WEBHOOK_SECRET',
        'test_webhook_skey' => 'PAYMONGO_HCP_TEST_WEBHOOK_SECRET',
    );

    /** Methods whose logos are shown first at checkout, in this order. */
    const ICON_FEATURED_METHODS = array('qrph', 'card', 'gcash', 'google_pay_card');

    /** Maximum number of method logos shown at checkout. */
    const ICON_MAX_METHODS = 4;

    /** Logo file (in assets/images) for each payment method. */
    const ICON_FILES = array(
        'card' => 'card.png',
        'gcash' => 'gcash.png',
        'qrph' => 'qrph.svg',
        'grab_pay' => 'grab_pay.png',
        'paymaya' => 'paymaya.png',
        'shopee_pay' => 'shopee_pay.svg',
        'google_pay_card' => 'google_pay_card.svg',
        'dob' => 'dob.svg',
        'dob_ubp' => 'dob_ubp.png',
        'billease' => 'billease.svg',
        'brankas_bdo' => 'brankas_bdo.svg',
        'brankas_landbank' => 'brankas_landbank.png',
        'brankas_metrobank' => 'brankas_metrobank.svg',
        'brankas_rcbc' => 'brankas_rcbc.svg',
    );

    /**
     * Singleton
     * 
     * @var Singleton The reference the *Singleton* instance of this class
     */
    private static $_instance;
    private $merchant_capabilities = null;
	private $agent;

    protected $testmode;
    protected $debug_mode;
    protected $secret_key;
    protected $public_key;
    protected $client;
    protected $paymentMethods = [];

    public $enabled;

    /**
     * Returns the *Singleton* instance of this class.
     *
     * @return Singleton The *Singleton* instance.
     */
    public static function getInstance()
    {
        if (null === self::$_instance) {
            return self::$_instance = new self();
        }

        return self::$_instance;
    }

    /**
     * Value of the wp-config.php constant for a key setting, or null when it is not set.
     */
    public static function get_key_constant_value($key)
    {
        if (!isset(self::KEY_CONSTANTS[$key]) || !defined(self::KEY_CONSTANTS[$key])) {
            return null;
        }

        $value = trim((string) constant(self::KEY_CONSTANTS[$key]));

        return $value === '' ? null : $value;
    }

    /**
     * Effective value of a key setting: the wp-config.php constant when defined, else the stored
     * value from $settings. Used wherever settings are read without going through get_option().
     *
     * @param string $key      Setting name, e.g. 'test_secret_key'.
     * @param array  $settings Raw stored settings.
     */
    public static function resolve_key_value($key, array $settings)
    {
        $constant_value = self::get_key_constant_value($key);
        if ($constant_value !== null) {
            return $constant_value;
        }

        return isset($settings[$key]) ? (string) $settings[$key] : '';
    }

    /**
     * Reads a setting, letting wp-config.php constants override the stored API keys.
     */
    public function get_option($key, $empty_value = null)
    {
        $constant_value = self::get_key_constant_value($key);
        if ($constant_value !== null) {
            return $constant_value;
        }

        return parent::get_option($key, $empty_value);
    }

    public function get_active_secret_key()
    {
        return $this->get_option('test_mode') === 'yes' ? $this->get_option('test_secret_key') : $this->get_option('secret_key');
    }

    public function get_active_public_key()
    {
        return $this->get_option('test_mode') === 'yes' ? $this->get_option('test_public_key') : $this->get_option('public_key');
    }

    /**
     * Starting point of the webhook handler
     * 
     * @since 1.0.0
     */
    public function __construct()
    {
        $this->id = self::PLUGIN_ID;
		$this->agent = 'cynder_' . $this->id;
        $this->method_title = __('PayMongo Hosted Checkout', 'paymongo-hosted-checkout-for-woocommerce');
        $this->method_description = __('Pay easily with our Hosted Checkout', 'paymongo-hosted-checkout-for-woocommerce');
        $this->title = __('PayMongo Hosted Checkout', 'paymongo-hosted-checkout-for-woocommerce');
        $this->supports = array(
            'products',
            'refunds'
        );

        $this->initFormFields();
        $this->init_settings();

        add_action(
            'woocommerce_update_options_payment_gateways_' . $this->id,
            array($this, 'process_admin_options')
        );
        add_action('woocommerce_order_status_changed', array($this, 'handle_order_cancelled'), 10, 4);
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_checkout_styles'));

        $this->enabled = $this->get_option('enabled');
        $this->testmode = $this->get_option('test_mode');
        $this->debug_mode = $this->get_option('debug_mode');

        $this->public_key = $this->get_active_public_key();
        $this->secret_key = $this->get_active_secret_key();

        // Load the saved payment methods and normalize to a non-empty, allowed list.
        $allowed_methods = array_keys($this->form_fields['payment_methods']['options'] ?? array());
        $default_methods = (array) ($this->form_fields['payment_methods']['default'] ?? array());
        $default_methods = array_values(array_intersect($default_methods, $allowed_methods));
        $fallback_methods = !empty($default_methods) ? $default_methods : (!empty($allowed_methods) ? array_slice($allowed_methods, 0, 1) : array('card'));

        // One-time migration from legacy per-method settings (pre `payment_methods`).
        $raw_settings = (array) $this->settings;
        if (!isset($raw_settings['payment_methods'])) {
            $legacy_keys = array('billease', 'card', 'dob', 'dob_ubp', 'gcash', 'grab_pay', 'paymaya');
            $legacy_selected = array();
            foreach ($legacy_keys as $legacy_key) {
                if (($raw_settings[$legacy_key] ?? 'no') === 'yes') {
                    $legacy_selected[] = $legacy_key;
                }
            }

            $migrated = array_values(array_intersect($legacy_selected, $allowed_methods));
            $to_persist = !empty($migrated) ? $migrated : $fallback_methods;

            $raw_settings['payment_methods'] = $to_persist;
            $this->settings = $raw_settings;

            if (current_user_can('manage_woocommerce')) {
                update_option($this->get_option_key(), $raw_settings);
            }
        }

        $saved_methods = (array) $this->get_option('payment_methods');
        $saved_methods = array_values(array_intersect($saved_methods, $allowed_methods));
        $this->paymentMethods = !empty($saved_methods) ? $saved_methods : $fallback_methods;

        $this->client = new Cynder_Hosted_Checkout_Plugin_Client($this->secret_key);
    }

    /**
     * Renders up to four enabled payment methods next to the checkout option.
     * Uses the method's logo when it has one, otherwise the method name. The output sits inside
     * WooCommerce's <label>, so it must only contain inline elements.
     */
    public function get_icon()
    {
        $options = $this->form_fields['payment_methods']['options'] ?? array();

        // Filter to known methods before slicing so an unknown one doesn't use up a slot.
        $saved = is_array($this->paymentMethods) ? array_values(array_intersect($this->paymentMethods, array_keys($options))) : array();

        // Hide methods the merchant account can't currently accept, using cached capabilities only (no API call).
        $available = $this->get_cached_capabilities();
        if (is_array($available)) {
            $saved = array_values(array_intersect($saved, $available));
        }

        // Featured methods first (in their set order), then the rest in saved order.
        $methods = array_merge(
            array_values(array_intersect(self::ICON_FEATURED_METHODS, $saved)),
            array_values(array_diff($saved, self::ICON_FEATURED_METHODS))
        );
        $methods = array_slice($methods, 0, self::ICON_MAX_METHODS);

        $items = '';
        foreach ($methods as $method) {
            $label = wp_strip_all_tags((string) $options[$method]);
            $logo = $this->get_method_logo_url($method);

            $items .= sprintf(
                '<span class="paymongo-method paymongo-method-%1$s">%2$s</span>',
                esc_attr($method),
                $logo !== ''
                    ? sprintf('<img class="paymongo-method-logo" src="%1$s" alt="%2$s" title="%2$s" />', esc_url($logo), esc_attr($label))
                    : esc_html($label)
            );
        }

        $icon = $items === '' ? '' : '<span class="paymongo-methods">' . $items . '</span>';

        return apply_filters('woocommerce_gateway_icon', $icon, $this->id);
    }

    /**
     * URL of a payment method's logo, or an empty string when it has none.
     */
    protected function get_method_logo_url($method)
    {
        if (!isset(self::ICON_FILES[$method])) {
            return '';
        }

        return plugins_url('assets/images/' . self::ICON_FILES[$method], dirname(__DIR__) . '/hosted-checkout.php');
    }

    /**
     * Styles for the checkout logos. Registered without a source and attached inline so no extra request is made
     * and themes can override the rules without !important.
     */
    public function enqueue_checkout_styles()
    {
        if (!function_exists('is_checkout') || !is_checkout() || wp_style_is('paymongo-hcp-checkout', 'enqueued')) {
            return;
        }

        // The logo row sits on its own line and wraps on narrow screens. Themes can change the indent
        // (default roughly the width of the radio button) with --paymongo-methods-indent.
        $css = '.paymongo-methods{display:flex;flex-wrap:wrap;align-items:center;gap:.5em;margin:.25em 0 0;padding-inline-start:var(--paymongo-methods-indent,2em);line-height:1}'
            . '.paymongo-method{display:flex;align-items:center}'
            . '#payment .payment_methods li .paymongo-methods .paymongo-method-logo{display:block;float:none;height:24px;width:auto;max-height:24px;margin:0;padding:0}';

        wp_register_style('paymongo-hcp-checkout', false, array(), CYNDER_HOSTED_CHECKOUT_PLUGIN_VERSION);
        wp_enqueue_style('paymongo-hcp-checkout');
        wp_add_inline_style('paymongo-hcp-checkout', $css);
    }

    public function enqueue_admin_assets($hook_suffix = '')
    {
        // Only load on this gateway's WooCommerce settings section.
        if ($hook_suffix !== 'woocommerce_page_wc-settings') {
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only routing check to enqueue admin assets. No state changes occur.
        $tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : '';
        $section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ($tab !== 'checkout' || $section !== $this->id) {
            return;
        }

        wp_register_style(
            'paymongo-hcp-admin-styles', 
            plugins_url('assets/css/admin-settings.css', dirname(__FILE__, 2) . '/hosted-checkout.php'),
            array(), 
            CYNDER_HOSTED_CHECKOUT_PLUGIN_VERSION
        );
        wp_enqueue_style('paymongo-hcp-admin-styles');

        wp_register_script(
            'paymongo-hcp-admin-script', 
            plugins_url('assets/js/admin-settings.js', dirname(__FILE__, 2) . '/hosted-checkout.php'),
            array('jquery'), 
            CYNDER_HOSTED_CHECKOUT_PLUGIN_VERSION, 
            true // Load in footer
        );

        wp_localize_script('paymongo-hcp-admin-script', 'cynder_hcp_admin', array(
            'reveal_action' => $this->id . '_reveal_key',
            'error_msg' => __('Error retrieving API key.', 'paymongo-hosted-checkout-for-woocommerce'),
            'fail_msg' => __('Failed to connect to server.', 'paymongo-hosted-checkout-for-woocommerce'),
            'toggle_mask_title' => __('Toggle Mask', 'paymongo-hosted-checkout-for-woocommerce'),
        ));

        wp_enqueue_script('paymongo-hcp-admin-script');
    }

    public function initFormFields()
    {
        $this->form_fields = array(
            'enabled' => array(
                'title' => __('Enable/Disable', 'paymongo-hosted-checkout-for-woocommerce'),
                'label' => __('Enable PayMongo Hosted Checkout', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'checkbox',
                'description' => '',
                'default' => 'no'
            ),
            'test_mode' => array(
                'title' => __('Test Mode', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'checkbox',
                'description' => __('Enables test mode.', 'paymongo-hosted-checkout-for-woocommerce'),
                'default' => 'no',
            ),
            'debug_mode' => array(
                'title' => __('Debug Mode', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'checkbox',
                'description' => __('Enables debug mode.', 'paymongo-hosted-checkout-for-woocommerce'),
                'default' => 'no',
            ),
            'title' => array(
                'title' => __('Title', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'text',
                'description' => __('This controls the title which the user sees during checkout.', 'paymongo-hosted-checkout-for-woocommerce'),
                'default' => __('PayMongo Hosted Checkout', 'paymongo-hosted-checkout-for-woocommerce'),
                'desc_tip' => true,
            ),
            'description' => array(
                'title' => __('Description', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'textarea',
                'description' => __('This controls the description which the user sees during checkout.', 'paymongo-hosted-checkout-for-woocommerce'),
                'default' => __('Simple and easy payments via PayMongo\'s Hosted Checkout Page.', 'paymongo-hosted-checkout-for-woocommerce'),
            ),
            'payment_methods' => array(
                'title' => __('Payment Methods', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'multicheckbox',
                'description' => __('Select allowed payment methods on your hosted checkout page.', 'paymongo-hosted-checkout-for-woocommerce'),
                'default' => array('card', 'gcash'),
                'options' => array(
                    'card' => 'Cards',
                    'gcash' => 'GCash',
                    'qrph' => 'QR Ph',
                    'grab_pay' => 'GrabPay',
                    'paymaya' => 'Maya',
                    'shopee_pay' => 'ShopeePay',
                    'google_pay_card' => 'Google Pay',
                    'dob' => 'BPI Online',
                    'dob_ubp' => 'UBP Online',
                    'billease' => 'BillEase',
                    'brankas_bdo' => 'BDO (via Brankas)',
                    'brankas_landbank' => 'Landbank (via Brankas)',
                    'brankas_metrobank' => 'Metrobank (via Brankas)',
                    'brankas_rcbc' => 'RCBC (via Brankas)',
                ),
            ),
            'send_invoice' => array(
                'title' => __('Send Invoice', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'checkbox',
                'description' => __('Automatically send a WooCommerce customer invoice email upon successful payment.', 'paymongo-hosted-checkout-for-woocommerce'),
                'default' => 'no',
            ),
            'send_email_receipt' => array(
                'title' => __('Send Email Receipt', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'checkbox',
                'description' => __('Automatically send an email receipt to the customer upon successful payment.', 'paymongo-hosted-checkout-for-woocommerce'),
                'default' => 'no',
            ),
            'pass_on_fees' => array(
                'title' => __('Pass on Fees', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'checkbox',
                'description' => __('Pass on the PayMongo processing fees to the customer.', 'paymongo-hosted-checkout-for-woocommerce'),
                'default' => 'no',
            ),
            'public_key' => array(
                'title' => __('Public Key', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'masked_key',
            ),
            'secret_key' => array(
                'title' => __('Secret Key', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'masked_key'
            ),
            'test_public_key' => array(
                'title' => __('Test Public Key', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'masked_key',
            ),
            'test_secret_key' => array(
                'title' => __('Test Secret Key', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'masked_key'
            ),
            'webhook_skey' => array(
                'title' => __('Webhook Secret Key', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'masked_key',
                'description' => __('Your live PayMongo Webhook Secret Key (starts with whsk_).', 'paymongo-hosted-checkout-for-woocommerce')
            ),
            'test_webhook_skey' => array(
                'title' => __('Test Webhook Secret Key', 'paymongo-hosted-checkout-for-woocommerce'),
                'type' => 'masked_key',
                'description' => __('Your test PayMongo Webhook Secret Key (starts with whsk_).', 'paymongo-hosted-checkout-for-woocommerce')
            ),
        );
    }

    /**
     * Custom Field Type Renderer for multi-checkbox UI
     * Generates HTML for the 'multicheckbox' field type mapped above
     */
    public function generate_multicheckbox_html($key, $data)
    {
        $field_key = $this->get_field_key($key);
        $defaults = array(
            'title' => '',
            'disabled' => false,
            'class' => '',
            'css' => '',
            'placeholder' => '',
            'type' => 'text',
            'desc_tip' => false,
            'description' => '',
            'custom_attributes' => array(),
            'options' => array(),
        );

        $data = wp_parse_args($data, $defaults);
        $value = (array) $this->get_option($key, array());

        $capabilities = false;
        $has_unavailable_methods = false;
        $api_error_message = '';

        if ($key === 'payment_methods') {
            $caps_result = $this->get_merchant_capabilities(true);
            if (is_wp_error($caps_result)) {
                $api_error_message = $caps_result->get_error_message();
            } else {
                $capabilities = $caps_result;
            }
        }

        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc">
				<span>
					<?php echo wp_kses_post( $data['title'] ); ?>
					<?php echo $this->get_tooltip_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce method returns escaped HTML ?>
				</span>
            </th>
            <td class="forminp">
                <?php if (!empty($api_error_message)): ?>
                    <div class="notice notice-error inline" style="margin: 10px 0; padding: 10px;">
                        <p style="margin: 0; color: #d63638;">
                            <strong>
                                <?php echo esc_html__('PayMongo API Error:', 'paymongo-hosted-checkout-for-woocommerce'); ?>
                            </strong>
							<?php
							/* translators: 1: The specific API error message */
							printf( esc_html__( '%1$s. Displaying last saved configuration.', 'paymongo-hosted-checkout-for-woocommerce' ), esc_html( $api_error_message ) );
							?>
                        </p>
                    </div>
                <?php endif; ?>

                <fieldset>
                    <legend class="screen-reader-text"><span><?php echo wp_kses_post($data['title']); ?></span></legend>
                    <div style="margin-top: 5px;">
                        <?php foreach ((array) $data['options'] as $option_key => $option_value): ?>
                            <?php
                            $is_available = true;
                            if ($key === 'payment_methods' && $capabilities !== false) {
                                $is_available = in_array($option_key, $capabilities, true);
                            }

                            $is_disabled = $data['disabled'] || !$is_available;
                            if (!$is_available) {
                                $has_unavailable_methods = true;
                            }

                            $custom_attributes = '';
                            foreach ((array) ($data['custom_attributes'] ?? array()) as $attr => $attr_value) {
                                $custom_attributes .= sprintf(' %s="%s"', esc_attr($attr), esc_attr($attr_value));
                            }
                            $option_id = $field_key . '_' . $option_key;
                            ?>
                            <label for="<?php echo esc_attr($option_id); ?>"
                                style="display: block; margin-bottom: 5px; <?php echo esc_attr(!$is_available ? 'color: #888;' : ''); ?>">
								<?php
								printf(
									'<input id="%s" type="checkbox" class="%s" style="%s" name="%s[]" value="%s" %s %s%s />',
									esc_attr( $option_id ),
									esc_attr( $data['class'] ),
									esc_attr( $data['css'] ),
									esc_attr( $field_key ),
									esc_attr( $option_key ),
									checked( in_array( $option_key, $value, true ) && $is_available, true, false ), // Prevent visually ticking disabled methods
									disabled( $is_disabled, true, false ),
									$custom_attributes // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above via esc_attr().
								);
								?>
                                <?php echo wp_kses_post($option_value); ?>
                                <?php if (!$is_available): ?>
                                    <span
                                        style="color: #d63638; font-size: 12px; margin-left: 5px;">(<?php echo esc_html__('Unavailable', 'paymongo-hosted-checkout-for-woocommerce'); ?>)</span>
                                <?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($has_unavailable_methods): ?>
                        <div class="notice notice-warning inline" style="margin: 10px 0; padding: 10px;">
                            <p style="margin: 0; color: #d63638;">
                                <strong><?php echo esc_html__('Action Required:', 'paymongo-hosted-checkout-for-woocommerce'); ?></strong>
                                <?php echo esc_html__('Some payment methods are marked as unavailable because they are not yet enabled on your PayMongo account. Please complete the required setup with PayMongo to activate them.', 'paymongo-hosted-checkout-for-woocommerce'); ?>
                            </p>
                        </div>
					<?php endif; ?>
					<?php echo $this->get_description_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce method returns escaped HTML ?>
                </fieldset>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Validate the Multicheckbox field.
     * For `payment_methods`, prevents saving an empty selection by reverting to the previous/default value.
     */
    public function validate_multicheckbox_field($key, $value)
    {
        $value = array_filter(array_map('sanitize_text_field', (array) $value));
        $allowed = array_keys($this->form_fields[$key]['options'] ?? array());

        if (!empty($allowed)) {
            $value = array_values(array_intersect($value, $allowed));
        }

        // Enforce validations dynamically referencing merchant capabilities.
        if ($key === 'payment_methods') {
            $capabilities = $this->get_merchant_capabilities(true);

            if (is_wp_error($capabilities)) {
                $this->add_error(__('Could not validate payment methods because the PayMongo API is temporarily unavailable. Payment methods were not updated.', 'paymongo-hosted-checkout-for-woocommerce'));
                $previous = (array) $this->get_option($key, array());
                return !empty($allowed) ? array_values(array_intersect($previous, $allowed)) : $previous;
            }

            if ($capabilities !== false && empty($capabilities)) {
                $this->add_error(__('No payment methods are currently active on your PayMongo account. Please complete setup with PayMongo.', 'paymongo-hosted-checkout-for-woocommerce'));
                $previous = (array) $this->get_option($key, array());
                $previous = array_values(array_intersect($previous, $allowed));
                return $previous;
            }

            if ($capabilities !== false) {
                $unauthorized_selections = array_diff($value, $capabilities);
                if (!empty($unauthorized_selections)) {
                    $this->add_error(__('You attempted to enable payment methods that are not yet active on your PayMongo account. Please complete setup with PayMongo first.', 'paymongo-hosted-checkout-for-woocommerce'));
                    $value = array_values(array_intersect($value, $capabilities));
                }
            }

            if (empty($value)) {
                $this->add_error(
                    $capabilities !== false
                    ? __('At least one active payment method must be selected.', 'paymongo-hosted-checkout-for-woocommerce')
                    : __('At least one payment method must be selected.', 'paymongo-hosted-checkout-for-woocommerce')
                );
                $previous = (array) $this->get_option($key, array());
                $previous = array_values(array_intersect($previous, $allowed));
                if ($capabilities !== false) {
                    $previous = array_values(array_intersect($previous, $capabilities));
                }

                $fallback = (array) ($this->form_fields[$key]['default'] ?? array('card'));
                $fallback = array_values(array_intersect($fallback, $allowed));
                if ($capabilities !== false) {
                    $fallback = array_values(array_intersect($fallback, $capabilities));
                }
                $effective_allowed = $allowed;
                if ($capabilities !== false) {
                    $effective_allowed = array_values(array_intersect($allowed, $capabilities));
                }

                if (!empty($previous)) {
                    return $previous;
                }
                if (!empty($fallback)) {
                    return $fallback;
                }
                return array_slice($effective_allowed, 0, 1);
            }
        }

        return $value;
    }

    public function validate_webhook_skey_field($key, $value)
    {
        return $this->validate_key_field($key, $value, 'whsk_', __('Webhook Secret Key', 'paymongo-hosted-checkout-for-woocommerce'));
    }

    public function validate_test_webhook_skey_field($key, $value)
    {
        return $this->validate_key_field($key, $value, 'whsk_', __('Test Webhook Secret Key', 'paymongo-hosted-checkout-for-woocommerce'));
    }

    public function generate_masked_key_html($key, $data)
    {
        $field_key = $this->get_field_key($key);
        $defaults = array(
            'title' => '',
            'disabled' => false,
            'class' => '',
            'css' => '',
            'placeholder' => '',
            'type' => 'text',
            'desc_tip' => false,
            'description' => '',
            'custom_attributes' => array(),
        );

        $data = wp_parse_args($data, $defaults);

        $value = $this->get_option($key);

        // Mask all but last 4 characters
        $masked_value = '';
        if (!empty($value)) {
            $length = mb_strlen($value);
            if ($length > 4) {
                $masked_value = str_repeat('•', $length - 4) . mb_substr($value, -4);
            } else {
                $masked_value = str_repeat('•', $length);
            }
        }

        $is_secret_key = (strpos($key, 'secret_key') !== false || strpos($key, '_skey') !== false);

        // A key set in wp-config.php is shown masked and read-only.
        if (self::get_key_constant_value($key) !== null) {
            $data['disabled'] = true;
            $data['description'] = sprintf(
                /* translators: %s: PHP constant name */
                __('Set in wp-config.php (%s). Remove the constant to manage this key here.', 'paymongo-hosted-checkout-for-woocommerce'),
                self::KEY_CONSTANTS[$key]
            );
        }

        ob_start();
        ?>
        <tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?>
					<?php echo $this->get_tooltip_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce method returns escaped HTML ?>
				</label>
			</th>
            <td class="forminp">
                <fieldset style="position: relative;">
                    <legend class="screen-reader-text"><span><?php echo wp_kses_post($data['title']); ?></span></legend>
                    <div class="masked-key-wrapper"
                        style="position: relative; display: inline-flex; align-items: center; width: 100%; max-width: 400px;"
                        data-key-id="<?php echo esc_attr($key); ?>"
                        data-is-secret="<?php echo $is_secret_key ? 'true' : 'false'; ?>"
                        data-security="<?php echo esc_attr(wp_create_nonce($this->id . '_reveal_key_nonce')); ?>">
                        <?php $custom_attributes = $this->get_custom_attribute_html($data); ?>
						<input class="input-text regular-input <?php echo esc_attr( $data['class'] ); ?>" type="text"
							name="<?php echo esc_attr( $field_key ); ?>" id="<?php echo esc_attr( $field_key ); ?>"
							style="padding-right: 35px; width: 100%; <?php echo esc_attr( $data['css'] ); ?>"
							value="<?php echo esc_attr( $masked_value ); ?>"
							placeholder="<?php echo esc_attr( $data['placeholder'] ); ?>" <?php disabled( ! empty( $data['disabled'] ), true ); ?> <?php echo $custom_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce get_custom_attribute_html() returns escaped attributes ?> />

                        <?php /* Only show the reveal icon if a value exists AND it is not a secret key */ ?>
                        <?php if (!empty($value) && !$is_secret_key): ?>
                            <span class="dashicons dashicons-visibility toggle-mask-btn"
                                style="position: absolute; right: 10px; cursor: pointer; color: #72777c; font-size: 20px; width: 20px; height: 20px;"
                                title="<?php esc_attr_e('Toggle Mask', 'paymongo-hosted-checkout-for-woocommerce'); ?>"></span>
                        <?php endif; ?>
					</div>
					<?php echo $this->get_description_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce method returns escaped HTML ?>
                </fieldset>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    public function ajax_reveal_key()
    {
        // 1. Check capability
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('Unauthorized capability', 'paymongo-hosted-checkout-for-woocommerce')), 403);
            exit;
        }

        // 2. Verify nonce
        if (!check_ajax_referer($this->id . '_reveal_key_nonce', 'security', false)) {
            wp_send_json_error(array('message' => __('Invalid security token', 'paymongo-hosted-checkout-for-woocommerce')), 403);
            exit;
        }

        // 3. Get key requested
        $key = isset($_POST['key_id']) ? sanitize_key(wp_unslash($_POST['key_id'])) : '';

        $valid_keys = array('public_key', 'test_public_key');

        if (!in_array($key, $valid_keys, true)) {
            wp_send_json_error(array('message' => __('Invalid key requested, or key is restricted from being revealed.', 'paymongo-hosted-checkout-for-woocommerce')), 400);
            exit;
        }

        // 4. Return the key
        $value = $this->get_option($key);
        wp_send_json_success(array('key_value' => $value));
    }

    /**
     * Shared validation logic for all API key fields.
     *
     * @param string $key             The option key being validated.
     * @param string $value           The submitted value.
     * @param string $expected_prefix The required prefix (e.g. 'pk_live_').
     * @param string $label           Human-readable field label for error messages.
     *
     * @return string Validated value, or the previously saved value on failure.
     */
    private function validate_key_field($key, $value, $expected_prefix, $label)
    {
        // Keys set in wp-config.php are not editable here. Saving the form clears any copy stored in
        // the database, so the key lives only in wp-config.php. The constant itself is never persisted.
        if (self::get_key_constant_value($key) !== null) {
            return '';
        }

        $value = trim((string) $value);

        // If user submitted masked value, silently retain the old value
        if (strpos($value, '•') !== false) {
            return $this->get_option($key);
        }

        if (!empty($value) && strpos($value, $expected_prefix) !== 0) {
            $this->add_error(
                /* translators: 1: field label, 2: expected prefix */
                sprintf(__('%1$s must start with %2$s; the previously saved value was kept.', 'paymongo-hosted-checkout-for-woocommerce'), $label, $expected_prefix)
            );
            return $this->get_option($key);
        }

        return $value;
    }

    public function validate_public_key_field($key, $value)
    {
        return $this->validate_key_field($key, $value, 'pk_live_', __('Public Key', 'paymongo-hosted-checkout-for-woocommerce'));
    }

    public function validate_secret_key_field($key, $value)
    {
        return $this->validate_key_field($key, $value, 'sk_live_', __('Secret Key', 'paymongo-hosted-checkout-for-woocommerce'));
    }

    public function validate_test_public_key_field($key, $value)
    {
        return $this->validate_key_field($key, $value, 'pk_test_', __('Test Public Key', 'paymongo-hosted-checkout-for-woocommerce'));
    }

    public function validate_test_secret_key_field($key, $value)
    {
        return $this->validate_key_field($key, $value, 'sk_test_', __('Test Secret Key', 'paymongo-hosted-checkout-for-woocommerce'));
    }

    public function process_admin_options()
    {
        $is_options_saved = parent::process_admin_options();

        // Refresh properties after saving
        $this->enabled = $this->get_option('enabled');
        $this->testmode = $this->get_option('test_mode');
        $this->debug_mode = $this->get_option('debug_mode');

        $this->public_key = $this->get_active_public_key();
        $this->secret_key = $this->get_active_secret_key();

        $this->client = new Cynder_Hosted_Checkout_Plugin_Client($this->secret_key);

        if (!empty($this->secret_key) && $this->testmode !== 'yes') {
            $active_secret_key = $this->get_active_secret_key();
            $cache_key = $this->id . '_merchant_capabilities_' . md5((string) $active_secret_key);
            $freshness_key = $cache_key . '_freshness';
            $lkg_key = $this->id . '_lkg_capabilities_' . md5((string) $active_secret_key);
            // Keep any last-known-good cache as a fallback; only overwrite on a successful API fetch.
            $existing_capabilities = get_transient($cache_key);
            $this->merchant_capabilities = null;
            delete_transient($freshness_key); // Force refresh logic to run again
            $api_capabilities = $this->fetch_capabilities_from_api();
            if ($api_capabilities !== false) {
                set_transient($cache_key, $api_capabilities, WEEK_IN_SECONDS);
                set_transient($freshness_key, 'fresh', 15 * MINUTE_IN_SECONDS);
                if (false === get_option($lkg_key, false)) {
                    add_option($lkg_key, $api_capabilities, '', false);
                } else {
                    update_option($lkg_key, $api_capabilities);
                }
                $this->merchant_capabilities = $api_capabilities;
            } elseif (is_array($existing_capabilities)) {
                // Keep last-known-good cache, but back off before the next refresh attempt.
                set_transient($freshness_key, 'retry', 5 * MINUTE_IN_SECONDS);
                $this->merchant_capabilities = $existing_capabilities;
            } else {
                // Avoid repeated immediate API calls (e.g., settings save + page render).
                set_transient($freshness_key, 'retry', 5 * MINUTE_IN_SECONDS);
                $this->merchant_capabilities = new \WP_Error(
                    'api_unavailable',
                    __('Unable to verify available payment methods from PayMongo. Please check your API keys and try again later.', 'paymongo-hosted-checkout-for-woocommerce')
                );
            }
        }

        // Validate missing keys depending on the active mode
        if (empty($this->public_key) || empty($this->secret_key)) {
            if ($this->testmode === 'yes') {
                // Sandbox mode missing keys
                $this->add_error('Sandbox mode is enabled, but test keys are missing. Please provide your Test Public Key and Test Secret Key.');
            } elseif ($this->enabled === 'yes') {
                // Live mode missing keys (only warn if the gateway is actually enabled)
                $this->add_error('Live keys are missing. Please provide your Public Key and Secret Key to accept real payments.');
            }

            // If errors were added, display them and halt webhook registration
            if (count($this->errors) > 0) {
                $this->display_errors();
                return $is_options_saved;
            }
        }

        $webhookPaymentUrl = get_home_url() . '/?wc-api=' . $this->id;

        if (isset($this->enabled) && $this->enabled === 'yes' && !empty($this->public_key) && !empty($this->secret_key)) {
            $unfilteredWebhooks = $this->client->retrieveWebhooks();

            if (!is_array($unfilteredWebhooks) || array_key_exists("error", $unfilteredWebhooks)) {
                // Handle null/malformed responses gracefully
                if (!is_array($unfilteredWebhooks)) {
                    $error_msg = 'Received an invalid or empty response from the PayMongo API.';
                } else {
                    $error_msg = is_array($unfilteredWebhooks["error"]) ? wp_json_encode($unfilteredWebhooks["error"]) : $unfilteredWebhooks["error"];
                }

                $this->add_error($error_msg);
                $this->display_errors();

                // Halt execution so it doesn't try to count missing data
                return $is_options_saved;
            }

            // Ensure data exists and is an array before filtering
            $webhookData = (isset($unfilteredWebhooks['data']) && is_array($unfilteredWebhooks['data'])) ? $unfilteredWebhooks['data'] : array();

            wc_get_logger()->log('info', sprintf('[Webhook Registration] Retrieved %d webhooks from the given key.', count($webhookData)));

            if ($this->debug_mode === 'yes') {
                // Webhook objects can include their whsk_ signing secret; never write it to the log.
                $sanitized_webhookData = map_deep($webhookData, 'sanitize_text_field');
                foreach ($sanitized_webhookData as &$webhook) {
                    if (isset($webhook['attributes']['secret_key'])) {
                        $webhook['attributes']['secret_key'] = '[redacted]';
                    }
                }
                unset($webhook);
                wc_get_logger()->log('info', '[Webhook Registration] Webhook data: ' . wc_print_r($sanitized_webhookData, true));
            }

            $keyMatchFound = false;
            $keyValue = null;

            // Check ALL webhooks (enabled or disabled) for a matching URL
            foreach ($webhookData as $webhook) {
                if (isset($webhook['attributes']['url']) && $webhook['attributes']['url'] === $webhookPaymentUrl) {
                    $keyMatchFound = true;
                    $keyValue = $webhook;
                    break;
                }
            }

            if ($keyMatchFound) {
                $found_id = isset($keyValue['id']) ? sanitize_text_field((string) $keyValue['id']) : '(unknown)';
                wc_get_logger()->log('info', sprintf('[Webhook Registration] Registration found! Webhook ID: %s', $found_id));

                // If it exists but is disabled, warn the merchant instead of crashing
                if (isset($keyValue['attributes']['status']) && $keyValue['attributes']['status'] !== 'enabled') {
                    $this->add_error('A webhook for this site already exists on PayMongo but it is currently disabled. Please enable it in your PayMongo Dashboard to ensure payments sync correctly.');
                }

                $existingEvents = isset($keyValue['attributes']['events']) ? (array) $keyValue['attributes']['events'] : array();
                $requiredEvents = CYNDER_HOSTED_CHECKOUT_OVERRIDABLE_WEBHOOKS;

                $missingEvents = array_diff($requiredEvents, $existingEvents);

                if (!empty($missingEvents)) {
                    $missingEventsList = implode(', ', $missingEvents);
                    $this->add_error(sprintf(
                        'Your existing PayMongo webhook is missing the following required events: <strong>%s</strong>. Please delete the existing webhook in your PayMongo Dashboard and click "Save changes" here so the plugin can automatically recreate it with the correct events.',
                        esc_html($missingEventsList)
                    ));

                    wc_get_logger()->log('warning', sprintf(
                        '[Webhook Registration] Existing webhook (ID: %s) is missing events: %s', 
                        $found_id, 
                        sanitize_text_field($missingEventsList)
                    ));
                }
            } else {
                wc_get_logger()->log('info', '[Webhook Registration] No existing registration found. Proceeding to register webhook.');

                $createdWebhook = $this->client->createWebhook(CYNDER_HOSTED_CHECKOUT_OVERRIDABLE_WEBHOOKS, $webhookPaymentUrl);

                if (!is_array($createdWebhook) || array_key_exists("error", $createdWebhook)) {
                    // Handle null/malformed responses gracefully
                    if (!is_array($createdWebhook)) {
                        $error_msg = 'Received an invalid response from PayMongo while trying to create the webhook.';
                    } else {
                        $error_msg = is_array($createdWebhook["error"]) ? wp_json_encode($createdWebhook["error"]) : $createdWebhook["error"];
                    }

                    $this->add_error($error_msg);
                } else {
                    // Safely extract the ID to prevent PHP notices if the API response shape changes
                    $webhookId = isset($createdWebhook['data']['id']) ? $createdWebhook['data']['id'] : 'Unknown ID';

                    wc_get_logger()->log('info', sprintf('[Webhook Registration] Webhook registration success! Webhook ID: %s', $webhookId));
                }
            }

            $this->display_errors();
        }

        return $is_options_saved;
    }

    /**
     * PayMongo Hosted Checkout only charges in Philippine pesos, so hide the gateway on
     * stores (or multi-currency sessions) using anything else.
     */
    public function is_available()
    {
        if (function_exists('get_woocommerce_currency') && get_woocommerce_currency() !== self::CURRENCY) {
            return false;
        }

        return parent::is_available();
    }

    public function process_payment($order_id)
    {
        /** Get the actual order object via ID */
        $order = wc_get_order($order_id);

        if (!$order) {
            wc_add_notice(esc_html__('Order not found or invalid. Please try again.', 'paymongo-hosted-checkout-for-woocommerce'), 'error');
            return array('result' => 'fail');
        }

        if ($order->get_currency() !== self::CURRENCY) {
            wc_add_notice(esc_html__('This payment method only accepts payments in Philippine pesos (PHP).', 'paymongo-hosted-checkout-for-woocommerce'), 'error');
            return array('result' => 'fail');
        }

        $shopName = get_bloginfo('name');

        /** Fetch all the items in the user's cart */
        $items = [];
        foreach ($order->get_items() as $item) {
            if ($item instanceof \WC_Order_Item_Product) {
                $product = $item->get_product();

                // Get the original quantity to display in the name
                $original_qty = max(1, (int) $item->get_quantity());

                // Calculate the exact line total in cents without dividing by quantity
                $line_total_cents = (int) round(((float) $item->get_total() + (float) $item->get_total_tax()) * 100);

                if ($line_total_cents <= 0) {
                    // Free items carry no amount; PayMongo line items must be positive.
                    continue;
                }

                $line_item = array(
                    'currency' => self::CURRENCY,
                    'amount' => $line_total_cents,
                    'name' => html_entity_decode(wp_strip_all_tags($item->get_name()), ENT_QUOTES | ENT_HTML5, 'UTF-8') . ' (Qty: ' . $original_qty . ')',
                    'quantity' => 1,
                );

                if ($product) {
                    // Product descriptions are HTML (tags, &amp; etc.); the hosted page shows plain text.
                    $description = trim((string) preg_replace(
                        '/\s+/u',
                        ' ',
                        html_entity_decode(
                            wp_strip_all_tags(str_replace(array('</p>', '</li>', '<br>', '<br/>', '<br />'), ' ', (string) $product->get_description())),
                            ENT_QUOTES | ENT_HTML5,
                            'UTF-8'
                        )
                    ));
                    if ($description !== '') {
                        $line_item['description'] = $description;
                    }

                    $image = wp_get_attachment_image_src(get_post_thumbnail_id($item->get_product_id()), 'single-post-thumbnail');
                    if (is_array($image) && !empty($image[0])) {
                        $line_item['images'] = array($image[0]);
                    }
                }

                array_push($items, $line_item);
            }
        }

        foreach ($order->get_items('shipping') as $item) {
            if ($item instanceof \WC_Order_Item_Shipping) {
                // Calculate shipping total including tax in cents
                $shipping_total_cents = (int) round(((float) $item->get_total() + (float) $item->get_total_tax()) * 100);

                if ($shipping_total_cents > 0) {
                    array_push($items, array(
                        'currency' => self::CURRENCY,
                        'amount' => $shipping_total_cents,
                        'name' => $item->get_name(),
                        'quantity' => 1,
                    ));
                }
            }
        }

        foreach ($order->get_items('fee') as $item) {
            if ($item instanceof \WC_Order_Item_Fee) {
                // Calculate fee total including tax in cents
                $fee_total_cents = (int) round(((float) $item->get_total() + (float) $item->get_total_tax()) * 100);

                if ($fee_total_cents > 0) {
                    array_push($items, array(
                        'currency' => self::CURRENCY,
                        'amount' => $fee_total_cents,
                        'name' => empty($item->get_name()) ? 'Fee' : $item->get_name(),
                        'quantity' => 1,
                    ));
                }
            }
        }

        $order_total_cents = (int) round((float) $order->get_total() * 100);

        if ($order_total_cents <= 0) {
            wc_add_notice(esc_html__('This order has no amount to pay, so it cannot be sent to PayMongo. Please contact the store.', 'paymongo-hosted-checkout-for-woocommerce'), 'error');
            return array('result' => 'fail');
        }

        // Line items must add up to exactly what the order charges. Per-line rounding or discounts
        // applied as negative fees (which PayMongo line items cannot carry) can break that, so fall back
        // to a single line for the order total rather than over- or under-charging the customer.
        // Every line is sent with quantity 1 and its full line total (the quantity only appears in the
        // name), so the sum of 'amount' is the sum PayMongo will charge.
        if (empty($items) || array_sum(array_column($items, 'amount')) !== $order_total_cents) {
            $items = array(
                array(
                    'currency' => self::CURRENCY,
                    'amount' => $order_total_cents,
                    /* translators: %s: order number */
                    'name' => sprintf(__('Order #%s', 'paymongo-hosted-checkout-for-woocommerce'), $order->get_order_number()),
                    'quantity' => 1,
                ),
            );
        }

        $capabilities = $this->get_merchant_capabilities();
        $methods_to_send = $this->paymentMethods;

        if (is_wp_error($capabilities)) {
            // Fail-open: Log the error to WooCommerce logs for debugging, but do not block checkout
            wc_get_logger()->log('error', sprintf(
                '[process_payment] Capabilities API unavailable. Proceeding with fallback saved methods. Error: %s', 
                sanitize_text_field($capabilities->get_error_message())
            ), array('source' => 'paymongo-hosted-checkout-for-woocommerce'));

            // Set capabilities to false so we bypass the intersection and pass the raw saved methods
            $capabilities = false;
        }

        // Dynamically intersect the methods so disabled ones won't appear on the Hosted Checkout page.
        if ($capabilities !== false) {
            $methods_to_send = array_values(array_intersect($methods_to_send, $capabilities));
        }

        // If the API says nothing is active, fail early instead of sending unavailable methods.
        if (empty($methods_to_send)) {
            wc_add_notice(esc_html__('No active payment methods are enabled on your PayMongo account. Please complete your PayMongo setup or update the gateway settings.', 'paymongo-hosted-checkout-for-woocommerce'), 'error');
            return array('result' => 'fail');
        }

        // A retry (order-pay page, or a pending order reused after the cart changed) creates a new
        // session; expire the previous one so it can no longer be paid at its old amount.
        $previous_session_id = (string) $order->get_meta($this->id . '_checkout_session_id');
        if ($previous_session_id !== '') {
            $expired = $this->client->expireCheckoutSession($previous_session_id);
            if (!is_array($expired) || array_key_exists('error', $expired)) {
                // Expiry fails when the session is already paid (the webhook may not have landed yet).
                // Never hand the customer a second payable session in that case.
                $previous = $this->client->retrieveCheckoutSession($previous_session_id);
                $previous_attrs = (is_array($previous) && isset($previous['data']['attributes']) && is_array($previous['data']['attributes']))
                    ? $previous['data']['attributes']
                    : array();

                if (!empty($previous_attrs['payments'])) {
                    wc_get_logger()->log('warning', sprintf(
                        '[process_payment] Previous checkout session %s for order %d is already paid; not creating a new one.',
                        sanitize_text_field($previous_session_id),
                        (int) $order_id
                    ));
                    wc_add_notice(esc_html__('We have already received a payment for this order. It will be confirmed shortly.', 'paymongo-hosted-checkout-for-woocommerce'), 'notice');
                    return array('result' => 'success', 'redirect' => $this->get_return_url($order));
                }

                // Warning, not info: if the status lookup also failed we cannot rule out a duplicate payment.
                wc_get_logger()->log('warning', sprintf(
                    '[process_payment] Could not expire previous checkout session %s for order %d (it may already be expired or paid).',
                    sanitize_text_field($previous_session_id),
                    (int) $order_id
                ));
            }
        }

        /** Create the payment payload */
        $payload = array(
            'data' => array(
                'attributes' => array(
                    'billing' => array(
                        'address' => array(
                            'line1' => $order->get_billing_address_1(),
                            'line2' => $order->get_billing_address_2(),
                            'city' => $order->get_billing_city(),
                            'state' => $order->get_billing_state(),
                            'postal_code' => $order->get_billing_postcode(),
                            'country' => $order->get_billing_country(),
                        ),
                        'name' => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                        'email' => $order->get_billing_email(),
                        'phone' => $order->get_billing_phone(),

                    ),
                    'line_items' => $items,
                    'payment_method_types' => $methods_to_send,
                    'send_email_receipt' => $this->get_option('send_email_receipt') === 'yes',
                    'pass_on_fees' => $this->get_option('pass_on_fees') === 'yes',
                    'show_description' => true,
                    'show_line_items' => true,
                    'cancel_url' => $order->get_checkout_payment_url(),
                    'reference_number' => (string) $order_id,
                    'success_url' => $order->get_checkout_order_received_url(),
                    'description' => $shopName . ' - ' . $order_id,
                    'metadata' => array(
                        'agent' => $this->agent,
                        'plugin' => 'woocommerce_v2',
                        'version' => CYNDER_HOSTED_CHECKOUT_PLUGIN_VERSION,
                        'store_name' => $shopName,
                        'site_url' => \Cynder\WP\Utils::canonicalSiteUrl(),
                        'order_id' => (string) $order_id,
                        'customer_id' => strval($order->get_customer_id()),
                    ),
                ),
            ),
        );

        /** Assign header values */
        $request_args = array(
            'body' => json_encode($payload),
            'method' => 'POST',
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode($this->secret_key . ':'),
                'Content-Type' => 'application/json',
                'Accept' => 'application/json'
            ),
            'timeout' => 10
        );

        $response = wp_remote_post(self::API_URL, $request_args);
        $body = $this->handleResponse($response);

        if (!is_array($body)) {
            $sanitized_body = sanitize_text_field((string) $body);
            wc_get_logger()->log('error', '[process_payment] PayMongo API Error: Invalid/empty JSON response from checkout sessions API. Body: ' . wc_print_r($sanitized_body, true));
            wc_add_notice(esc_html__('Payment session failed to initialize. Please try again.', 'paymongo-hosted-checkout-for-woocommerce'), 'error');
            return array(
                'result' => 'fail',
                'redirect' => ''
            );
        }

        if (isset($body['error'])) {
            $customer_message = __('Payment session failed to initialize. Please try again.', 'paymongo-hosted-checkout-for-woocommerce');
            $detailed_message = '';
            if (is_array($body['error']) && isset($body['error']['errors'][0]['detail'])) {
                $detailed_message = (string) $body['error']['errors'][0]['detail'];
            } elseif (is_string($body['error'])) {
                $detailed_message = $body['error'];
            }

            // Log full detail for troubleshooting, but avoid leaking it to customers by default.
            $sanitized_error = map_deep($body['error'], 'sanitize_text_field');
            wc_get_logger()->log('error', '[process_payment] PayMongo API Error: ' . wc_print_r($sanitized_error, true));

            if ($this->debug_mode === 'yes' && current_user_can('manage_woocommerce') && !empty($detailed_message)) {
                $customer_message = $detailed_message;
            }

            wc_add_notice(esc_html($customer_message), 'error');
            return array(
                'result' => 'fail',
                'redirect' => ''
            );
        }

        // Defensive shape check for the expected PayMongo API response
        if (
            !isset($body['data']['id'], $body['data']['attributes']['checkout_url'])
            || !is_string($body['data']['attributes']['checkout_url'])
            || empty($body['data']['attributes']['checkout_url'])
        ) {
            // Log the shape only; a checkout session echoes back the customer's billing details.
            wc_get_logger()->log('error', '[process_payment] PayMongo API Error: Unexpected response structure from checkout sessions API. Top-level keys: ' . sanitize_text_field(implode(', ', array_keys($body))));
            wc_add_notice(esc_html__('Payment session failed to initialize. Please try again or contact support.', 'paymongo-hosted-checkout-for-woocommerce'), 'error');

            return array(
                'result' => 'fail',
                'redirect' => ''
            );
        }

        $session_id = $body['data']['id'];
        $checkout_url = esc_url_raw($body['data']['attributes']['checkout_url']);
        if (empty($checkout_url)) {
            wc_add_notice(esc_html__('Payment session failed to initialize. Please try again.', 'paymongo-hosted-checkout-for-woocommerce'), 'error');
            return array('result' => 'fail');
        }

        /** Store checkout_session_id and checkout_url in WC order meta */
        $order->update_meta_data($this->id . '_checkout_session_id', $session_id);
        $order->update_meta_data($this->id . '_checkout_url', $checkout_url);

        // Clear any stale values from previous attempts; v2 may not always return payment_intent immediately.
        $order->delete_meta_data($this->id . '_payment_intent_id');
        $order->delete_meta_data($this->id . '_client_key');

        /** Backwards compatibility logic: assign payment intent if v2 immediately returns it */
        if (isset($body['data']['attributes']['payment_intent']) && is_array($body['data']['attributes']['payment_intent'])) {
            $paymentIntent = $body['data']['attributes']['payment_intent'];
            if (isset($paymentIntent['id'])) {
                $order->update_meta_data($this->id . '_payment_intent_id', $paymentIntent['id']);
            }
            if (isset($paymentIntent['attributes']['client_key'])) {
                $order->update_meta_data($this->id . '_client_key', $paymentIntent['attributes']['client_key']);
            } elseif (isset($paymentIntent['attributes']['client'])) {
                $order->update_meta_data($this->id . '_client_key', $paymentIntent['attributes']['client']);
            }
        }

        $order->save_meta_data();

        /** Write private order note */
        $order->add_order_note(
            sprintf(
                /* translators: 1: PayMongo checkout session id, 2: WooCommerce order reference */
                __('PayMongo session created. Session ID: %1$s, Reference: %2$s', 'paymongo-hosted-checkout-for-woocommerce'),
                sanitize_text_field($session_id),
                sanitize_text_field((string) $order_id)
            )
        );

        return array(
            'result' => 'success',
            'redirect' => $checkout_url,
        );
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

        $body = json_decode($response['body'], true);

        return $body;
    }

    /**
     * Process a refund via PayMongo API.
     *
     * @param int    $order_id Order ID.
     * @param float  $amount   Refund amount.
     * @param string $reason   Refund reason.
     * @return bool|\WP_Error True on success, WP_Error on failure.
     */
    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order = wc_get_order($order_id);

        if (!$order) {
            return new \WP_Error('error', __('Order not found.', 'paymongo-hosted-checkout-for-woocommerce'));
        }

        // The webhook handler stores the payment ID as the transaction ID during payment_complete()
        $payment_id = $order->get_transaction_id();

        if (empty($payment_id)) {
            return new \WP_Error('error', __('PayMongo Payment ID not found for this order.', 'paymongo-hosted-checkout-for-woocommerce'));
        }

        // Fetch the payment from PayMongo to verify the source type
        $payment_response = $this->client->retrievePayment($payment_id);

        if (!is_array($payment_response) || array_key_exists('error', $payment_response)) {
            return new \WP_Error('error', __('Failed to retrieve payment details from PayMongo.', 'paymongo-hosted-checkout-for-woocommerce'));
        }

        // Block QR Ph and UBP Online refunds before making the refund API call
        $source_type = $payment_response['data']['attributes']['source']['type'] ?? '';
        if (in_array($source_type, ['qrph', 'dob_ubp'], true)) {
            $method_name = $source_type === 'qrph' ? 'QR Ph' : 'UBP Online';
            /* translators: %s: payment method name */
            return new \WP_Error('error', sprintf(__('Refunds are not supported for %s payments.', 'paymongo-hosted-checkout-for-woocommerce'), $method_name));
        }

        if ($source_type === 'paymaya') {
            $date_paid = $order->get_date_paid();

            // Determine when the payment was captured; enforce same-day refunds for Maya.
            $paid_timestamp = $date_paid ? (int) $date_paid->getTimestamp() : null;

            if (!$paid_timestamp) {
                $paid_at = $payment_response['data']['attributes']['paid_at'] ?? null;

                if (is_numeric($paid_at)) {
                    $paid_timestamp = (int) $paid_at;
                } elseif (is_string($paid_at) && trim($paid_at) !== '') {
                    $parsed = strtotime($paid_at);
                    $paid_timestamp = $parsed !== false ? (int) $parsed : null;
                }
            }

            if (!$paid_timestamp) {
                return new \WP_Error('error', __('Unable to determine the payment date for this Maya transaction; refunds are only allowed on the same day the payment was made.', 'paymongo-hosted-checkout-for-woocommerce'));
            }

            $timezone_string = get_option( 'timezone_string' );
            if ( is_string( $timezone_string ) && $timezone_string !== '' ) {
                try {
                    $timezone            = new \DateTimeZone( $timezone_string );
                    $paid_date_string    = ( new \DateTimeImmutable( '@' . $paid_timestamp ) )->setTimezone( $timezone )->format( 'Y-m-d' );
                    $current_date_string = ( new \DateTimeImmutable( 'now', $timezone ) )->format( 'Y-m-d' );
                } catch ( \Exception $e ) {
                    $paid_date_string    = date_i18n( 'Y-m-d', $paid_timestamp );
                    $current_date_string = date_i18n( 'Y-m-d' );
                }
            } else {
                $paid_date_string    = date_i18n( 'Y-m-d', $paid_timestamp );
                $current_date_string = date_i18n( 'Y-m-d' );
            }

			if ( $paid_date_string !== $current_date_string ) {
				return new \WP_Error( 'error', __( 'Maya payments can only be refunded on the same day the original payment was made.', 'paymongo-hosted-checkout-for-woocommerce' ) );
			}
		}

        // Map WooCommerce reason string to PayMongo enumerated values
        $reason_lower = strtolower(trim((string) $reason));
        $paymongo_reason = 'others'; // Default

        if (strpos($reason_lower, 'duplicate') !== false) {
            $paymongo_reason = 'duplicate';
        } elseif (strpos($reason_lower, 'fraud') !== false) {
            $paymongo_reason = 'fraudulent';
        } elseif (strpos($reason_lower, 'requested by customer') !== false) {
            $paymongo_reason = 'requested_by_customer';
        }

        $amount = $amount === null
            ? ((float) $order->get_total() - (float) $order->get_total_refunded())
            : (float) $amount;

        if ($amount <= 0) {
            return new \WP_Error('error', __('Refund amount must be greater than zero.', 'paymongo-hosted-checkout-for-woocommerce'));
        }

        $amount_cents = (int) round($amount * 100);

        // Call the Refunds API
        $refund_response = $this->client->createRefund($amount_cents, $payment_id, $paymongo_reason, $reason);

        // Handle API Failure
        if (is_array($refund_response) && array_key_exists('error', $refund_response)) {
            $error_payload = $refund_response['error'];
            if (is_array($error_payload)) {
                $api_errors = $error_payload['errors'] ?? [];
                if (!empty($api_errors) && is_array($api_errors)) {
                    $error_code = $api_errors[0]['code'] ?? '';

                    // Translate non-refundable state to a merchant-readable message
                    if ($error_code === 'payment_not_refundable') {
                        return new \WP_Error('error', __('This payment cannot be refunded. It may have already been refunded or the payment method does not support it.', 'paymongo-hosted-checkout-for-woocommerce'));
                    }
                    // Return generic API detail if not specifically mapped
                    return new \WP_Error('error', $api_errors[0]['detail'] ?? __('Failed to issue refund via PayMongo.', 'paymongo-hosted-checkout-for-woocommerce'));
                }
            } elseif (is_string($error_payload) && $error_payload !== '') {
                return new \WP_Error('error', $error_payload);
            }

            return new \WP_Error('error', __('Failed to issue refund via PayMongo.', 'paymongo-hosted-checkout-for-woocommerce'));
        }

        // Handle API Success
        if (is_array($refund_response) && isset($refund_response['data']['id'])) {
            $refund_id = $refund_response['data']['id'];

            $decimals = wc_get_price_decimals();
            // wc_create_refund() saves the refund before calling process_refund(), so the order's
            // refunded total already includes this amount.
            $remaining_refundable = max(0.0, round((float) $order->get_total() - (float) $order->get_total_refunded(), $decimals));
            $is_partial = $remaining_refundable > 0.0;

			if ( $is_partial ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: PayMongo refund ID, 2: refund amount, 3: remaining refundable amount */
						__( 'Partial refund issued via PayMongo. Refund ID: %1$s, Amount: ₱%2$s, Remaining refundable: ₱%3$s', 'paymongo-hosted-checkout-for-woocommerce' ),
						sanitize_text_field( $refund_id ),
						number_format( (float) $amount, $decimals ),
						number_format( (float) $remaining_refundable, $decimals )
					)
				);
            } else {
                // Write standard full refund note
                $order->add_order_note(
                    sprintf(
                        /* translators: 1: PayMongo refund ID, 2: refund amount */
                        __('Refund issued via PayMongo. Refund ID: %1$s, Amount: ₱%2$s', 'paymongo-hosted-checkout-for-woocommerce'),
                        sanitize_text_field($refund_id),
                        number_format((float) $amount, $decimals)
                    )
                );
            }

            return true;
        }

        return new \WP_Error('error', __('Unknown error occurred while processing refund.', 'paymongo-hosted-checkout-for-woocommerce'));
    }

    /**
     * Hook into order status changes to expire the PayMongo checkout session
     * upon order cancellation.
     *
     * @param int      $order_id   The WooCommerce order ID.
     * @param string   $old_status The previous status of the order.
     * @param string   $new_status The new status of the order.
     * @param \WC_Order $order      The WooCommerce order object.
     */
    public function handle_order_cancelled($order_id, $old_status, $new_status, $order)
    {
        // Only proceed if the order is being cancelled
        if ($new_status !== 'cancelled') {
            return;
        }

        // Only proceed if the payment method used was this gateway
        if ($order->get_payment_method() !== $this->id) {
            return;
        }

        $session_id = $order->get_meta($this->id . '_checkout_session_id');

        // Gracefully exit if no session ID exists
        if (empty($session_id)) {
            return;
        }

        // Call the API to expire the session
        $response = $this->client->expireCheckoutSession($session_id);

        if (!is_array($response) || array_key_exists('error', $response)) {
            $error_details = 'Unknown API error';
            if (is_array($response) && array_key_exists('error', $response)) {
                $error_details = is_string($response['error']) ? $response['error'] : wp_json_encode($response['error']);
            } elseif ($response === null) {
                $error_details = 'Invalid/empty JSON response from API';
            }
            wc_get_logger()->log('error', sprintf(
                '[handle_order_cancelled] Failed to expire checkout session %s for order %d. Details: %s',
                sanitize_text_field((string) $session_id),
                (int) $order_id,
                sanitize_text_field($error_details)
            ));

            $order->add_order_note(
                sprintf(
                    /* translators: 1: PayMongo checkout session id */
                    __('Failed to expire PayMongo checkout session (%1$s). Please check the WooCommerce logs for details.', 'paymongo-hosted-checkout-for-woocommerce'),
                    sanitize_text_field((string) $session_id)
                )
            );
        } else {
            $order->add_order_note(
                sprintf(
                    /* translators: 1: PayMongo checkout session id */
                    __('PayMongo checkout session %1$s expired successfully.', 'paymongo-hosted-checkout-for-woocommerce'),
                    sanitize_text_field((string) $session_id)
                )
            );
        }
    }

    /**
     * Cache keys for the merchant capabilities: [primary transient, freshness transient, last-known-good option].
     */
    private function get_capability_cache_keys($secret_key)
    {
        $cache_key = $this->id . '_merchant_capabilities_' . md5((string) $secret_key);

        return array(
            $cache_key,
            $cache_key . '_freshness',
            $this->id . '_lkg_capabilities_' . md5((string) $secret_key),
        );
    }

    /**
     * Reads the merchant capabilities from the existing caches only. Never calls the API or schedules a refresh,
     * so it is safe to use while rendering. Returns false when there is nothing to filter by.
     */
    private function get_cached_capabilities()
    {
        if ($this->get_option('test_mode') === 'yes') {
            return false;
        }

        if (is_array($this->merchant_capabilities)) {
            return $this->merchant_capabilities;
        }

        $secret_key = $this->get_active_secret_key();
        if (empty($secret_key)) {
            return false;
        }

        list($cache_key, , $lkg_key) = $this->get_capability_cache_keys($secret_key);

        $capabilities = get_transient($cache_key);
        if (!is_array($capabilities)) {
            $capabilities = get_option($lkg_key);
        }

        return is_array($capabilities) ? $capabilities : false;
    }

    /**
     * Retrieve and cache the active payment methods from the PayMongo API.
     * @param bool $force_sync If true, forces a synchronous API call on cold cache (used in Admin).
     *                         If false, schedules an async refresh and fails-open (used in Checkout).
     * @return array|false|\WP_Error Array of active method keys, false to bypass filtering, or WP_Error on hard failure.
     */
    public function get_merchant_capabilities($force_sync = false)
    {
        // Bypass capability filtering when Test Mode is active.
        // Returning false tells the rest of the plugin to allow all payment methods.
        if ($this->get_option('test_mode') === 'yes') {
            return false;
        }

        if ($this->merchant_capabilities !== null) {
            return $this->merchant_capabilities;
        }

        $active_secret_key = $this->get_active_secret_key();
        if (empty($active_secret_key)) {
            return false;
        }

        list($cache_key, $freshness_key, $lkg_key) = $this->get_capability_cache_keys($active_secret_key);

        $capabilities = get_transient($cache_key);

        if (is_array($capabilities)) {
            // Check freshness and trigger async background update if stale
            if (get_transient($freshness_key) === false) {
                // Throttle refresh attempts and avoid piling up scheduled events if WP-Cron is delayed/disabled.
                set_transient($freshness_key, 'refreshing', 5 * MINUTE_IN_SECONDS);
                if (!wp_next_scheduled($this->id . '_refresh_capabilities_async')) {
                    wp_schedule_single_event(time(), $this->id . '_refresh_capabilities_async');
                }
            }
            $this->merchant_capabilities = $capabilities;
            return $capabilities;
        }

        $lkg_capabilities = get_option($lkg_key);

        if (is_array($lkg_capabilities) && !$force_sync) {
            // Unblock checkout instantly using the LKG fallback, but trigger background refresh
            set_transient($freshness_key, 'refreshing', 5 * MINUTE_IN_SECONDS);
            if (!wp_next_scheduled($this->id . '_refresh_capabilities_async')) {
                wp_schedule_single_event(time(), $this->id . '_refresh_capabilities_async');
            }
            $this->merchant_capabilities = $lkg_capabilities;
            return $lkg_capabilities; // Returns an array, preserving the intersection!
        }

        // No cached value: honor a short backoff to avoid hammering the API on repeated failures.
        if (get_transient($freshness_key) === 'retry' && !$force_sync) {
            $error = new \WP_Error('api_unavailable', __('Unable to verify available payment methods from PayMongo. Please check your API keys and try again later.', 'paymongo-hosted-checkout-for-woocommerce'));
            $this->merchant_capabilities = $error;
            return $error;
        }

        $api_capabilities = $this->fetch_capabilities_from_api();

        if ($api_capabilities !== false) {
            // Success: Prime the primary cache and freshness lock
            set_transient($cache_key, $api_capabilities, WEEK_IN_SECONDS);
            set_transient($freshness_key, 'fresh', 15 * MINUTE_IN_SECONDS);
            if (false === get_option($lkg_key, false)) {
                add_option($lkg_key, $api_capabilities, '', false);
            } else {
                update_option($lkg_key, $api_capabilities);
            }

            $this->merchant_capabilities = $api_capabilities;
            return $api_capabilities;
        }

        // Failure: back off for a few minutes before retrying.
        set_transient($freshness_key, 'retry', 5 * MINUTE_IN_SECONDS);
        $error = new \WP_Error('api_unavailable', __('Unable to verify available payment methods from PayMongo. Please check your API keys and try again later.', 'paymongo-hosted-checkout-for-woocommerce'));
        $this->merchant_capabilities = $error;
        return $error;
    }

    /**
     * Call the Client to fetch API capabilities and parse them gracefully.
     */
    private function fetch_capabilities_from_api()
    {
        $active_secret_key = $this->get_active_secret_key();
        if (empty($active_secret_key)) {
            if ($this->debug_mode === 'yes') {
                wc_get_logger()->log('warning', '[fetch_capabilities] Secret key is empty. Cannot fetch capabilities.');
            }
            return false;
        }

        $client = new Cynder_Hosted_Checkout_Plugin_Client($active_secret_key);
        $response = $client->retrieveAccountCapabilities();

        // Avoid logging full successful API responses (may contain sensitive merchant/account details).
        if ($this->debug_mode === 'yes' && is_array($response) && isset($response['error'])) {
            $sanitized_error = map_deep($response['error'], 'sanitize_text_field');
            wc_get_logger()->log('warning', '[fetch_capabilities] PayMongo API Error: ' . wc_print_r($sanitized_error, true));
        }

        if (is_array($response)) {
            // Empty array can be a valid "no active methods" response.
            if ($response === array()) {
                return array();
            }

            // If the API request failed (e.g., 401 Unauthorized or 404 Not Found)
            if (isset($response['error'])) {
                return false;
            }

            // Shape 1: Standard JSON API format with attributes (e.g., /v1/accounts/me)
            if (isset($response['data']['attributes']['payment_methods']) && is_array($response['data']['attributes']['payment_methods'])) {
                return $response['data']['attributes']['payment_methods'];
            }
            if (isset($response['data']['attributes']['available_payment_methods']) && is_array($response['data']['attributes']['available_payment_methods'])) {
                return $response['data']['attributes']['available_payment_methods'];
            }
            if (isset($response['data']['attributes']['capabilities']) && is_array($response['data']['attributes']['capabilities'])) {
                $capabilities = array();
                foreach ($response['data']['attributes']['capabilities'] as $method => $status) {
                    if ($status === 'active' || $status === 'enabled' || $status === true) {
                        $capabilities[] = $method;
                    }
                }
                return $capabilities;
            }

            // Shape 2: Flat list nested inside 'data' (e.g. ['data' => ['card', 'gcash']])
            if (isset($response['data']) && is_array($response['data'])) {
                $is_flat_list = true;
                foreach ($response['data'] as $item) {
                    if (!is_string($item)) {
                        $is_flat_list = false;
                        break;
                    }
                }
                if ($is_flat_list) {
                    return $response['data']; // Returns even if empty, meaning zero methods are active
                }
            }

            // Shape 3: Direct flat array (e.g. ['card', 'gcash'])
            $capabilities = array_filter($response, 'is_string');

            // Treat an empty flat list as a valid "no active methods" result.
            if (array_values($response) === $response && count($capabilities) === count($response)) {
                return array_values($capabilities);
            }
        }

        return false;
    }

    /**
     * Triggered via WP-Cron to refresh merchant capabilities in the background
     * without making the customer wait during checkout.
     */
    public function async_refresh_capabilities()
    {
        if ($this->get_option('test_mode') === 'yes') {
            return;
        }

        $active_secret_key = $this->get_active_secret_key();
        if (empty($active_secret_key)) {
            return;
        }

        $cache_key = $this->id . '_merchant_capabilities_' . md5((string) $active_secret_key);
        $freshness_key = $cache_key . '_freshness';
        $lkg_key = $this->id . '_lkg_capabilities_' . md5((string) $active_secret_key);

        $api_capabilities = $this->fetch_capabilities_from_api();

        if ($api_capabilities !== false) {
            // Success: Update the primary cache and reset the freshness timer
            set_transient($cache_key, $api_capabilities, WEEK_IN_SECONDS);
            set_transient($freshness_key, 'fresh', 15 * MINUTE_IN_SECONDS);
            if (false === get_option($lkg_key, false)) {
                add_option($lkg_key, $api_capabilities, '', false);
            } else {
                update_option($lkg_key, $api_capabilities);
            }
        } else {
            // Failure: Keep the old 24-hour cache data as a fallback so we don't break checkout!
            // Just reset the freshness check for 5 minutes so we can try the API again soon.
            set_transient($freshness_key, 'retry', 5 * MINUTE_IN_SECONDS);
        }
    }
}
