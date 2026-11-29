<?php
/**
 * Plugin Name:       TLDers License Manager
 * Plugin URI:        https://tlders.com/
 * Description:       Sell your own plugins and themes: license keys, site activation limits, expiry, and automatic updates delivered to your customers' dashboards. Optional WooCommerce integration.
 * Version:           0.2.0
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Requires Plugins:  tlders-core
 * Author:            TLDers
 * License:           GPL-2.0-or-later
 * Text Domain:       tlders-license-manager
 */

defined( 'ABSPATH' ) || exit;

define( 'TLDERS_LM_VERSION', '0.2.0' );

add_action(
	'tlders_core_loaded',
	static function (): void {
		if ( version_compare( TLDERS_CORE_VERSION, '0.3.0', '<' ) ) {
			add_action( 'admin_notices', static fn() => print '<div class="notice notice-error"><p>' . esc_html__( 'TLDers License Manager needs TLDers Core 0.3.0 or newer. Please update TLDers Core.', 'tlders-license-manager' ) . '</p></div>' );
			return;
		}
		require_once __DIR__ . '/src/Store.php';
		require_once __DIR__ . '/src/Api.php';
		require_once __DIR__ . '/src/WooCommerce.php';
		require_once __DIR__ . '/src/Module.php';
		( new TLDers\Licenses\Module( __FILE__ ) )->boot();
	}
);

register_activation_hook(
	__FILE__,
	static function (): void {
		require_once __DIR__ . '/src/Store.php';
		TLDers\Licenses\Store::install();
	}
);

add_action(
	'admin_notices',
	static function (): void {
		if ( ! did_action( 'tlders_core_loaded' ) && current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'TLDers License Manager requires the TLDers Core plugin.', 'tlders-license-manager' ) . '</p></div>';
		}
	}
);
