<?php
/**
 * Product Import Export with Excel & CSV for WooCommerce - Upgrade from 12.x.
 *
 * Runs once per version, before the plugin's capability is handed out. A store that used 12.x keeps its old access:
 * shop managers get in only if the store owner turns that on in Settings (new stores: on). Files 12.x left in the plugin
 * folders (the last uploaded sheet, the last export, the import log), which anyone could download, are deleted.
 * Pro hooks wpfactory_wc_pex_upgrade to move its saved settings. The same class ships in the Pro plugin.
 *
 * @author  WPFactory
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPFactory_WC_PEX_Upgrade' ) ) :

	class WPFactory_WC_PEX_Upgrade {

		/**
		 * Option with the data version.
		 */
		const OPTION = 'wpfactory_wc_pex_version';

		/**
		 * Data version of this release.
		 */
		const VERSION = '13';

		/**
		 * Hooks.
		 *
		 * @param string $file The plugin's main file.
		 */
		public static function init( $file ) {
			add_action( 'init', array( __CLASS__, 'maybe' ), 5 );
			register_activation_hook( $file, array( __CLASS__, 'maybe' ) );
		}

		/**
		 * Whether this site used the plugin before (12.x or older): its capability or options are there.
		 *
		 * @return bool
		 */
		public static function used_before() {
			global $wpdb;
			foreach ( array( 'administrator', 'editor', 'shop_manager' ) as $r ) {
				$role = get_role( $r );
				if ( $role && ( $role->has_cap( 'wpeieWoo' ) || $role->has_cap( 'wpeiePro' ) ) ) {
					return true;
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a one-time check on upgrade.
			return (bool) $wpdb->get_var( "SELECT option_id FROM {$wpdb->options} WHERE option_name LIKE 'woopei%' OR option_name LIKE 'wpeiePro%' OR option_name LIKE 'wpeieProduct%' LIMIT 1" );
		}

		/**
		 * Runs the upgrade once.
		 */
		public static function maybe() {
			if ( self::VERSION === get_option( self::OPTION ) ) {
				return;
			}
			$from = (string) get_option( self::OPTION, '' );
			if ( '' === $from && self::used_before() && false === get_option( WPFactory_WC_PEX_Admin::MANAGERS ) ) {
				update_option( WPFactory_WC_PEX_Admin::MANAGERS, 'no' );
			}
			self::clean_plugin_folders();
			/**
			 * Runs once when the plugin's data version changes (Pro moves its 12.x settings here).
			 *
			 * @param string $from Previous data version ('' before 13).
			 */
			do_action( 'wpfactory_wc_pex_upgrade', $from );
			update_option( self::OPTION, self::VERSION );
		}

		/**
		 * Deletes sheets and logs 12.x left in the plugin folders.
		 */
		public static function clean_plugin_folders() {
			foreach ( array( 'woo-product-excel-importer', 'wpeiePro' ) as $slug ) {
				$dir = trailingslashit( WP_PLUGIN_DIR ) . $slug;
				foreach ( array_merge( (array) glob( $dir . '/*.xlsx' ), (array) glob( $dir . '/*.xls' ), (array) glob( $dir . '/*.csv' ), (array) glob( $dir . '/*_log.txt' ) ) as $f ) {
					if ( $f && is_file( $f ) ) {
						wp_delete_file( $f );
					}
				}
			}
		}
	}

endif;
