<?php
/**
 * Plugin Name: Longitude and Latitude Assigner to Orders
 * Description: Assigns and manages longitude and latitude data for WooCommerce orders.
 * Version: 1.6.5
 * Author: You
 */

if (!defined('ABSPATH')) exit;

/**
 * Constants
 */
const LLA_OPTION_KEY = 'lla_google_maps_api_key';
const LLA_NONCE_ACTION = 'lla_get_coords_nonce';
const LLA_PER_PAGE_DEFAULT = 200;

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
 * Helpers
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

/**
 * Regex approach for shipping_city:
 * Remove anything inside parentheses including the parentheses.
 * Example: "BOGOTA (C/MARCA)" => "BOGOTA"
 */
function lla_strip_parentheses_city($city) {
  $city = trim((string) $city);
  $city = preg_replace('/\s*\([^)]*\)\s*/u', ' ', $city);
  $city = preg_replace('/\s+/', ' ', $city);
  return trim($city);
}

/**
 * Some Colombian addresses include "#", e.g. "Cra 7 # 12-34".
 * If a "#" ever makes it into a URL unencoded, everything after it becomes a fragment
 * and the server never receives &key=..., causing Google to say "You must use an API key".
 *
 * We keep the meaning but remove the literal "#".
 */
function lla_prepare_address_for_google($address) {
  $address = trim((string) $address);

  // Replace literal # with a safer "No" token commonly used in LATAM addressing
  $address = str_replace('#', ' No ', $address);

  // Normalize whitespace
  $address = preg_replace('/\s+/', ' ', $address);
  return trim($address);
}

/**
 * Debug logger (safe: masks API key)
 * Logs the address pre/post normalization + safe endpoint.
 */
function lla_debug_log_geocode_request($address_original, $address_prepared, $endpoint, $params) {
  if (!(defined('WP_DEBUG') && WP_DEBUG)) return;

  // Never log the real key
  $safe_params = $params;
  if (isset($safe_params['key'])) {
    $k = (string) $safe_params['key'];
    $safe_params['key'] = $k ? (str_repeat('*', max(0, strlen($k) - 6)) . substr($k, -6)) : '';
  }

  // Build a “safe endpoint” without leaking key
  $safe_query = http_build_query($safe_params, '', '&', PHP_QUERY_RFC3986);
  $safe_endpoint = 'https://maps.googleapis.com/maps/api/geocode/json?' . $safe_query;

  // Useful signals for Colombia and the # fragment issue
  $has_hash_original = (strpos((string) $address_original, '#') !== false) ? 'yes' : 'no';
  $has_hash_prepared = (strpos((string) $address_prepared, '#') !== false) ? 'yes' : 'no';
  $has_hash_endpoint = (strpos((string) $endpoint, '#') !== false) ? 'yes' : 'no';

  error_log('[LLA] ---- Geocode Debug ----');
  error_log('[LLA] address_original=' . $address_original);
  error_log('[LLA] address_prepared=' . $address_prepared);
  error_log('[LLA] has_hash original/prepared/endpoint=' . $has_hash_original . '/' . $has_hash_prepared . '/' . $has_hash_endpoint);

  // Show encoding transformations
  error_log('[LLA] rawurlencode(prepared)=' . rawurlencode($address_prepared));
  error_log('[LLA] endpoint_safe=' . $safe_endpoint);

  // Optional: lengths help spot truncation
  error_log('[LLA] len original/prepared=' . strlen((string) $address_original) . '/' . strlen((string) $address_prepared));
  error_log('[LLA] -----------------------');
}

/**
 * Build best address for geocoding.
 * Prefer shipping, fallback to billing if shipping incomplete.
 * For Colombia, normalize city by stripping "(...)" part.
 */
function lla_get_best_order_address_for_geocoding(WC_Order $order) {
  $ship_addr1   = trim((string) $order->get_shipping_address_1());
  $ship_city    = trim((string) $order->get_shipping_city());
  $ship_country = trim((string) $order->get_shipping_country());

  $use_billing = ($ship_addr1 === '' || $ship_city === '' || $ship_country === '');

  if ($use_billing) {
    $addr1    = $order->get_billing_address_1();
    $addr2    = $order->get_billing_address_2();
    $city_raw = $order->get_billing_city();
    $state    = $order->get_billing_state();
    $postcode = $order->get_billing_postcode();
    $country  = $order->get_billing_country();
  } else {
    $addr1    = $order->get_shipping_address_1();
    $addr2    = $order->get_shipping_address_2();
    $city_raw = $order->get_shipping_city();
    $state    = $order->get_shipping_state();
    $postcode = $order->get_shipping_postcode();
    $country  = $order->get_shipping_country();
  }

  $address_line = trim($addr1 . ($addr2 ? ', ' . $addr2 : ''));

  $city = trim((string) $city_raw);
  if ($country === 'CO') {
    $city = lla_strip_parentheses_city($city);

    // Optional: make it nicer for Google (title case)
    if (function_exists('mb_strtolower') && function_exists('mb_convert_case')) {
      $city = mb_convert_case(mb_strtolower($city, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    } else {
      $city = ucwords(strtolower($city));
    }
  }

  $state_name = lla_get_state_name($country, $state);

  $parts = array_filter([
    $address_line,
    $city,
    $state_name ?: null,
    $postcode ?: null,
    ($country === 'CO' ? 'Colombia' : $country),
  ]);

  $full = implode(', ', $parts);

  // Prepare for Google and normalize
  $address_line_norm = lla_normalize_colombia_address($address_line);
  $full_norm = lla_normalize_colombia_address($full);

  $full_norm = lla_prepare_address_for_google($full_norm);

  return [
    'address_line' => $address_line_norm,
    'full_address' => $full_norm,
    'country'      => $country,
  ];
}

/**
 * Shared Google geocode function (GET)
 * Returns decoded JSON array on success, WP_Error on error.
 *
 * Key fixes:
 * - Build query using RFC3986 encoding to guarantee special chars (including "#") are encoded
 * - Prepare address by replacing literal "#" with "No" to avoid fragment edge cases
 * - Add cache buster to avoid any intermediary caching bad responses
 */
function lla_google_geocode_address($address, $api_key) {
  $api_key = trim((string) $api_key);
  $address = trim((string) $address);

  if ($api_key === '' || $address === '') {
    return new WP_Error('lla_missing_params', 'Missing API key or address.');
  }

  // Keep a copy of what came in for debugging
  $address_original = $address;

  $address = lla_prepare_address_for_google($address);
  $address_prepared = $address;

  $params = [
    'address'    => $address_prepared,
    'key'        => $api_key,

    // Colombia refinements
    'components' => 'country:CO',
    'region'     => 'co',
    'language'   => 'es',

    // Cache buster
    'lla_cb'     => wp_generate_uuid4(),
  ];

  // RFC3986 encoding (rawurlencode style), safest for reserved characters
  $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
  $endpoint = 'https://maps.googleapis.com/maps/api/geocode/json?' . $query;

  // DEBUG: log address + safe endpoint (no key leakage)
  lla_debug_log_geocode_request($address_original, $address_prepared, $endpoint, $params);

  $args = [
    'timeout' => 20,
    'headers' => [
      'Cache-Control' => 'no-cache, no-store, must-revalidate',
      'Pragma'        => 'no-cache',
      'Expires'       => '0',
      'Accept'        => 'application/json',
      'User-Agent'    => 'WordPress-LLA',
    ],
  ];

  $response = wp_remote_get($endpoint, $args);

  if (is_wp_error($response)) {
    return $response;
  }

  $code = wp_remote_retrieve_response_code($response);
  $raw  = wp_remote_retrieve_body($response);

  $json = json_decode($raw, true);
  if (!is_array($json)) {
    return new WP_Error('lla_http_error', 'Google HTTP error: ' . $code);
  }

  $status = isset($json['status']) ? (string) $json['status'] : '';
  $err    = isset($json['error_message']) ? (string) $json['error_message'] : '';

  if ($code < 200 || $code >= 300) {
    $msg = 'Google HTTP error: ' . $code;
    if ($status !== '') $msg .= ' | ' . $status;
    if ($err !== '') $msg .= ' | ' . $err;
    return new WP_Error('lla_http_error', $msg);
  }

  if ($status === '') {
    return new WP_Error('lla_bad_json', 'Invalid JSON response from Google.');
  }

  return $json;
}

/**
 * Settings page (store Google API key) + Test API key
 */
function lla_render_settings_page() {
  if (!current_user_can('manage_woocommerce')) {
    wp_die('You do not have permission to access this page.');
  }

  // Save key
  if (isset($_POST['lla_save_key'])) {
    check_admin_referer('lla_save_key_action', 'lla_save_key_nonce');

    $key = isset($_POST['lla_google_api_key']) ? sanitize_text_field(wp_unslash($_POST['lla_google_api_key'])) : '';
    $key = trim($key);
    update_option(LLA_OPTION_KEY, $key);

    echo '<div class="notice notice-success"><p>API key saved.</p></div>';
  }

  // Test key
  if (isset($_POST['lla_test_key'])) {
    check_admin_referer('lla_save_key_action', 'lla_save_key_nonce');

    $key = trim((string) get_option(LLA_OPTION_KEY, ''));
    if ($key === '') {
      echo '<div class="notice notice-error"><p>No API key saved.</p></div>';
    } else {
      $json = lla_google_geocode_address('Bogotá, Colombia', $key);

      if (is_wp_error($json)) {
        echo '<div class="notice notice-error"><p>Test failed: ' . esc_html($json->get_error_message()) . '</p></div>';
      } else {
        $status = $json['status'] ?? 'NO_STATUS';
        $err    = $json['error_message'] ?? '';

        if ($status === 'OK') {
          $formatted = $json['results'][0]['formatted_address'] ?? '';
          echo '<div class="notice notice-success"><p><strong>Test OK</strong>. ' . ($formatted ? 'Result: ' . esc_html($formatted) : '') . '</p></div>';
        } else {
          echo '<div class="notice notice-error"><p><strong>Test failed</strong>: ' . esc_html($status . ($err ? ' | ' . $err : '')) . '</p></div>';
        }
      }
    }
  }

  $saved  = trim((string) get_option(LLA_OPTION_KEY, ''));
  $masked = $saved ? str_repeat('*', max(0, strlen($saved) - 6)) . substr($saved, -6) : '';

  echo '<div class="wrap">';
  echo '<h1>Lat/Lng Settings</h1>';
  echo '<p>Enter your Google Maps Geocoding API key. It will be used to geocode order shipping addresses.</p>';
  echo '<p><strong>Important</strong>: This plugin calls Google from the server (PHP). If your key uses application restrictions, use <strong>IP address restrictions</strong> (not HTTP referrers) or set it to <strong>None</strong> while testing.</p>';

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
  echo '<p class="description">Make sure the Geocoding API is enabled for this key in Google Cloud and billing is active.</p>';
  echo '</td>';
  echo '</tr>';
  echo '</table>';

  echo '<p>
          <button type="submit" name="lla_save_key" class="button button-primary">Save</button>
          <button type="submit" name="lla_test_key" class="button">Test API Key</button>
        </p>';

  echo '</form>';
  echo '</div>';
}

/**
 * Orders list page (with pagination + per-page selector + city filter)
 * Sorted by created_at (date_created) DESC (most recent first)
 */
function wc_orders_shipping_list_render_page() {
  if (!current_user_can('manage_woocommerce')) {
    wp_die('You do not have permission to access this page.');
  }

  if (!class_exists('WooCommerce')) {
    echo '<div class="notice notice-error"><p>WooCommerce is not active.</p></div>';
    return;
  }

  $api_key = trim((string) get_option(LLA_OPTION_KEY, ''));
  if ($api_key === '') {
    echo '<div class="notice notice-warning"><p>No Google API key configured. Go to WooCommerce → Lat/Lng Settings.</p></div>';
  }

  // Pagination (WC uses "page" internally, not "paged")
  $paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;

  // Per-page selector
  $allowed_per_page = [10,20, 50, 100, 200];
  $per_page = isset($_GET['per_page']) ? absint($_GET['per_page']) : LLA_PER_PAGE_DEFAULT;
  if (!in_array($per_page, $allowed_per_page, true)) {
    $per_page = LLA_PER_PAGE_DEFAULT;
  }

  // City filter (allowed list)
  $allowed_cities = [
    'BOGOTA (C/MARCA)',
    'MEDELLIN (ANT)',
    'CALI (VALLE)',
    'BARRANQUILLA (ATL)',
    'BUCARAMANGA (STDER)',
    'BELLO (ANT)',
    'PASTO (NAR)',
    'PEREIRA (RS)',
    'VILLAVICENCIO (META)',
    'CARTAGENA (BOL)',
  ];

  $city_filter = '';
  if (isset($_GET['city_filter'])) {
    $city_filter = sanitize_text_field(wp_unslash($_GET['city_filter']));
    if (!in_array($city_filter, $allowed_cities, true)) {
      $city_filter = '';
    }
  }

  // Build query args
  $query_args = [
    'status'   => ['processing', 'completed'],
    'limit'    => $per_page,
    'page'     => $paged,

    // Most recent first by created timestamp
    'orderby'  => 'date_created',
    'order'    => 'DESC',

    'paginate' => true,
    'return'   => 'objects',
  ];

  // Apply city filter via meta_query (shipping OR billing city)
  if ($city_filter !== '') {
    $query_args['meta_query'] = [
      'relation' => 'OR',
      [
        'key'     => '_shipping_city',
        'value'   => $city_filter,
        'compare' => '=',
      ],
      [
        'key'     => '_billing_city',
        'value'   => $city_filter,
        'compare' => '=',
      ],
    ];
  }

  $order_query = new WC_Order_Query($query_args);
  $results = $order_query->get_orders();

  // Support both array and object result shapes
  if (is_array($results)) {
    $orders       = $results['orders'] ?? [];
    $total_orders = isset($results['total']) ? (int) $results['total'] : 0;
    $max_pages    = isset($results['max_num_pages']) ? (int) $results['max_num_pages'] : 1;
  } else {
    $orders       = isset($results->orders) ? (array) $results->orders : [];
    $total_orders = isset($results->total) ? (int) $results->total : 0;
    $max_pages    = isset($results->max_num_pages) ? (int) $results->max_num_pages : 1;
  }

  $nonce = wp_create_nonce(LLA_NONCE_ACTION);

  // Base URL for this admin page
  $page_slug = 'wc-orders-shipping-list';
  $base_url  = add_query_arg(['page' => $page_slug], admin_url('admin.php'));

  // Pagination links (preserve per_page + city_filter)
  $pagination_args = [
    'paged'    => '%#%',
    'per_page' => $per_page,
  ];
  if ($city_filter !== '') {
    $pagination_args['city_filter'] = $city_filter;
  }

  $pagination_html = paginate_links([
    'base'      => add_query_arg($pagination_args, $base_url),
    'format'    => '',
    'current'   => $paged,
    'total'     => max(1, $max_pages),
    'prev_text' => '« Previous',
    'next_text' => 'Next »',
    'type'      => 'plain',
  ]);

  // Range text
  $from = $total_orders ? (($paged - 1) * $per_page + 1) : 0;
  $to   = min($total_orders, $paged * $per_page);

  echo '<div class="wrap">';
  echo '<h1>Orders Shipping List (Processing + Completed)</h1>';

  echo '<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin:10px 0 14px 0;flex-wrap:wrap;">';

  // Left: pagination
  echo '<div>';
  if ($pagination_html) {
    echo '<div class="tablenav"><div class="tablenav-pages" style="margin:0;">' . $pagination_html . '</div></div>';
  }
  echo '</div>';

  // Right: filters + count
  echo '<div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;">';

  // Filters form (city + per_page)
  echo '<form method="get" style="margin:0;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">';
  echo '<input type="hidden" name="page" value="' . esc_attr($page_slug) . '" />';
  echo '<input type="hidden" name="paged" value="1" />';

  // City dropdown
  echo '<label for="lla-city-filter" style="font-weight:600;">City</label>';
  echo '<select id="lla-city-filter" name="city_filter" onchange="this.form.submit()">';
  echo '<option value="">All</option>';
  foreach ($allowed_cities as $c) {
    echo '<option value="' . esc_attr($c) . '" ' . selected($city_filter, $c, false) . '>' . esc_html($c) . '</option>';
  }
  echo '</select>';

  // Per-page dropdown
  echo '<label for="lla-per-page" style="font-weight:600;">Per page</label>';
  echo '<select id="lla-per-page" name="per_page" onchange="this.form.submit()">';
  foreach ($allowed_per_page as $opt) {
    echo '<option value="' . esc_attr($opt) . '" ' . selected($per_page, $opt, false) . '>' . esc_html($opt) . '</option>';
  }
  echo '</select>';

  echo '</form>';

  echo '<div style="color:#555;">';
  echo 'Showing <strong>' . esc_html($from) . '</strong> to <strong>' . esc_html($to) . '</strong> of <strong>' . esc_html($total_orders) . '</strong> orders';
  echo '</div>';

  echo '</div>'; // right group
  echo '</div>'; // header row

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

      $state = $order->get_shipping_state();
      $city  = $order->get_shipping_city();

      $addr_data = lla_get_best_order_address_for_geocoding($order);
      $address_line = $addr_data['address_line'];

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

      $disabled = ($api_key === '') ? 'disabled' : '';

      echo '<td>';
      echo '<button
              type="button"
              class="button lla-get-coords"
              data-order-id="' . esc_attr($order_id) . '"
              data-nonce="' . esc_attr($nonce) . '"
              ' . $disabled . '
            >Get lat/long</button>
            <span class="lla-status" style="margin-left:8px;"></span>';
      echo '</td>';

      echo '</tr>';
    }
  }

  echo '</tbody></table>';
  echo '<p style="margin-top:12px;color:#555;">Per page: ' . esc_html($per_page) . '. Page ' . esc_html($paged) . ' of ' . esc_html(max(1, $max_pages)) . '.</p>';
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

        var row = document.getElementById('lla-row-' + orderId);
        if (!row) return;

        setStatus(row, '');
        setButtonLoading(btn, true);

        var form = new URLSearchParams();
        form.append('action', 'lla_get_coords');
        form.append('order_id', orderId);
        form.append('nonce', nonce);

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

  if (!$order_id || !$nonce) {
    wp_send_json_error(['message' => 'Missing parameters'], 400);
  }

  if (!wp_verify_nonce($nonce, LLA_NONCE_ACTION)) {
    wp_send_json_error(['message' => 'Invalid nonce'], 400);
  }

  $api_key = trim((string) get_option(LLA_OPTION_KEY, ''));
  if ($api_key === '') {
    wp_send_json_error(['message' => 'Google API key not configured. Go to WooCommerce → Lat/Lng Settings and click "Test API Key".'], 400);
  }

  $order = wc_get_order($order_id);
  if (!$order) {
    wp_send_json_error(['message' => 'Order not found'], 404);
  }

  $existing_lat = get_post_meta($order_id, 'order_lat', true);
  $existing_lng = get_post_meta($order_id, 'order_lng', true);
  if ($existing_lat !== '' && $existing_lng !== '') {
    wp_send_json_success(['lat' => (string) $existing_lat, 'lng' => (string) $existing_lng]);
  }

  $addr_data = lla_get_best_order_address_for_geocoding($order);
  $address = $addr_data['full_address'];

  if ($address === '') {
    wp_send_json_error(['message' => 'Order address is empty'], 400);
  }

  if (defined('WP_DEBUG') && WP_DEBUG) {
    error_log('[LLA] Order ' . $order_id . ' full_address=' . $address);
  }

  $json = lla_google_geocode_address($address, $api_key);

  if (is_wp_error($json)) {
    wp_send_json_error(['message' => $json->get_error_message()], 500);
  }

  if (defined('WP_DEBUG') && WP_DEBUG) {
    $status = $json['status'] ?? 'NO_STATUS';
    $err = $json['error_message'] ?? '';
    error_log('[LLA] Geocode response order=' . $order_id . ' status=' . $status . ' err=' . $err);
  }

  if (($json['status'] ?? '') !== 'OK' || empty($json['results'][0]['geometry']['location'])) {
    $google_msg = !empty($json['error_message']) ? $json['error_message'] : ($json['status'] ?? 'UNKNOWN');
    update_post_meta($order_id, 'order_geocode_status', sanitize_text_field($json['status'] ?? ''));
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

  update_post_meta($order_id, 'order_geocode_status', sanitize_text_field($json['status']));
  if (!empty($json['results'][0]['formatted_address'])) {
    update_post_meta($order_id, 'order_geocode_formatted_address', sanitize_text_field($json['results'][0]['formatted_address']));
  }
  if (!empty($json['results'][0]['place_id'])) {
    update_post_meta($order_id, 'order_geocode_place_id', sanitize_text_field($json['results'][0]['place_id']));
  }

  wp_send_json_success(['lat' => $lat, 'lng' => $lng]);
});
