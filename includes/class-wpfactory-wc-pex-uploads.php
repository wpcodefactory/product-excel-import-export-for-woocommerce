<?php
/**
 * Product Import Export with Excel & CSV for WooCommerce - Uploaded sheets.
 *
 * Uploaded sheets are kept in a private folder under uploads, one random name per upload, and removed after the
 * import (or by a daily clean-up when an import is left unfinished). The sheet is read once, when it is uploaded; every
 * row request then reads its row from a cached copy instead of opening the whole file again. Accepted: .xlsx, .xls,
 * .ods and .csv (comma, semicolon or tab, any common encoding). The same class ships in the Pro plugin.
 *
 * @author  WPFactory
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPFactory_WC_PEX_Uploads' ) ) :

	class WPFactory_WC_PEX_Uploads {

		/**
		 * Form field that carries the upload token from the mapping screen to every row request.
		 */
		const FIELD = 'pex_file';

		/**
		 * Daily clean-up event.
		 */
		const CRON = 'wpfactory_wc_pex_clean_uploads';

		/**
		 * File types the importer reads, by extension, with their PhpSpreadsheet reader.
		 */
		const READERS = array(
			'xlsx' => 'Xlsx',
			'xls'  => 'Xls',
			'ods'  => 'Ods',
			'csv'  => 'Csv',
		);

		/**
		 * Hooks: the daily clean-up event.
		 */
		public static function init() {
			add_action( self::CRON, array( __CLASS__, 'clean' ) );
			add_action( 'admin_init', array( __CLASS__, 'maintain' ) );
		}

		/**
		 * The private folder, created with an index file and a deny-all rule on first use.
		 */
		public static function dir() {
			$up  = wp_upload_dir( null, false );
			$dir = trailingslashit( $up['basedir'] ) . 'wpfactory-pex';
			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
			}
			if ( ! file_exists( $dir . '/index.php' ) ) {
				file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
			if ( ! file_exists( $dir . '/.htaccess' ) ) {
				file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
			return $dir;
		}

		/**
		 * A new random token for one upload.
		 */
		public static function token() {
			return strtolower( wp_generate_password( 32, false, false ) );
		}

		/**
		 * The file sent by an upload form (field "file"), or null when none came. The callers check the form's nonce
		 * first. The name is sanitized; the temporary file is checked by wp_handle_upload() (is_uploaded_file) when it
		 * is stored, and never read before.
		 *
		 * @return array|null { name, tmp_name, size, error }
		 */
		public static function uploaded() {
			if ( empty( $_FILES['file'] ) || ! is_array( $_FILES['file'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller checked the nonce.
				return null;
			}
			$file = $_FILES['file']; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the caller checked the nonce; each part is sanitized below.
			return array(
				'name'     => isset( $file['name'] ) ? sanitize_file_name( (string) $file['name'] ) : '',
				'tmp_name' => isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '', // A server path, checked by wp_handle_upload().
				'size'     => isset( $file['size'] ) ? (int) $file['size'] : 0,
				'error'    => isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE,
			);
		}

		/**
		 * Extension of an uploaded file when the importer can read it, else ''.
		 *
		 * @param array $file Entry of $_FILES.
		 */
		public static function accepted( $file ) {
			$ext = strtolower( pathinfo( isset( $file['name'] ) ? (string) $file['name'] : '', PATHINFO_EXTENSION ) );
			return isset( self::types()[ $ext ] ) ? $ext : '';
		}

		/**
		 * File types the importer reads: extension => reader (Pro adds xml, read by its own reader).
		 *
		 * @return array
		 */
		public static function types() {
			/**
			 * File types the importer reads.
			 *
			 * @param array $types Extension => PhpSpreadsheet reader name.
			 */
			return (array) apply_filters( 'wpfactory_wc_pex_file_types', self::READERS );
		}

		/**
		 * Moves the uploaded sheet into the private folder under its token; returns its path, or '' on failure.
		 *
		 * @param string $tmp_name Uploaded temp file.
		 * @param string $kind     products or terms
		 * @param string $token    From token().
		 * @param string $ext      From accepted().
		 */
		public static function store( $tmp_name, $kind, $token, $ext ) {
			return self::move( $tmp_name, self::dir() . '/' . sanitize_key( $kind ) . '-' . $token . '.' . $ext );
		}

		/**
		 * Moves an uploaded temp file to the given path in the private folder with WordPress's upload handler.
		 *
		 * @param string $tmp_name Uploaded temp file.
		 * @param string $path     Target path (its folder is the private folder).
		 * @return string The stored path, or '' on failure.
		 */
		public static function move( $tmp_name, $path ) {
			if ( ! function_exists( 'wp_handle_upload' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$dir  = dirname( $path );
			$name = basename( $path );
			// Into the private folder under the given name, not the media library.
			$to_private = function ( $up ) use ( $dir ) {
				$up['path']   = $dir;
				$up['url']    = '';
				$up['subdir'] = '';
				$up['error']  = false;
				return $up;
			};
			add_filter( 'upload_dir', $to_private, 999 );
			$file  = array(
				'name'     => $name,
				'type'     => '',
				'tmp_name' => $tmp_name,
				'error'    => 0,
				'size'     => (int) @filesize( $tmp_name ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			);
			$moved = wp_handle_upload(
				$file,
				array(
					'test_form'                => false,
					'test_type'                => false, // The caller checked the extension.
					'unique_filename_callback' => function () use ( $name ) {
						return $name;
					},
				)
			);
			remove_filter( 'upload_dir', $to_private, 999 );
			return ( is_array( $moved ) && empty( $moved['error'] ) && ! empty( $moved['file'] ) ) ? $moved['file'] : '';
		}

		/**
		 * Full name of a PhpSpreadsheet class. The plugin bundles PhpSpreadsheet under its own namespace prefix
		 * (composer-build/prefix.php), named by WPFACTORY_WC_PEX_SPREADSHEET_NS; without that constant the library's
		 * own namespace is used.
		 *
		 * @param string $name Class name below PhpOffice\PhpSpreadsheet\, for example Reader\Csv.
		 * @return string
		 */
		public static function sheet_class( $name ) {
			$ns = defined( 'WPFACTORY_WC_PEX_SPREADSHEET_NS' ) ? WPFACTORY_WC_PEX_SPREADSHEET_NS : 'PhpOffice\\PhpSpreadsheet\\';
			return '\\' . $ns . $name;
		}

		/**
		 * Opens a stored sheet with the reader for its type (CSV: separator and encoding detected).
		 *
		 * @param string $path Path from store() or path().
		 * @return object The Spreadsheet.
		 */
		public static function load( $path ) {
			$ext     = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			$factory = self::sheet_class( 'IOFactory' );
			$csv     = self::sheet_class( 'Reader\\Csv' );
			$reader  = $factory::createReader( isset( self::READERS[ $ext ] ) ? self::READERS[ $ext ] : 'Xlsx' );
			if ( $reader instanceof $csv ) {
				$reader->setDelimiter( null );
				$reader->setInputEncoding( constant( $csv . '::GUESS_ENCODING' ) );
			}
			return $reader->load( $path );
		}

		/**
		 * Keeps the rows of a sheet next to it, so row requests do not open the whole file again.
		 *
		 * @param string $path Sheet path.
		 * @param array  $rows Rows as toArray( null, true, true, true ) returns them.
		 */
		public static function cache( $path, $rows ) {
			$json = wp_json_encode( $rows );
			if ( false !== $json ) {
				file_put_contents( self::cache_file( $path ), $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}

		/**
		 * Rows of a stored sheet: from the cached copy, or read from the sheet when there is none.
		 *
		 * @param string $path Sheet path.
		 * @return array
		 */
		public static function rows( $path ) {
			$cache = self::cache_file( $path );
			if ( file_exists( $cache ) ) {
				$rows = json_decode( (string) file_get_contents( $cache ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( is_array( $rows ) ) {
					return $rows;
				}
			}
			/**
			 * Rows of a file read by an extension (Pro: XML); null lets the spreadsheet reader read it.
			 *
			 * @param array|null $rows Rows (row number => column letter => cell).
			 * @param string     $path File.
			 */
			$rows = apply_filters( 'wpfactory_wc_pex_read_rows', null, $path );
			if ( ! is_array( $rows ) ) {
				$rows = self::load( $path )->getActiveSheet()->toArray( null, true, true, true );
			}
			/**
			 * Rows of a file once read, for converters (Pro: Shopify and Matrixify files).
			 *
			 * @param array  $rows Rows.
			 * @param string $path File (its name starts with the data type).
			 */
			$rows = (array) apply_filters( 'wpfactory_wc_pex_rows', $rows, $path );
			self::cache( $path, $rows );
			return $rows;
		}

		/**
		 * Deletes a stored sheet and its cached rows.
		 *
		 * @param string $path Sheet path.
		 */
		public static function delete( $path ) {
			wp_delete_file( $path );
			wp_delete_file( self::cache_file( $path ) );
			wp_delete_file( preg_replace( '/\.[a-z]+$/', '', $path ) . '.report' ); // Check report (WPFactory_WC_PEX_Report).
		}

		/**
		 * Hidden fields for the mapping form: the upload token and the file name the merchant uploaded.
		 *
		 * @param string $token From token().
		 */
		public static function field( $token ) {
			$name = isset( $_FILES['file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['file']['name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- the upload form checks the nonce.
			echo "<input type='hidden' name='" . esc_attr( self::FIELD ) . "' value='" . esc_attr( $token ) . "' />";
			echo "<input type='hidden' name='pex_file_name' value='" . esc_attr( $name ) . "' />";
		}

		/**
		 * The upload token of the current request, or ''.
		 */
		public static function request_token() {
			$token = isset( $_POST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller checks the nonce.
			return preg_match( '/^[a-z0-9]{32}$/', $token ) ? $token : '';
		}

		/**
		 * Path of the sheet a row request belongs to, or '' when the token is missing or the file is gone.
		 *
		 * @param string $kind products or terms
		 */
		public static function path( $kind ) {
			$token = self::request_token();
			if ( '' === $token ) {
				return '';
			}
			foreach ( array_keys( self::types() ) as $ext ) {
				$path = self::dir() . '/' . sanitize_key( $kind ) . '-' . $token . '.' . $ext;
				if ( file_exists( $path ) ) {
					return $path;
				}
			}
			return '';
		}

		/**
		 * Message for a row request whose sheet is gone.
		 */
		public static function missing() {
			return "<p class='error'>" . esc_html__( 'The uploaded file for this import is no longer on the server. Upload it again to continue.', 'woo-product-excel-importer' ) . '</p>';
		}

		/**
		 * Message for a file that cannot be read.
		 */
		public static function unreadable() {
			return "<p class='error'>" . esc_html__( 'We could not read this file. Use .xlsx, .xls, .ods or .csv (comma or semicolon), with the column names in the first row.', 'woo-product-excel-importer' ) . '</p>';
		}

		/**
		 * Cached rows file of a sheet.
		 *
		 * @param string $path Sheet path.
		 */
		private static function cache_file( $path ) {
			return preg_replace( '/\.[a-z]+$/', '', $path ) . '.json';
		}

		/**
		 * Schedules the daily clean-up (files 12.x left behind are removed by WPFactory_WC_PEX_Upgrade).
		 */
		public static function maintain() {
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
			}
		}

		/**
		 * Deletes sheets and cached rows of imports left unfinished for more than two days.
		 */
		public static function clean() {
			$up  = wp_upload_dir( null, false );
			$dir = trailingslashit( $up['basedir'] ) . 'wpfactory-pex';
			foreach ( (array) glob( $dir . '/*-*.*' ) as $f ) {
				if ( 0 === strpos( basename( $f ), 'history-' ) ) {
					continue; // Import history: kept 30 days (WPFactory_WC_PEX_History).
				}
				// Sheets of imports that are running or paused in the background stay.
				if ( preg_match( '/-([a-z0-9]{32})\.[a-z]+$/', $f, $m ) && class_exists( 'WPFactory_WC_PEX_Jobs' ) && WPFactory_WC_PEX_Jobs::keeps( $m[1] ) ) {
					continue;
				}
				if ( is_file( $f ) && filemtime( $f ) < time() - 2 * DAY_IN_SECONDS ) {
					wp_delete_file( $f );
				}
			}
		}

		/**
		 * Removes the clean-up event (plugin deactivation).
		 */
		public static function unschedule() {
			wp_clear_scheduled_hook( self::CRON );
		}
	}

endif;
