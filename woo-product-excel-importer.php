<?php
/*
 * Plugin Name: Product Import Export with Excel & CSV for WooCommerce
 * Plugin URI: https://wordpress.org/plugins/woo-product-excel-importer/
 * Description: Import, update and export WooCommerce products and categories with Excel or CSV files: match columns, check the file before anything is saved, run large files in the background.
 * Version: 12.2.0
 * Author: WPFactory
 * Author URI: https://wpfactory.com
 * Text Domain: woo-product-excel-importer
 * Domain Path: /langs
 * Requires at least: 5.9
 * Requires PHP: 8.1
 * WC requires at least: 8.0
 * WC tested up to: 11.3
 * Requires Plugins: woocommerce
 * License: GPLv2 or later
 * License URI: http://www.gnu.org/licenses/gpl-2.0.html
 * Created On: 10-05-2016
 * Updated On: 10-12-2026
 */

defined( 'ABSPATH' ) || exit;

defined( 'WPFACTORY_WC_PEIE_VERSION' ) || define( 'WPFACTORY_WC_PEIE_VERSION', '12.2.0' );

defined( 'WPFACTORY_WC_PEIE_FILE' ) || define( 'WPFACTORY_WC_PEIE_FILE', __FILE__ );

require_once plugin_dir_path( __FILE__ ) . 'includes/class-wpfactory-wc-peie.php';

if ( ! function_exists( 'wpfactory_wc_peie' ) ) {
	/**
	 * Returns the main instance of WPFactory_WC_PEIE to prevent the need to use globals.
	 *
	 * @version 7.0.0
	 * @since   7.0.0
	 */
	function wpfactory_wc_peie() {
		return WPFactory_WC_PEIE::instance();
	}
}

add_action( 'plugins_loaded', 'wpfactory_wc_peie' );

/**
 * Whether the Pro plugin is active (free then steps aside: Pro has every screen).
 *
 * @return bool
 */
function wpfactory_wc_pex_pro_active() {
	return defined( 'WPFACTORY_WC_PEX_PRO_FILE' ) || in_array( 'wpeiePro/wpeiePro.php', (array) get_option( 'active_plugins', array() ), true );
}

/**
 * Gives the plugin's capability (wpeieWoo, unchanged since 1.0) to administrators.
 *
 * @version 12.1.7
 */
function woopei_add_capabilities() {
	$role = get_role( 'administrator' );
	if ( $role && ! $role->has_cap( 'wpeieWoo' ) ) {
		$role->add_cap( 'wpeieWoo' );
	}
}
add_action( 'admin_init', 'woopei_add_capabilities', 1 );

if ( wpfactory_wc_pex_pro_active() ) {
	return;
}

defined( 'WPFACTORY_WC_PEX_FILE' ) || define( 'WPFACTORY_WC_PEX_FILE', __FILE__ );
defined( 'WPFACTORY_WC_PEX_LEGACY_CAP' ) || define( 'WPFACTORY_WC_PEX_LEGACY_CAP', 'wpeieWoo' );
defined( 'WPFACTORY_WC_PEX_SPREADSHEET_NS' ) || define( 'WPFACTORY_WC_PEX_SPREADSHEET_NS', 'WPFactory\\PEIE\\Vendor\\PhpOffice\\PhpSpreadsheet\\' );

require_once plugin_dir_path( __FILE__ ) . 'vendor/autoload.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-wpfactory-wc-pex-uploads.php';
WPFactory_WC_PEX_Uploads::init();
require_once plugin_dir_path( __FILE__ ) . 'includes/class-wpfactory-wc-pex-jobs.php';
WPFactory_WC_PEX_Jobs::init();
foreach ( array( 'processor', 'processor-products', 'processor-terms', 'report', 'matcher', 'export', 'history', 'ai', 'admin', 'engine', 'upgrade' ) as $wpfactory_wc_pex_part ) {
	require_once plugin_dir_path( __FILE__ ) . 'includes/engine/class-wpfactory-wc-pex-' . $wpfactory_wc_pex_part . '.php';
}
WPFactory_WC_PEX_Engine::init();
WPFactory_WC_PEX_Admin::init( __FILE__ );
WPFactory_WC_PEX_Upgrade::init( __FILE__ );
