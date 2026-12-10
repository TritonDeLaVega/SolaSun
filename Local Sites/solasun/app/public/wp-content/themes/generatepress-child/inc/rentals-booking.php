<?php
defined('ABSPATH') || exit;

function solasun_rentals_table_name() {
    global $wpdb;

    return $wpdb->prefix . 'solasun_rental_week_locks';
}

function solasun_rentals_install_table() {
    if (! class_exists('WooCommerce') || get_option('solasun_rentals_db_version') === '1') {
        return;
    }

    global $wpdb;

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $table_name      = solasun_rentals_table_name();
    $charset_collate = $wpdb->get_charset_collate();
    $sql             = "CREATE TABLE {$table_name} (
        product_id bigint(20) unsigned NOT NULL,
        week_start date NOT NULL,
        order_id bigint(20) unsigned NOT NULL,
        status varchar(20) NOT NULL,
        expires_at bigint(20) unsigned NULL,
        PRIMARY KEY  (product_id, week_start),
        KEY order_id (order_id),
        KEY status_expires (status, expires_at)
    ) {$charset_collate};";

    dbDelta($sql);

    $table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table_name)));

    if ($table_exists === $table_name) {
        update_option('solasun_rentals_db_version', '1', false);
        return;
    }

    error_log('SolaSun could not create the rental availability table: ' . $wpdb->last_error);
}
add_action('init', 'solasun_rentals_install_table', 30);

function solasun_rentals_table_is_ready() {
    return get_option('solasun_rentals_db_version') === '1';
}

function solasun_rentals_is_product($product_id) {
    $product = wc_get_product($product_id);

    if ($product && $product->is_type('variation')) {
        $product_id = $product->get_parent_id();
    }

    $rentals_category = get_term_by('slug', 'rentals', 'product_cat');

    if (! $rentals_category || is_wp_error($rentals_category)) {
        return false;
    }

    $category_ids = array((int) $rentals_category->term_id);
    $children     = get_term_children($rentals_category->term_id, 'product_cat');

    if (! is_wp_error($children)) {
        $category_ids = array_merge($category_ids, array_map('intval', $children));
    }

    return has_term($category_ids, 'product_cat', $product_id);
}

function solasun_rentals_booking_window() {
    $today = new DateTimeImmutable('today', wp_timezone());
    $start = $today->modify('next monday');
    $end   = $start->modify('+51 weeks');

    return array(
        'start' => $start,
        'end'   => $end,
    );
}

function solasun_rentals_is_monday($date) {
    if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }

    $date_object = DateTimeImmutable::createFromFormat('!Y-m-d', $date, wp_timezone());
    $errors      = DateTimeImmutable::getLastErrors();

    if (! $date_object || ($errors && ($errors['warning_count'] || $errors['error_count']))) {
        return false;
    }

    return $date_object->format('Y-m-d') === $date && $date_object->format('N') === '1';
}

function solasun_rentals_clean_week_list($submitted_weeks) {
    if (! is_array($submitted_weeks)) {
        return array();
    }

    $weeks = array();

    foreach ($submitted_weeks as $week) {
        if (! is_string($week) && ! is_numeric($week)) {
            continue;
        }

        $week = sanitize_text_field(wp_unslash($week));

        if (solasun_rentals_is_monday($week)) {
            $weeks[] = $week;
        }
    }

    return array_values(array_unique($weeks));
}

function solasun_rentals_blocked_weeks($product_id) {
    $weeks = get_post_meta($product_id, '_solasun_rental_blocked_weeks', true);

    return is_array($weeks) ? array_values($weeks) : array();
}

function solasun_rentals_clear_expired_holds($product_id) {
    global $wpdb;

    if (! solasun_rentals_table_is_ready()) {
        return false;
    }

    $table_name = solasun_rentals_table_name();
    $query_ok   = true;
    $order_ids  = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT DISTINCT order_id
            FROM {$table_name}
            WHERE product_id = %d AND status = 'held' AND expires_at IS NOT NULL AND expires_at <= %d",
            $product_id,
            time()
        )
    );

    if (! is_array($order_ids)) {
        error_log('SolaSun could not load expired rental holds: ' . $wpdb->last_error);
        return false;
    }

    foreach ($order_ids as $order_id) {
        $order = wc_get_order($order_id);

        if ($order && in_array($order->get_status(), array('pending', 'on-hold', 'failed'), true)) {
            $order->update_status('cancelled', __('Rental reservation hold expired before payment.', 'generatepress-child'));
        } elseif ($order && in_array($order->get_status(), array('processing', 'completed'), true)) {
            $updated = $wpdb->update(
                $table_name,
                array(
                    'status'     => 'confirmed',
                    'expires_at' => null,
                ),
                array('order_id' => (int) $order_id),
                array('%s', '%d'),
                array('%d')
            );

            if (false === $updated) {
                error_log('SolaSun could not confirm an expired rental hold: ' . $wpdb->last_error);
                $query_ok = false;
            }
        } else {
            solasun_rentals_release_order_weeks($order_id);
        }
    }

    return $query_ok;
}

function solasun_rentals_get_calendar_weeks($product_id, $ignore_order_id = 0) {
    global $wpdb;

    $window     = solasun_rentals_booking_window();
    $start      = $window['start']->format('Y-m-d');
    $end        = $window['end']->format('Y-m-d');
    $reserved   = array();
    $availability_query_ok = solasun_rentals_table_is_ready();
    $table_name = solasun_rentals_table_name();

    if ($availability_query_ok) {
        $availability_query_ok = solasun_rentals_clear_expired_holds($product_id);
    }

    if ($availability_query_ok) {

        $reserved_weeks = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT week_start
                FROM {$table_name}
                WHERE product_id = %d
                    AND week_start BETWEEN %s AND %s
                    AND order_id != %d
                    AND (
                        status = 'confirmed'
                        OR (status = 'held' AND (expires_at IS NULL OR expires_at > %d))
                    )",
                $product_id,
                $start,
                $end,
                $ignore_order_id,
                time()
            )
        );

        if (! is_array($reserved_weeks)) {
            error_log('SolaSun could not load rental availability: ' . $wpdb->last_error);
            $availability_query_ok = false;
        } else {
            $reserved = array_fill_keys($reserved_weeks, true);
        }
    }

    $blocked = array_fill_keys(solasun_rentals_blocked_weeks($product_id), true);
    $weeks   = array();

    for ($offset = 0; $offset < 52; $offset++) {
        $week_start = $window['start']->modify('+' . $offset . ' weeks')->format('Y-m-d');

        $weeks[] = array(
            'start'     => $week_start,
            'available' => $availability_query_ok
                && ! isset($reserved[$week_start])
                && ! isset($blocked[$week_start]),
        );
    }

    return $weeks;
}

function solasun_rentals_validate_weeks($product_id, $weeks, $ignore_order_id = 0) {
    if (! solasun_rentals_table_is_ready() || empty($weeks) || count($weeks) > 52) {
        return false;
    }

    $window       = solasun_rentals_booking_window();
    $week_status  = array_column(solasun_rentals_get_calendar_weeks($product_id, $ignore_order_id), 'available', 'start');
    $unique_weeks = array_values(array_unique($weeks));

    if (count($unique_weeks) !== count($weeks)) {
        return false;
    }

    foreach ($unique_weeks as $week) {
        if (
            ! solasun_rentals_is_monday($week)
            || $week < $window['start']->format('Y-m-d')
            || $week > $window['end']->format('Y-m-d')
            || empty($week_status[$week])
        ) {
            return false;
        }
    }

    return true;
}

function solasun_rentals_format_weeks($weeks) {
    $labels = array();

    foreach ($weeks as $week) {
        $start = new DateTimeImmutable($week, wp_timezone());
        $end   = $start->modify('+6 days');

        $labels[] = wp_date('M j', $start->getTimestamp()) . ' - ' . wp_date('M j, Y', $end->getTimestamp());
    }

    return implode(', ', $labels);
}

function solasun_rentals_enqueue_booking_calendar() {
    if (! is_product()) {
        return;
    }

    $product_id = get_queried_object_id();

    if (! solasun_rentals_is_product($product_id)) {
        return;
    }

    $product = wc_get_product($product_id);

    if (! $product || ! $product->is_type('simple')) {
        return;
    }

    $script_path = get_stylesheet_directory() . '/assets/js/rental-calendar.js';

    wp_enqueue_script(
        'solasun-rental-calendar',
        get_stylesheet_directory_uri() . '/assets/js/rental-calendar.js',
        array(),
        filemtime($script_path),
        true
    );

    wp_localize_script(
        'solasun-rental-calendar',
        'SolaSunRentalCalendar',
        array(
            'weeks'       => solasun_rentals_get_calendar_weeks($product_id),
            'weeklyRate'  => (float) $product->get_regular_price(),
            'currency'    => get_woocommerce_currency(),
            'locale'      => 'en-PH',
            'weekdays'    => array(
                __('Mon', 'generatepress-child'),
                __('Tue', 'generatepress-child'),
                __('Wed', 'generatepress-child'),
                __('Thu', 'generatepress-child'),
                __('Fri', 'generatepress-child'),
                __('Sat', 'generatepress-child'),
                __('Sun', 'generatepress-child'),
            ),
            'strings'     => array(
                'available'      => __('Available', 'generatepress-child'),
                'unavailable'    => __('Unavailable', 'generatepress-child'),
                'selected'       => __('Selected', 'generatepress-child'),
                'selectWeeks'    => __('Select one or more available weeks.', 'generatepress-child'),
                'selectedWeeks'  => __('Selected weeks', 'generatepress-child'),
                'weeklyRate'     => __('Weekly rate', 'generatepress-child'),
                'total'          => __('Rental total', 'generatepress-child'),
                'noWeeks'        => __('No weeks are currently available to book.', 'generatepress-child'),
                'databaseError'  => __('The availability calendar is temporarily unavailable. Please try again later.', 'generatepress-child'),
            ),
        )
    );
}
add_action('wp_enqueue_scripts', 'solasun_rentals_enqueue_booking_calendar');

function solasun_rentals_weekly_price_html($price, $product) {
    if (
        is_admin()
        || (! is_product() && ! is_shop() && ! is_product_taxonomy())
        || ! solasun_rentals_is_product($product->get_id())
    ) {
        return $price;
    }

    $weekly_rate = $product->get_regular_price();

    if (! is_numeric($weekly_rate) || (float) $weekly_rate <= 0) {
        return $price;
    }

    return wp_kses_post(wc_price($weekly_rate)) . ' <span class="solasun-rental-price-suffix">' . esc_html__('/ week', 'generatepress-child') . '</span>';
}
add_filter('woocommerce_get_price_html', 'solasun_rentals_weekly_price_html', 20, 2);

function solasun_rentals_render_booking_calendar() {
    global $product;

    if (! $product || ! solasun_rentals_is_product($product->get_id())) {
        return;
    }

    if (! $product->is_type('simple')) {
        echo '<p class="solasun-rental-calendar-notice">' . esc_html__('Rental calendar bookings are currently supported for simple products only.', 'generatepress-child') . '</p>';
        return;
    }

    $weekly_rate = $product->get_regular_price();

    if (! is_numeric($weekly_rate) || (float) $weekly_rate <= 0) {
        echo '<p class="solasun-rental-calendar-notice">' . esc_html__('Set a regular weekly price for this rental before accepting bookings.', 'generatepress-child') . '</p>';
        return;
    }

    $calendar    = solasun_rentals_get_calendar_weeks($product->get_id());
    ?>
    <section class="solasun-rental-booking" aria-label="<?php esc_attr_e('Rental availability', 'generatepress-child'); ?>">
        <p class="solasun-rental-weekly-rate">
            <strong><?php esc_html_e('Weekly rate:', 'generatepress-child'); ?></strong>
            <?php echo wp_kses_post(wc_price($weekly_rate)); ?>
        </p>
        <p class="solasun-rental-booking-instructions">
            <?php esc_html_e('Choose one or more available calendar weeks. Each week runs Monday to Sunday.', 'generatepress-child'); ?>
        </p>
        <?php if (! solasun_rentals_table_is_ready()) : ?>
            <p class="solasun-rental-calendar-error" role="alert">
                <?php esc_html_e('The availability calendar is temporarily unavailable. Please try again later.', 'generatepress-child'); ?>
            </p>
        <?php else : ?>
            <div class="solasun-rental-calendar" data-rental-calendar>
                <div class="solasun-rental-calendar-header">
                    <button type="button" class="solasun-rental-calendar-nav" data-calendar-prev aria-label="<?php esc_attr_e('Previous month', 'generatepress-child'); ?>">&lsaquo;</button>
                    <h2 class="solasun-rental-calendar-month" data-calendar-month aria-live="polite"></h2>
                    <button type="button" class="solasun-rental-calendar-nav" data-calendar-next aria-label="<?php esc_attr_e('Next month', 'generatepress-child'); ?>">&rsaquo;</button>
                </div>
                <div class="solasun-rental-calendar-weekdays" data-calendar-weekdays></div>
                <div class="solasun-rental-calendar-days" data-calendar-days role="group" aria-label="<?php esc_attr_e('Choose available rental weeks', 'generatepress-child'); ?>"></div>
                <p class="solasun-rental-calendar-legend">
                    <span class="solasun-rental-legend-dot is-available"></span><?php esc_html_e('Available week', 'generatepress-child'); ?>
                    <span class="solasun-rental-legend-dot is-unavailable"></span><?php esc_html_e('Unavailable week', 'generatepress-child'); ?>
                </p>
            </div>
            <p class="solasun-rental-selection" data-rental-selection role="status" aria-live="polite">
                <?php esc_html_e('Select one or more available weeks.', 'generatepress-child'); ?>
            </p>
            <p class="solasun-rental-total">
                <strong><?php esc_html_e('Rental total:', 'generatepress-child'); ?></strong>
                <span data-rental-total><?php echo wp_kses_post(wc_price(0)); ?></span>
            </p>
        <?php endif; ?>
    </section>
    <?php
}
add_action('woocommerce_before_add_to_cart_button', 'solasun_rentals_render_booking_calendar', 5);

function solasun_rentals_get_posted_weeks() {
    return isset($_POST['solasun_rental_weeks'])
        ? solasun_rentals_clean_week_list((array) $_POST['solasun_rental_weeks'])
        : array();
}

function solasun_rentals_validate_add_to_cart($passed, $product_id, $quantity, $variation_id = 0) {
    $rental_product_id = $variation_id ? $variation_id : $product_id;

    if (! solasun_rentals_is_product($rental_product_id)) {
        return $passed;
    }

    if (! $passed) {
        return false;
    }

    $product = wc_get_product($rental_product_id);

    if (! $product || ! $product->is_type('simple')) {
        wc_add_notice(__('This rental must be set up as a simple product before it can be booked.', 'generatepress-child'), 'error');
        return false;
    }

    if (! is_numeric($product->get_regular_price()) || (float) $product->get_regular_price() <= 0) {
        wc_add_notice(__('Please set a regular weekly price for this rental before booking.', 'generatepress-child'), 'error');
        return false;
    }

    if (! empty(WC()->cart)) {
        foreach (WC()->cart->get_cart() as $cart_item) {
            $cart_product_id = ! empty($cart_item['variation_id']) ? $cart_item['variation_id'] : $cart_item['product_id'];

            if ((int) $cart_product_id === (int) $rental_product_id && solasun_rentals_is_product($cart_product_id)) {
                wc_add_notice(__('This rental is already in your cart. Remove it first if you need to change its selected weeks.', 'generatepress-child'), 'error');
                return false;
            }
        }
    }

    $weeks = solasun_rentals_get_posted_weeks();

    if (! solasun_rentals_validate_weeks($rental_product_id, $weeks)) {
        wc_add_notice(__('Choose at least one available week in the calendar. Availability can change, so please review your selection and try again.', 'generatepress-child'), 'error');
        return false;
    }

    return true;
}
add_filter('woocommerce_add_to_cart_validation', 'solasun_rentals_validate_add_to_cart', 10, 4);

function solasun_rentals_add_cart_item_data($cart_item_data, $product_id, $variation_id, $quantity) {
    $rental_product_id = $variation_id ? $variation_id : $product_id;

    if (! solasun_rentals_is_product($rental_product_id)) {
        return $cart_item_data;
    }

    $cart_item_data['solasun_rental_weeks'] = solasun_rentals_get_posted_weeks();

    return $cart_item_data;
}
add_filter('woocommerce_add_cart_item_data', 'solasun_rentals_add_cart_item_data', 10, 4);

function solasun_rentals_sold_individually($sold_individually, $product) {
    return solasun_rentals_is_product($product->get_id()) ? true : $sold_individually;
}
add_filter('woocommerce_is_sold_individually', 'solasun_rentals_sold_individually', 10, 2);

function solasun_rentals_set_cart_price($cart) {
    if (is_admin() && ! defined('DOING_AJAX')) {
        return;
    }

    foreach ($cart->get_cart() as $cart_item) {
        $product_id = ! empty($cart_item['variation_id']) ? $cart_item['variation_id'] : $cart_item['product_id'];

        if (! solasun_rentals_is_product($product_id) || empty($cart_item['solasun_rental_weeks'])) {
            continue;
        }

        $product = wc_get_product($product_id);
        $weeks   = solasun_rentals_clean_week_list($cart_item['solasun_rental_weeks']);
        $rate    = $product ? (float) $product->get_regular_price() : 0;

        if ($rate > 0 && $weeks) {
            $rental_total = $rate * count($weeks);
            $cart_item['data']->set_regular_price($rental_total);
            $cart_item['data']->set_sale_price('');
            $cart_item['data']->set_price($rental_total);
        }
    }
}
add_action('woocommerce_before_calculate_totals', 'solasun_rentals_set_cart_price', 20);

function solasun_rentals_validate_cart_items() {
    if (! function_exists('WC') || ! WC()->cart) {
        return;
    }

    foreach (WC()->cart->get_cart() as $cart_item) {
        $product_id = ! empty($cart_item['variation_id']) ? $cart_item['variation_id'] : $cart_item['product_id'];

        if (! solasun_rentals_is_product($product_id)) {
            continue;
        }

        $weeks = isset($cart_item['solasun_rental_weeks'])
            ? solasun_rentals_clean_week_list($cart_item['solasun_rental_weeks'])
            : array();

        if (! solasun_rentals_validate_weeks($product_id, $weeks)) {
            wc_add_notice(
                sprintf(
                    /* translators: %s: rental product name */
                    __('One or more selected weeks for %s are no longer available. Remove the rental from your cart and choose different weeks.', 'generatepress-child'),
                    get_the_title($product_id)
                ),
                'error'
            );
        }
    }
}
add_action('woocommerce_check_cart_items', 'solasun_rentals_validate_cart_items');

function solasun_rentals_cart_item_data_display($item_data, $cart_item) {
    $product_id = ! empty($cart_item['variation_id']) ? $cart_item['variation_id'] : $cart_item['product_id'];

    if (! solasun_rentals_is_product($product_id) || empty($cart_item['solasun_rental_weeks'])) {
        return $item_data;
    }

    $weeks = solasun_rentals_clean_week_list($cart_item['solasun_rental_weeks']);

    $item_data[] = array(
        'key'   => __('Rental weeks', 'generatepress-child'),
        'value' => esc_html(solasun_rentals_format_weeks($weeks)),
    );

    return $item_data;
}
add_filter('woocommerce_get_item_data', 'solasun_rentals_cart_item_data_display', 10, 2);

function solasun_rentals_add_order_item_meta($item, $cart_item_key, $values, $order) {
    $product_id = ! empty($values['variation_id']) ? $values['variation_id'] : $values['product_id'];

    if (! solasun_rentals_is_product($product_id) || empty($values['solasun_rental_weeks'])) {
        return;
    }

    $weeks = solasun_rentals_clean_week_list($values['solasun_rental_weeks']);

    $item->add_meta_data('_solasun_rental_weeks', wp_json_encode($weeks), true);
    $item->add_meta_data('Rental weeks', solasun_rentals_format_weeks($weeks), true);
    $item->add_meta_data('Weekly rate', wp_strip_all_tags(wc_price(wc_get_product($product_id)->get_regular_price())), true);
}
add_action('woocommerce_checkout_create_order_line_item', 'solasun_rentals_add_order_item_meta', 10, 4);

function solasun_rentals_release_order_weeks($order_id) {
    global $wpdb;

    if (! solasun_rentals_table_is_ready()) {
        return;
    }

    $deleted = $wpdb->delete(solasun_rentals_table_name(), array('order_id' => (int) $order_id), array('%d'));

    if (false === $deleted) {
        error_log('SolaSun could not release rental reservations for order ' . (int) $order_id . ': ' . $wpdb->last_error);
    }
}
add_action('woocommerce_trash_order', 'solasun_rentals_release_order_weeks');

function solasun_rentals_hold_minutes() {
    $minutes = absint(get_option('woocommerce_hold_stock_minutes', 60));

    return $minutes > 0 ? $minutes : 60;
}

function solasun_rentals_schedule_hold_expiry($order_id, $expires_at) {
    if (function_exists('as_schedule_single_action')) {
        as_schedule_single_action($expires_at, 'solasun_rentals_expire_order_hold', array((int) $order_id), 'solasun-rentals', true);
    } else {
        wp_schedule_single_event($expires_at, 'solasun_rentals_expire_order_hold', array((int) $order_id));
    }
}

function solasun_rentals_reserve_order($order) {
    global $wpdb;

    if (! $order instanceof WC_Order || ! solasun_rentals_table_is_ready()) {
        throw new RuntimeException(__('The rental availability system is unavailable. Please try again later.', 'generatepress-child'));
    }

    $table_name = solasun_rentals_table_name();
    $order_id   = $order->get_id();
    $expires_at = time() + (solasun_rentals_hold_minutes() * MINUTE_IN_SECONDS);
    $inserted   = array();
    $has_rental = false;

    foreach ($order->get_items() as $item_id => $item) {
        $product_id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();

        if (! solasun_rentals_is_product($product_id)) {
            continue;
        }

        $has_rental = true;
        $weeks      = json_decode((string) $item->get_meta('_solasun_rental_weeks', true), true);

        if (! is_array($weeks) || ! solasun_rentals_validate_weeks($product_id, $weeks, $order_id)) {
            solasun_rentals_release_order_weeks($order_id);
            throw new RuntimeException(__('One or more selected rental weeks are no longer available. Please return to the cart and choose again.', 'generatepress-child'));
        }

        foreach ($weeks as $week) {
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$table_name}
                    WHERE product_id = %d AND week_start = %s
                        AND status = 'held' AND expires_at IS NOT NULL AND expires_at <= %d",
                    $product_id,
                    $week,
                    time()
                )
            );

            // The product/week unique key prevents simultaneous checkouts from claiming the same slot.
            $result = $wpdb->query(
                $wpdb->prepare(
                    "INSERT IGNORE INTO {$table_name}
                        (product_id, week_start, order_id, status, expires_at)
                    VALUES (%d, %s, %d, 'held', %d)",
                    $product_id,
                    $week,
                    $order_id,
                    $expires_at
                )
            );

            if (false === $result) {
                error_log('SolaSun could not reserve rental week: ' . $wpdb->last_error);
                solasun_rentals_release_order_weeks($order_id);
                throw new RuntimeException(__('We could not reserve your selected weeks. Please try again.', 'generatepress-child'));
            }

            if (0 === $result) {
                $owner_order_id = (int) $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT order_id FROM {$table_name} WHERE product_id = %d AND week_start = %s",
                        $product_id,
                        $week
                    )
                );

                if ($owner_order_id !== (int) $order_id) {
                    foreach ($inserted as $reservation) {
                        $wpdb->delete(
                            $table_name,
                            array(
                                'product_id' => $reservation['product_id'],
                                'week_start' => $reservation['week_start'],
                                'order_id'   => $order_id,
                            ),
                            array('%d', '%s', '%d')
                        );
                    }

                    throw new RuntimeException(__('Another customer just reserved one of those weeks. Please choose different dates.', 'generatepress-child'));
                }
            } else {
                $inserted[] = array(
                    'product_id' => $product_id,
                    'week_start' => $week,
                );
            }
        }
    }

    if ($has_rental) {
        solasun_rentals_schedule_hold_expiry($order_id, $expires_at);
    }
}

function solasun_rentals_hold_classic_checkout_order($order) {
    try {
        solasun_rentals_reserve_order($order);
    } catch (RuntimeException $error) {
        $order->update_status('cancelled');
        throw new Exception($error->getMessage());
    }
}
add_action('woocommerce_checkout_order_created', 'solasun_rentals_hold_classic_checkout_order');

function solasun_rentals_hold_store_api_order($order) {
    try {
        solasun_rentals_reserve_order($order);
    } catch (RuntimeException $error) {
        $order->update_status('cancelled');

        if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                'solasun_rental_weeks_unavailable',
                esc_html($error->getMessage()),
                409
            );
        }

        throw $error;
    }
}
add_action('woocommerce_store_api_checkout_order_processed', 'solasun_rentals_hold_store_api_order');

function solasun_rentals_confirm_paid_order($order_id) {
    global $wpdb;

    $order = wc_get_order($order_id);

    if (! $order || ! solasun_rentals_table_is_ready()) {
        return;
    }

    $table_name = solasun_rentals_table_name();
    $conflicts  = array();

    foreach ($order->get_items() as $item) {
        $product_id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
        $raw_weeks  = $item->get_meta('_solasun_rental_weeks', true);

        if ('' === $raw_weeks && ! solasun_rentals_is_product($product_id)) {
            continue;
        }

        $weeks = json_decode((string) $raw_weeks, true);

        if (! is_array($weeks) || empty($weeks)) {
            $conflicts[] = get_the_title($product_id);
            continue;
        }

        foreach ($weeks as $week) {
            $result = $wpdb->query(
                $wpdb->prepare(
                    "INSERT IGNORE INTO {$table_name}
                        (product_id, week_start, order_id, status, expires_at)
                    VALUES (%d, %s, %d, 'confirmed', NULL)",
                    $product_id,
                    $week,
                    $order_id
                )
            );

            if (false === $result) {
                error_log('SolaSun could not confirm rental week: ' . $wpdb->last_error);
                $conflicts[] = $week;
                continue;
            }

            $owner_order_id = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT order_id FROM {$table_name} WHERE product_id = %d AND week_start = %s",
                    $product_id,
                    $week
                )
            );

            if ($owner_order_id !== (int) $order_id) {
                $conflicts[] = $week;
                continue;
            }

            $updated = $wpdb->update(
                $table_name,
                array(
                    'status'     => 'confirmed',
                    'expires_at' => null,
                ),
                array(
                    'product_id' => $product_id,
                    'week_start' => $week,
                    'order_id'   => (int) $order_id,
                ),
                array('%s', '%d'),
                array('%d', '%s', '%d')
            );

            if (false === $updated) {
                error_log('SolaSun could not finalize rental week ' . $week . ': ' . $wpdb->last_error);
                $conflicts[] = $week;
            }
        }
    }

    if ($conflicts) {
        $order->add_order_note(
            sprintf(
                /* translators: %s: selected rental weeks */
                __('Payment was received, but the availability lock could not be confirmed for: %s. Contact the customer to resolve the booking or issue a refund.', 'generatepress-child'),
                implode(', ', array_unique($conflicts))
            )
        );
        $order->update_status('on-hold', __('Rental availability requires manual review after payment.', 'generatepress-child'));
    }
}

function solasun_rentals_update_reservations_on_order_status($order_id, $old_status, $new_status) {
    if (! solasun_rentals_table_is_ready()) {
        return;
    }

    if (in_array($new_status, array('processing', 'completed'), true)) {
        solasun_rentals_confirm_paid_order($order_id);
    } elseif (in_array($new_status, array('cancelled', 'refunded'), true)) {
        solasun_rentals_release_order_weeks($order_id);
    }
}
add_action('woocommerce_order_status_changed', 'solasun_rentals_update_reservations_on_order_status', 10, 3);

function solasun_rentals_expire_order_hold($order_id) {
    $order = wc_get_order($order_id);

    if (! $order || ! in_array($order->get_status(), array('pending', 'on-hold', 'failed'), true)) {
        return;
    }

    $order->update_status('cancelled', __('Rental reservation hold expired before payment.', 'generatepress-child'));
    solasun_rentals_release_order_weeks($order_id);
}
add_action('solasun_rentals_expire_order_hold', 'solasun_rentals_expire_order_hold');

function solasun_rentals_show_admin_availability($post) {
    if (! solasun_rentals_is_product($post->ID)) {
        return;
    }

    $blocked_weeks = solasun_rentals_blocked_weeks($post->ID);
    $booked_weeks  = array();

    if (solasun_rentals_table_is_ready()) {
        global $wpdb;
        $table_name = solasun_rentals_table_name();
        $booked_weeks = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT week_start, status
                FROM {$table_name}
                WHERE product_id = %d
                    AND week_start >= %s
                    AND (
                        status = 'confirmed'
                        OR (status = 'held' AND (expires_at IS NULL OR expires_at > %d))
                    )
                ORDER BY week_start ASC",
                $post->ID,
                current_time('Y-m-d'),
                time()
            )
        );
    }

    wp_nonce_field('solasun_rental_availability_save', 'solasun_rental_availability_nonce');
    ?>
    <p><?php esc_html_e('Booked weeks are reserved automatically during checkout. To close additional weeks, enter each Monday date below (YYYY-MM-DD), one per line.', 'generatepress-child'); ?></p>
    <label for="solasun-rental-blocked-weeks"><strong><?php esc_html_e('Unavailable weeks', 'generatepress-child'); ?></strong></label>
    <textarea id="solasun-rental-blocked-weeks" name="solasun_rental_blocked_weeks" rows="5" class="widefat"><?php echo esc_textarea(implode("\n", $blocked_weeks)); ?></textarea>
    <?php if ($booked_weeks) : ?>
        <p><strong><?php esc_html_e('Current reservations', 'generatepress-child'); ?></strong></p>
        <ul>
            <?php foreach ($booked_weeks as $booked_week) : ?>
                <li><?php echo esc_html($booked_week->week_start . ' - ' . $booked_week->status); ?></li>
            <?php endforeach; ?>
        </ul>
    <?php else : ?>
        <p><?php esc_html_e('No upcoming reservations.', 'generatepress-child'); ?></p>
    <?php endif; ?>
    <?php
}

function solasun_rentals_add_availability_meta_box() {
    add_meta_box(
        'solasun-rental-availability',
        __('Rental availability', 'generatepress-child'),
        'solasun_rentals_show_admin_availability',
        'product',
        'normal',
        'default'
    );
}
add_action('add_meta_boxes_product', 'solasun_rentals_add_availability_meta_box');

function solasun_rentals_save_availability_meta($post_id) {
    if (
        empty($_POST['solasun_rental_availability_nonce'])
        || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['solasun_rental_availability_nonce'])), 'solasun_rental_availability_save')
        || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
        || wp_is_post_revision($post_id)
        || ! current_user_can('edit_post', $post_id)
        || ! solasun_rentals_is_product($post_id)
    ) {
        return;
    }

    $raw_value = isset($_POST['solasun_rental_blocked_weeks']) && is_string($_POST['solasun_rental_blocked_weeks'])
        ? wp_unslash($_POST['solasun_rental_blocked_weeks'])
        : '';
    $raw_weeks = preg_split('/\r\n|\r|\n/', $raw_value);
    $weeks     = array();

    foreach ($raw_weeks as $week) {
        $week = sanitize_text_field($week);

        if ('' === $week) {
            continue;
        }

        if (! solasun_rentals_is_monday($week)) {
            set_transient(
                'solasun_rental_availability_error_' . get_current_user_id(),
                __('Unavailable week entries must be valid Monday dates in YYYY-MM-DD format.', 'generatepress-child'),
                MINUTE_IN_SECONDS
            );
            return;
        }

        $weeks[] = $week;
    }

    update_post_meta($post_id, '_solasun_rental_blocked_weeks', array_values(array_unique($weeks)));
}
add_action('save_post_product', 'solasun_rentals_save_availability_meta');

function solasun_rentals_admin_availability_notice() {
    $transient_key = 'solasun_rental_availability_error_' . get_current_user_id();
    $message       = get_transient($transient_key);

    if (! $message) {
        return;
    }

    delete_transient($transient_key);
    echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($message) . '</p></div>';
}
add_action('admin_notices', 'solasun_rentals_admin_availability_notice');
