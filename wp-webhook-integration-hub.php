<?php
/**
 * Plugin Name: Webhook Integration Hub
 * Description: Signed WordPress and WooCommerce webhooks with retries and operational controls.
 * Version: 1.0.0
 * Requires at least: 6.6
 * Requires PHP: 8.2
 * License: GPL-2.0-or-later
 * Text Domain: wp-webhook-integration-hub
 *
 * @package WebhookHub
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/autoload.php';

register_activation_hook( __FILE__, array( WebhookHub\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( WebhookHub\Plugin::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( WebhookHub\Plugin::class, 'boot' ) );
