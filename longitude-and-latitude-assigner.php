<?php
/**
 * Plugin Name: Longitude and Latitude Assigner to Orders
 * Description: Assigns and manages longitude and latitude data for WooCommerce orders.
 * Version: 1.3.0
 * Author: You
 */

if (!defined('ABSPATH')) exit;

/**
 * Constants
 */
const LLA_OPTION_KEY = 'lla_google_maps_api_key';
const LLA_NONCE_ACTION = 'lla_get_coords_nonce';

/**
 * Admin menus
 */
add_action('admin_menu', function () {
  add_submenu_page(
    'woocommerce',
    'Orders Shipping List',
    'Orders Shipping List',
    'manage_woocommerce',
    'wc-orders-shipping-list',
    'wc_orders_shipping_list_render_page'
  );

  add_submenu_page(
    'woocommerce',
    'Lat/Lng Settings',
    'Lat/Lng Settings',
    'manage_woocommerce',
    'lla-latlng-settings',
    'lla_render_settings_page'
  );
});

/**
 * Helpers: Colombia-friendly address building
 */
function lla_get_state_name($country, $state_code) {
  if (!$country || !$state_code || !function_exists('WC')) return $state_code;
  $states = WC()->countries->get_states($country);
  return isset($states[$state_code]) ? $states[$state_code] : $state_code;
}

function lla_normalize_colombia_address($address) {
  $address = trim((string) $address);
  $address = preg_replace('/\s+/', ' ', $address);
  $address = str_replace([';', '|'], ',', $address);
  return $address;
}

function lla_get_best_order_address_for_geocoding(WC_Order $order) {
  // Prefer shipping, fallback to billing if shipping is incomplete
  $ship_addr1   = trim((string) $order->get_shipping_address_1());
  $ship_city    = trim((string) $order->get_shipping_city());
  $ship_country = trim((string) $order->get_shipping_country());

  $use_billing = ($ship_addr1 === '' || $ship_city === '' || $ship_country === '');

  if ($use_billing) {
    $addr1    = $order->get_billing_address_1();
    $addr2    = $order->get_billing_address_2();
    $city     = $order->get_billing_city();
    $state    = $order->get_billing_state();
    $postcode = $order->get_billing_postcode();
    $country  = $order->get_billing_country();
  } else {
    $addr1    = $order->get_shipping_address_1();
    $addr2    = $order->get_shipping_address_2();
    $city     = $order->get_shipping_city();
    $state    = $order->get_shipping_state();
    $postcode = $order->get_shipping_postcode();
    $country  = $order->get_shipping_country();
  }

  $state_name = lla_get_state_name($country, $state);

  $address_line = trim($addr1 . ($addr2 ? ', ' . $addr2 : ''));

  // For Colombia, including "Colombia" helps more than "CO"
  $parts = array_filter([
    $address_line,
    $city,
    $state_name,
    $postcode ?: null,
    ($country === 'CO' ? 'Colombia' : $country),
  ]);

  $full = implode(', ', $parts);

  return [
    'address_line' => lla_normalize_colombia_address($address_line),
    'full_address' => lla_normalize_colombia_address($full),
    'country'      => $country,
  ];
}

/**
 * Settings page (store Google API key)
 */
function lla_render_settings_page() {
  if (!current_user_can('manage_woocommerce')) {
    wp_die('You do not have permission to access this page.');
  }

  if (isset($_POST['lla_save_key'])) {
    check_admin_referer('lla_save_key_action', 'lla_save_key_nonce');

    $key = isset($_POST['lla_google_api_key']) ? sanitize_text_field(wp_unslash($_POST['lla_google_api_key'])) : '';
    update_option(LLA_OPTION_KEY, $key);

    echo '<div class="notice notice-success"><p>API key saved.</p></div>';
  }

  $saved = get_option(LLA_OPTION_KEY, '');
  $masked = $saved ? str_repeat('*', max(0, strlen($saved) - 6)) . substr($saved, -6) : '';

  echo '<div class="wrap">';
  echo '<h1>Lat/Lng Settings</h1>';
  echo '<p>Enter your Google Maps Geocoding API key. It will be used to geocode order shipping addresses.</p>';

  echo '<form method="post">';
  wp_nonce_field('lla_save_key_action', 'lla_save_key_nonce');

  echo '<table class="form-table" role="presentation">';
  echo '<tr>';
  echo '<th scope="row"><label for="lla_google_api_key">Google API Key</label></th>';
  echo '<td>';
  echo '<input type="password" id="lla_google_api_key" name="lla_google_api_key" value="' . esc_attr($saved) . '" class="regular-text" autocomplete="off" />';
  if ($saved) {
    echo '<p class="description">Currently saved: <code>' . esc_html($masked) . '</code></p>';
  } else {
    echo '<p class="description">No key saved yet.</p>';
  }
  echo '<p class="description">Make sure the Geocoding API is enabled for this key in Google Cloud.</p>';
  echo '</td>';
  echo '</tr>';
  echo '</table>';

  echo '<p><button type="submit" name="lla_save_key" class="button button-primary">Save</button></p>';
  echo '</form>';
  echo '</div>';
}

/**
 * Orders list page
 */
function wc_orders_shipping_list_render_page() {
  if (!current_user_can('manage_woocommerce')) {
    wp_die('You do not have permission to access this page.');
  }

  if (!class_exists('WooCommerce')) {
    echo '<div class="notice notice-error"><p>WooCommerce is not active.</p></div>';
    return;
  }

  $api_key = get_option(LLA_OPTION_KEY, '');
  if (!$api_key) {
    echo '<div class="notice notice-warning"><p>No Google API key configured. Go to WooCommerce → Lat/Lng Settings.</p></div>';
  }

  $orders = wc_get_orders([
    'status'  => ['processing', 'completed'],
    'limit'   => 200,
    'orderby' => 'date',
    'order'   => 'DESC',
    'return'  => 'objects',
  ]);

  $nonce = wp_create_nonce(LLA_NONCE_ACTION);

  echo '<div class="wrap">';
  echo '<h1>Orders Shipping List (Processing + Completed)</h1>';

  echo '<table class="widefat fixed striped" style="max-width: 1500px;">';
  echo '<thead>
          <tr>
            <th>Order</th>
            <th>Client Name</th>
            <th>shipping_state</th>
            <th>shipping_city</th>
            <th>shipping_address</th>
            <th>order_lat</th>
            <th>order_lng</th>
            <th>Action</th>
          </tr>
        </thead>';
  echo '<tbody>';

  if (empty($orders)) {
    echo '<tr><td colspan="8">No orders found.</td></tr>';
  } else {
    foreach ($orders as $order) {
      /** @var WC_Order $order */
      $order_id = $order->get_id();

      $client_name = trim($order->get_formatted_shipping_full_name());
      if ($client_name === '') {
        $client_name = trim($order->get_formatted_billing_full_name());
      }
      if ($client_name === '') {
        $client_name = $order->get_billing_email() ?: 'Guest';
      }

      // Show shipping state/city as requested, but geocoding can fallback to billing when needed
      $state = $order->get_shipping_state();
      $city  = $order->get_shipping_city();

      // Colombia-friendly address for geocoding
      $addr_data = lla_get_best_order_address_for_geocoding($order);
      $address_line = $addr_data['address_line'];
      $full_address = $addr_data['full_address'];

      $lat = get_post_meta($order_id, 'order_lat', true);
      $lng = get_post_meta($order_id, 'order_lng', true);

      $order_link = admin_url('post.php?post=' . $order_id . '&action=edit');

      echo '<tr id="lla-row-' . esc_attr($order_id) . '">';
      echo '<td><a href="' . esc_url($order_link) . '">#' . esc_html($order_id) . '</a></td>';
      echo '<td>' . esc_html($client_name) . '</td>';
      echo '<td>' . esc_html($state) . '</td>';
      echo '<td>' . esc_html($city) . '</td>';
      echo '<td>' . esc_html($address_line) . '</td>';

      echo '<td class="lla-lat">' . esc_html($lat !== '' ? $lat : '-') . '</td>';
      echo '<td class="lla-lng">' . esc_html($lng !== '' ? $lng : '-') . '</td>';

      $disabled = $api_key ? '' : 'disabled';

      echo '<td>';
      echo '<button
              type="button"
              class="button lla-get-coords"
              data-order-id="' . esc_attr($order_id) . '"
              data-nonce="' . esc_attr($nonce) . '"
              data-address="' . esc_attr($full_address) . '"
              ' . $disabled . '
            >Get lat/long</button>
            <span class="lla-status" style="margin-left:8px;"></span>';
      echo '</td>';

      echo '</tr>';
    }
  }

  echo '</tbody></table>';
  echo '<p style="margin-top:12px;color:#555;">Showing up to 200 most recent orders. Add pagination if you have many orders.</p>';
  echo '</div>';

  ?>
  <script>
    (function () {
      function setStatus(row, msg) {
        var el = row.querySelector('.lla-status');
        if (el) el.textContent = msg || '';
      }

      function setButtonLoading(btn, isLoading) {
        btn.disabled = !!isLoading;
        btn.textContent = isLoading ? 'Fetching...' : 'Get lat/long';
      }

      document.addEventListener('click', function (e) {
        var btn = e.target.closest('.lla-get-coords');
        if (!btn) return;

        if (btn.disabled) return;

        var orderId = btn.getAttribute('data-order-id');
        var nonce = btn.getAttribute('data-nonce');
        var address = btn.getAttribute('data-address');

        var row = document.getElementById('lla-row-' + orderId);
        if (!row) return;

        setStatus(row, '');
        setButtonLoading(btn, true);

        var form = new URLSearchParams();
        form.append('action', 'lla_get_coords');
        form.append('order_id', orderId);
        form.append('nonce', nonce);
        form.append('address', address);

        fetch(ajaxurl, {
          method: 'POST',
          headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
          body: form.toString()
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data || !data.success) {
            var msg = (data && data.data && data.data.message) ? data.data.message : 'Failed.';
            setStatus(row, msg);
            return;
          }

          row.querySelector('.lla-lat').textContent = data.data.lat;
          row.querySelector('.lla-lng').textContent = data.data.lng;
          setStatus(row, 'Saved.');
        })
        .catch(function () {
          setStatus(row, 'Request error.');
        })
        .finally(function () {
          setButtonLoading(btn, false);
        });
      });
    })();
  </script>
  <?php
}

/**
 * AJAX handler: geocode with Google and save order_lat/order_lng
 */
add_action('wp_ajax_lla_get_coords', function () {
  if (!current_user_can('manage_woocommerce')) {
    wp_send_json_error(['message' => 'Unauthorized'], 403);
  }

  $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
  $nonce    = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
  $address  = isset($_POST['address']) ? sanitize_text_field(wp_unslash($_POST['address'])) : '';

  if (!$order_id || !$nonce || !$address) {
    wp_send_json_error(['message' => 'Missing parameters'], 400);
  }

  if (!wp_verify_nonce($nonce, LLA_NONCE_ACTION)) {
    wp_send_json_error(['message' => 'Invalid nonce'], 400);
  }

  $api_key = get_option(LLA_OPTION_KEY, '');
  if (!$api_key) {
    wp_send_json_error(['message' => 'Google API key not configured. Go to WooCommerce → Lat/Lng Settings.'], 400);
  }

  // Optional: if already saved, return existing
  $existing_lat = get_post_meta($order_id, 'order_lat', true);
  $existing_lng = get_post_meta($order_id, 'order_lng', true);
  if ($existing_lat !== '' && $existing_lng !== '') {
    wp_send_json_success(['lat' => (string)$existing_lat, 'lng' => (string)$existing_lng]);
  }

  $endpoint = add_query_arg([
    'address'    => $address,
    'key'        => $api_key,

    // Colombia refinements
    'components' => 'country:CO',
    'region'     => 'co',
    'language'   => 'es',
  ], 'https://maps.googleapis.com/maps/api/geocode/json');

  $response = wp_remote_get($endpoint, [
    'timeout' => 15,
  ]);

  if (is_wp_error($response)) {
    wp_send_json_error(['message' => $response->get_error_message()], 500);
  }

  $code = wp_remote_retrieve_response_code($response);
  $body = wp_remote_retrieve_body($response);

  if ($code < 200 || $code >= 300) {
    wp_send_json_error(['message' => 'Geocoding request failed'], 500);
  }

  $json = json_decode($body, true);
  if (!is_array($json) || empty($json['status'])) {
    wp_send_json_error(['message' => 'Invalid geocoding response'], 500);
  }

  if ($json['status'] !== 'OK' || empty($json['results'][0]['geometry']['location'])) {
    $google_msg = !empty($json['error_message']) ? $json['error_message'] : $json['status'];
    update_post_meta($order_id, 'order_geocode_status', sanitize_text_field($json['status']));
    wp_send_json_error(['message' => 'Google geocoding failed: ' . $google_msg], 400);
  }

  $loc = $json['results'][0]['geometry']['location'];
  $lat = isset($loc['lat']) ? (string) $loc['lat'] : '';
  $lng = isset($loc['lng']) ? (string) $loc['lng'] : '';

  if ($lat === '' || $lng === '') {
    wp_send_json_error(['message' => 'No coordinates returned'], 500);
  }

  update_post_meta($order_id, 'order_lat', $lat);
  update_post_meta($order_id, 'order_lng', $lng);

  // Optional metadata for auditing and debugging
  update_post_meta($order_id, 'order_geocode_status', sanitize_text_field($json['status']));
  if (!empty($json['results'][0]['formatted_address'])) {
    update_post_meta($order_id, 'order_geocode_formatted_address', sanitize_text_field($json['results'][0]['formatted_address']));
  }
  if (!empty($json['results'][0]['place_id'])) {
    update_post_meta($order_id, 'order_geocode_place_id', sanitize_text_field($json['results'][0]['place_id']));
  }

  wp_send_json_success(['lat' => $lat, 'lng' => $lng]);
});
