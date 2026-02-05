<?php
/**
 * Plugin Name: Longitude and Latitude Assigner to Orders
 * Description: Assigns and manages longitude and latitude data for WooCommerce orders.
 * Version: 1.0.0
 * Author: You
 */

if (!defined('ABSPATH')) exit;

add_action('admin_menu', function () {
  add_submenu_page(
    'woocommerce',
    'Orders Shipping List',
    'Orders Shipping List',
    'manage_woocommerce',
    'wc-orders-shipping-list',
    'wc_orders_shipping_list_render_page'
  );
});

function wc_orders_shipping_list_render_page() {
  if (!current_user_can('manage_woocommerce')) {
    wp_die('You do not have permission to access this page.');
  }

  if (!class_exists('WooCommerce')) {
    echo '<div class="notice notice-error"><p>WooCommerce is not active.</p></div>';
    return;
  }

  // Fetch orders (latest 200). Increase if you want, but consider pagination for large stores.
  $orders = wc_get_orders([
    'status' => ['processing', 'completed'],
    'limit'  => 200,
    'orderby'=> 'date',
    'order'  => 'DESC',
    'return' => 'objects',
  ]);

  echo '<div class="wrap">';
  echo '<h1>Orders Shipping List (Processing + Completed)</h1>';

  echo '<table class="widefat fixed striped" style="max-width: 1200px;">';
  echo '<thead>
          <tr>
            <th>Order</th>
            <th>Client Name</th>
            <th>shipping_state</th>
            <th>shipping_city</th>
            <th>shipping_address</th>
          </tr>
        </thead>';
  echo '<tbody>';

  if (empty($orders)) {
    echo '<tr><td colspan="5">No orders found.</td></tr>';
  } else {
    foreach ($orders as $order) {
      /** @var WC_Order $order */
      $order_id = $order->get_id();

      // Client name: prefer shipping name, fallback to billing name, then customer ID/email
      $client_name = trim($order->get_formatted_shipping_full_name());
      if ($client_name === '') {
        $client_name = trim($order->get_formatted_billing_full_name());
      }
      if ($client_name === '') {
        $client_name = $order->get_billing_email() ?: 'Guest';
      }

      $state = $order->get_shipping_state();
      $city  = $order->get_shipping_city();

      $addr1 = $order->get_shipping_address_1();
      $addr2 = $order->get_shipping_address_2();
      $address = trim($addr1 . ($addr2 ? ', ' . $addr2 : ''));

      $order_link = admin_url('post.php?post=' . $order_id . '&action=edit');

      echo '<tr>';
      echo '<td><a href="' . esc_url($order_link) . '">#' . esc_html($order_id) . '</a></td>';
      echo '<td>' . esc_html($client_name) . '</td>';
      echo '<td>' . esc_html($state) . '</td>';
      echo '<td>' . esc_html($city) . '</td>';
      echo '<td>' . esc_html($address) . '</td>';
      echo '</tr>';
    }
  }

  echo '</tbody></table>';
  echo '<p style="margin-top:12px;color:#555;">Showing up to 200 most recent orders. Add pagination if you have many orders.</p>';
  echo '</div>';
}
