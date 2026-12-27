<?php
/**
 * Product Import Export with Excel & CSV for WooCommerce - The plugin's screens.
 *
 * One page (WPFactory > Product Import Export) drawn by assets/js/pex-admin.js on the engine's AJAX actions: Start
 * (store counts, recent jobs, sample file), Import (file, match columns, check, import in the background, result),
 * Export, History, Settings. The brand mark is the plugin's own logo. Pro adds its screens and buttons through its own
 * script (schedules, delete, undo, templates); free shows a "What Pro adds" card and each Pro option as a disabled
 * preview with a "You will need Pro" note (display only: no name, never saved, no Pro logic; hidden when Pro is
 * active). Old tab addresses (12.x bookmarks) open the matching new screen. The same files ship in the Pro plugin.
 *
 * @author  WPFactory
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPFactory_WC_PEX_Admin' ) ) :

	class WPFactory_WC_PEX_Admin {

		/**
		 * Page slug (unchanged since 3.0), and the settings options.
		 */
		const SLUG     = 'woo-product-importer';
		const PRO_SLUG = 'wpeiePro';
		const MANAGERS = 'wpfactory_wc_pex_managers';
		const PRO_URL  = 'https://wpfactory.com/item/woocommerce-products-import-export-with-excel/';

		/**
		 * The plugin's main file (free or Pro), for asset addresses.
		 *
		 * @var string
		 */
		public static $file = '';

		/**
		 * Hooks.
		 *
		 * @param string $file The plugin's main file.
		 */
		public static function init( $file ) {
			self::$file = $file;
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
			add_action( 'admin_init', array( __CLASS__, 'old_tabs' ) );
			add_action( 'wp_ajax_wpfactory_wc_pex_settings', array( __CLASS__, 'ajax_settings' ) );
			add_action( 'wp_ajax_wpfactory_wc_pex_start', array( __CLASS__, 'ajax_start' ) );
			add_filter( 'wpfactory_wc_pex_capability', array( __CLASS__, 'managers' ), 5 );
		}

		/**
		 * The plugin page's address: free and Pro each keep their own (bookmarks and links of 12.x still work).
		 *
		 * @return string
		 */
		public static function slug() {
			return defined( 'WPFACTORY_WC_PEX_PRO_FILE' ) ? self::PRO_SLUG : self::SLUG;
		}

		/**
		 * Whether the current admin page is ours.
		 *
		 * @return bool
		 */
		private static function ours() {
			return isset( $_GET['page'] ) && self::slug() === sanitize_text_field( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a page check.
		}

		/**
		 * Shop managers can import and export unless the setting says no.
		 *
		 * @param string $cap Capability.
		 * @return string
		 */
		public static function managers( $cap ) {
			return 'no' === get_option( self::MANAGERS, 'yes' ) ? 'manage_options' : $cap;
		}

		/**
		 * Old tab addresses (3.0 bookmarks) open the matching new screen.
		 */
		public static function old_tabs() {
			if ( ! self::ours() || ! isset( $_GET['tab'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return;
			}
			$tab = strtolower( sanitize_key( wp_unslash( $_GET['tab'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$map = array(
				'main'             => 'import/products',
				'exportproducts'   => 'export/products',
				'importcategories' => 'import/terms',
				'deletecategories' => 'import/terms',
				'deleteproduct'    => 'import/products',
				'settings'         => 'settings',
				'instructions'     => 'start',
			);
			$screen = isset( $map[ $tab ] ) ? $map[ $tab ] : 'start';
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::slug() ) . '#' . $screen );
			exit;
		}

		/**
		 * Draws the app (the earlier screens when asked for).
		 */
		public static function render() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to import or export products.', 'woo-product-excel-importer' ), 403 );
			}
			echo '<div class="wrap pex-wrap"><hr class="wp-header-end" hidden><div id="pex-app" class="pex" aria-live="polite"><p class="pex-loading">' . esc_html__( 'Loading...', 'woo-product-excel-importer' ) . '</p></div>';
			echo '<noscript><p>' . esc_html__( 'These screens need JavaScript in your browser.', 'woo-product-excel-importer' ) . '</p></noscript></div>';
		}

		/**
		 * Data types for the screens: label, record count, match keys, options.
		 *
		 * @return array
		 */
		public static function kinds() {
			$labels = array(
				'products' => __( 'Products', 'woo-product-excel-importer' ),
				'terms'    => __( 'Categories and tags', 'woo-product-excel-importer' ),
			);
			$out    = array();
			foreach ( array_keys( WPFactory_WC_PEX_Engine::processors() ) as $kind ) {
				$p = WPFactory_WC_PEX_Engine::processor( $kind );
				if ( ! $p ) {
					continue;
				}
				$out[ $kind ] = array(
					'kind'  => $kind,
					'label' => isset( $labels[ $kind ] ) ? $labels[ $kind ] : ucfirst( $kind ),
					'count' => self::count( $kind ),
					'keys'  => $p->match_keys(),
				);
			}
			return $out;
		}

		/**
		 * Records of a data type in the store (cheap queries).
		 *
		 * @param string $kind Data type.
		 * @return int
		 */
		private static function count( $kind ) {
			switch ( $kind ) {
				case 'products':
					$c = wp_count_posts( 'product' );
					return (int) $c->publish + (int) $c->private + (int) $c->draft + (int) $c->pending;
				case 'terms':
					return (int) wp_count_terms( array( 'taxonomy' => 'product_cat' ) );
			}
			return 0;
		}

		/**
		 * Loads the app on our page only.
		 *
		 * @param string $hook Admin page hook.
		 */
		public static function enqueue( $hook ) {
			if ( ! self::ours() ) {
				return;
			}
			$url = plugin_dir_url( self::$file );
			$dir = plugin_dir_path( self::$file );
			wp_enqueue_style( 'wpfactory-wc-pex-admin', $url . 'assets/css/pex-admin.css', array(), (string) filemtime( $dir . 'assets/css/pex-admin.css' ) );
			wp_enqueue_script( 'wpfactory-wc-pex-admin', $url . 'assets/js/pex-admin.js', array( 'wp-i18n' ), (string) filemtime( $dir . 'assets/js/pex-admin.js' ), true );
			wp_set_script_translations( 'wpfactory-wc-pex-admin', 'woo-product-excel-importer', $dir . 'langs' );
			$ai = class_exists( 'WPFactory_WC_PEX_AI' ) && function_exists( 'wpfactory_ai' );
			/**
			 * Settings of the screens (Pro adds its parts and script).
			 *
			 * @param array $config Settings.
			 */
			$config = apply_filters(
				'wpfactory_wc_pex_admin_config',
				array(
					'ajax'     => admin_url( 'admin-ajax.php' ),
					'nonce'    => wp_create_nonce( 'excel_process' ),
					'edition'  => 'free',
					'name'     => __( 'Product Import Export', 'woo-product-excel-importer' ),
					'logo'     => $url . 'assets/img/icon.svg',
					'kinds'    => self::kinds(),
					'modes'    => array(
						'add'       => __( 'Add only', 'woo-product-excel-importer' ),
						'update'    => __( 'Update existing', 'woo-product-excel-importer' ),
						'upsert'    => __( 'Add and update', 'woo-product-excel-importer' ),
						'overwrite' => __( 'Overwrite every field', 'woo-product-excel-importer' ),
					),
					'formats'  => (array) apply_filters( 'wpfactory_wc_pex_export_formats', array( 'xlsx', 'csv' ) ), // phpcs:ignore WordPress.NamingConventions.ValidHookName -- documented in WPFactory_WC_PEX_Export::format().
					'types'    => array_keys( WPFactory_WC_PEX_Uploads::types() ),
					'sample'   => $url . 'sample_excel/import_products.xlsx',
					'taxonomies' => class_exists( 'WPFactory_WC_PEX_Processor_Terms' ) ? array_map(
						function ( $names ) {
							return (string) reset( $names );
						},
						WPFactory_WC_PEX_Processor_Terms::taxonomies()
					) : array(),
					'ai'       => array(
						'available' => $ai,
						'ready'     => $ai && WPFactory_WC_PEX_AI::ready(),
						'connect'   => $ai ? wpfactory_ai()->admin_url() : '',
						'pill'      => $ai && WPFactory_WC_PEX_AI::ready() ? wp_strip_all_tags( wpfactory_ai()->pill( WPFactory_WC_PEX_AI::product() ) ) : '',
					),
					'settings' => array(
						'managers' => 'no' !== get_option( self::MANAGERS, 'yes' ),
						'admin'    => current_user_can( 'manage_options' ),
					),
					'urls'     => array(
						'page'     => admin_url( 'admin.php?page=' . self::slug() ),
						'products' => admin_url( 'edit.php?post_type=product' ),
						'terms'    => admin_url( 'edit-tags.php?taxonomy=product_cat&post_type=product' ),
						'pro'      => self::PRO_URL,
					),
				)
			);
			wp_add_inline_script( 'wpfactory-wc-pex-admin', 'window.wpfactoryWcPexConfig = ' . wp_json_encode( $config ) . ';', 'before' );
		}

		/**
		 * AJAX: data for the Start screen (counts and recent jobs).
		 */
		public static function ajax_start() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array(), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			wp_send_json_success(
				array(
					'kinds'  => self::kinds(),
					'recent' => array_slice( WPFactory_WC_PEX_History::entries(), 0, 5 ),
				)
			);
		}

		/**
		 * AJAX: save the settings (administrators only).
		 */
		public static function ajax_settings() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( array( 'message' => __( 'Only administrators can change these settings.', 'woo-product-excel-importer' ) ), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			if ( isset( $_POST['managers'] ) ) {
				update_option( self::MANAGERS, filter_var( wp_unslash( $_POST['managers'] ), FILTER_VALIDATE_BOOLEAN ) ? 'yes' : 'no' );
			}
			/**
			 * More settings saved from the Settings screen (Pro).
			 */
			do_action( 'wpfactory_wc_pex_settings_saved' );
			wp_send_json_success();
		}
	}

endif;
