<?php
/**
 * Product Import Export with Excel & CSV for WooCommerce - Check report.
 *
 * The check (dry run) of a sheet writes one line per row next to the sheet in the private folder
 * (<kind>-<token>.report): what the row would do, the changes, problems and notes. The report remembers the import
 * settings it was made with (a fingerprint), so a real run can be refused when the settings changed after the check or
 * when rows have problems the merchant has not chosen to skip. The merchant can download their own file with one more
 * column, "Check result". The same file ships in the Pro plugin.
 *
 * @author  WPFactory
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPFactory_WC_PEX_Report' ) ) :

	class WPFactory_WC_PEX_Report {

		/**
		 * Download action (admin-post).
		 */
		const DOWNLOAD = 'wpfactory_wc_pex_check_file';

		/**
		 * Loaded reports in this request.
		 *
		 * @var array
		 */
		private static $cache = array();

		/**
		 * Hooks.
		 */
		public static function init() {
			add_action( 'admin_post_' . self::DOWNLOAD, array( __CLASS__, 'download' ) );
			add_action( 'wp_ajax_wpfactory_wc_pex_report', array( __CLASS__, 'ajax_report' ) );
		}

		/**
		 * Report file of a sheet.
		 *
		 * @param string $kind  Data type.
		 * @param string $token Upload token.
		 */
		public static function path( $kind, $token ) {
			return WPFactory_WC_PEX_Uploads::dir() . '/' . sanitize_key( $kind ) . '-' . $token . '.report';
		}

		/**
		 * Starts a new report (a new check replaces the previous one).
		 *
		 * @param string $kind     Data type.
		 * @param string $token    Upload token.
		 * @param string $settings Settings fingerprint.
		 * @param int    $total    Last row number.
		 * @param string $file     File name the merchant uploaded.
		 */
		public static function start( $kind, $token, $settings, $total, $file ) {
			unset( self::$cache[ $kind . $token ] );
			file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				self::path( $kind, $token ),
				wp_json_encode(
					array(
						'settings' => $settings,
						'total'    => (int) $total,
						'file'     => (string) $file,
						'started'  => time(),
					)
				) . "\n"
			);
		}

		/**
		 * Adds the result of one row.
		 *
		 * @param string $kind   Data type.
		 * @param string $token  Upload token.
		 * @param array  $result Row result from the engine.
		 */
		public static function add( $kind, $token, $result ) {
			unset( self::$cache[ $kind . $token ] );
			$line = array_intersect_key( $result, array_flip( array( 'row', 'result', 'id', 'label', 'message', 'changes', 'warnings' ) ) );
			file_put_contents( self::path( $kind, $token ), wp_json_encode( $line ) . "\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		/**
		 * A report: settings, total, file, started, rows (row number => result, the last result per row wins) and
		 * summary (created, updated, skipped, failed, warnings), or null when there is none.
		 *
		 * @param string $kind  Data type.
		 * @param string $token Upload token.
		 * @return array|null
		 */
		public static function load( $kind, $token ) {
			$key = $kind . $token;
			if ( isset( self::$cache[ $key ] ) ) {
				return self::$cache[ $key ];
			}
			$path = self::path( $kind, $token );
			if ( '' === $token || ! file_exists( $path ) ) {
				return null;
			}
			$lines  = file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
			$report = json_decode( (string) array_shift( $lines ), true );
			if ( ! is_array( $report ) ) {
				return null;
			}
			$report['rows'] = array();
			foreach ( $lines as $line ) {
				$r = json_decode( $line, true );
				if ( is_array( $r ) && isset( $r['row'] ) ) {
					$report['rows'][ (int) $r['row'] ] = $r;
				}
			}
			ksort( $report['rows'] );
			$sum = array(
				'created'  => 0,
				'updated'  => 0,
				'skipped'  => 0,
				'failed'   => 0,
				'warnings' => 0,
				'checked'  => count( $report['rows'] ),
			);
			foreach ( $report['rows'] as $r ) {
				if ( isset( $sum[ $r['result'] ] ) ) {
					++$sum[ $r['result'] ];
				} elseif ( 'deleted' === $r['result'] ) {
					$sum['deleted'] = ( isset( $sum['deleted'] ) ? $sum['deleted'] : 0 ) + 1; // Pro: delete by sheet.
				}
				if ( ! empty( $r['warnings'] ) ) {
					++$sum['warnings'];
				}
			}
			$report['summary'] = $sum;
			$report['done']    = $sum['checked'] >= max( 0, (int) $report['total'] - 1 );
			self::$cache[ $key ] = $report;
			return $report;
		}

		/**
		 * Deletes a report.
		 *
		 * @param string $kind  Data type.
		 * @param string $token Upload token.
		 */
		public static function delete( $kind, $token ) {
			unset( self::$cache[ $kind . $token ] );
			wp_delete_file( self::path( $kind, $token ) );
		}

		/**
		 * The "Check result" text of a row, in plain words.
		 *
		 * @param array $r      Row result.
		 * @param array $fields Field definitions of the data type.
		 */
		public static function text( $r, $fields ) {
			$notes = empty( $r['warnings'] ) ? '' : ' ' . __( 'Note:', 'woo-product-excel-importer' ) . ' ' . implode( ' ', $r['warnings'] );
			switch ( $r['result'] ) {
				case 'created':
					return __( 'Will be added.', 'woo-product-excel-importer' ) . $notes;
				case 'deleted':
					return trim( __( 'Will be deleted.', 'woo-product-excel-importer' ) . ' ' . $r['message'] ) . $notes;
				case 'updated':
					$parts = array();
					foreach ( (array) $r['changes'] as $field => $pair ) {
						$label   = isset( $fields[ $field ] ) ? $fields[ $field ]['label'] : $field;
						$parts[] = $label . ': ' . self::value( $pair[0] ) . ' > ' . self::value( $pair[1] );
					}
					$more = count( $parts ) > 4 ? ' ' . sprintf(
						/* translators: %d: number of further changes */
						_n( 'and %d more change', 'and %d more changes', count( $parts ) - 4, 'woo-product-excel-importer' ),
						count( $parts ) - 4
					) : '';
					return __( 'Will be updated.', 'woo-product-excel-importer' ) . ' ' . implode( '; ', array_slice( $parts, 0, 4 ) ) . $more . '.' . $notes;
				case 'failed':
					return __( 'Problem:', 'woo-product-excel-importer' ) . ' ' . $r['message'];
				default:
					return __( 'Skipped:', 'woo-product-excel-importer' ) . ' ' . $r['message'];
			}
		}

		/**
		 * A value for the check result text.
		 *
		 * @param mixed $v Value.
		 */
		private static function value( $v ) {
			if ( null === $v || '' === $v || array() === $v ) {
				return __( 'empty', 'woo-product-excel-importer' );
			}
			if ( is_bool( $v ) ) {
				return $v ? __( 'yes', 'woo-product-excel-importer' ) : __( 'no', 'woo-product-excel-importer' );
			}
			$s = is_array( $v ) ? implode( ', ', $v ) : (string) $v;
			return mb_strlen( $s ) > 40 ? mb_substr( wp_strip_all_tags( $s ), 0, 37 ) . '...' : wp_strip_all_tags( $s );
		}

		/**
		 * AJAX: the check of a sheet for the screen: summary, the rows that need a look (or every row with all=1), and
		 * the download link of the checked file.
		 */
		public static function ajax_report() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array(), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			$kind   = isset( $_POST['pex_kind'] ) ? sanitize_key( wp_unslash( $_POST['pex_kind'] ) ) : '';
			$token  = WPFactory_WC_PEX_Uploads::request_token();
			$proc   = WPFactory_WC_PEX_Engine::processor( $kind );
			$report = $proc ? self::load( $kind, $token ) : null;
			if ( ! $report ) {
				wp_send_json_error( array( 'message' => __( 'There is no check for this file yet.', 'woo-product-excel-importer' ) ) );
			}
			$fields = $proc->fields();
			$rows   = array();
			foreach ( $report['rows'] as $n => $r ) {
				if ( ! empty( $_POST['all'] ) || 'failed' === $r['result'] || ! empty( $r['warnings'] ) ) {
					$r['text'] = self::text( $r, $fields );
					$rows[]    = $r;
				}
			}
			wp_send_json_success(
				array(
					'summary'  => $report['summary'],
					'done'     => $report['done'],
					'total'    => max( 0, (int) $report['total'] - 1 ),
					'file'     => $report['file'],
					'rows'     => array_slice( $rows, 0, 500 ),
					'download' => self::download_url( $kind, $token ),
				)
			);
		}

		/**
		 * Download URL of the checked file (not HTML-escaped: escape it where it is printed).
		 *
		 * @param string $kind  Data type.
		 * @param string $token Upload token.
		 */
		public static function download_url( $kind, $token ) {
			return add_query_arg(
				array(
					'action'   => self::DOWNLOAD,
					'pex_kind' => $kind,
					'pex_file' => $token,
					'_wpnonce' => wp_create_nonce( self::DOWNLOAD ),
				),
				admin_url( 'admin-post.php' )
			);
		}

		/**
		 * admin-post: the merchant's file with a "Check result" column, as .xlsx.
		 */
		public static function download() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to import.', 'woo-product-excel-importer' ), 403 );
			}
			check_admin_referer( self::DOWNLOAD );
			$kind  = isset( $_GET['pex_kind'] ) ? sanitize_key( wp_unslash( $_GET['pex_kind'] ) ) : '';
			$token = isset( $_GET['pex_file'] ) ? sanitize_text_field( wp_unslash( $_GET['pex_file'] ) ) : '';
			$token = preg_match( '/^[a-z0-9]{32}$/', $token ) ? $token : '';
			$proc  = WPFactory_WC_PEX_Engine::processor( $kind );
			$_POST[ WPFactory_WC_PEX_Uploads::FIELD ] = $token; // path() reads the token from the request.
			$path   = $proc ? WPFactory_WC_PEX_Uploads::path( $kind ) : '';
			$report = $proc ? self::load( $kind, $token ) : null;
			if ( '' === $path || ! $report ) {
				wp_die( esc_html__( 'There is no check for this file. Upload it again and check it.', 'woo-product-excel-importer' ) );
			}
			$rows   = WPFactory_WC_PEX_Uploads::rows( $path );
			$fields = $proc->fields();
			$cols   = array();
			foreach ( $rows as $row ) {
				$cols = array_unique( array_merge( $cols, array_keys( (array) $row ) ) );
			}
			usort(
				$cols,
				function ( $a, $b ) {
					return strlen( $a ) === strlen( $b ) ? strcmp( $a, $b ) : strlen( $a ) - strlen( $b );
				}
			);
			$out = array();
			foreach ( $rows as $n => $row ) {
				$line = array();
				foreach ( $cols as $c ) {
					$line[] = isset( $row[ $c ] ) ? $row[ $c ] : null;
				}
				if ( 1 === (int) $n ) {
					$line[] = __( 'Check result', 'woo-product-excel-importer' );
				} else {
					$line[] = isset( $report['rows'][ (int) $n ] ) ? self::text( $report['rows'][ (int) $n ], $fields ) : __( 'Not checked yet.', 'woo-product-excel-importer' );
				}
				$out[] = $line;
			}
			$book_class = WPFactory_WC_PEX_Uploads::sheet_class( 'Spreadsheet' );
			$coordinate = WPFactory_WC_PEX_Uploads::sheet_class( 'Cell\\Coordinate' );
			$as_text    = constant( WPFactory_WC_PEX_Uploads::sheet_class( 'Cell\\DataType' ) . '::TYPE_STRING' );
			$book       = new $book_class();
			$sheet      = $book->getActiveSheet();
			foreach ( $out as $r => $line ) {
				foreach ( $line as $c => $value ) {
					if ( null === $value || '' === $value ) {
						continue;
					}
					$cell = $coordinate::stringFromColumnIndex( $c + 1 ) . ( $r + 1 );
					// Text stays text: a cell that starts with = is not turned into a formula.
					if ( is_string( $value ) ) {
						$sheet->setCellValueExplicit( $cell, $value, $as_text );
					} else {
						$sheet->setCellValue( $cell, $value );
					}
				}
			}
			$name = preg_replace( '/\.[A-Za-z]+$/', '', sanitize_file_name( (string) $report['file'] ) );
			$name = ( '' === $name ? $kind : $name ) . '-checked.xlsx';
			nocache_headers();
			header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
			header( 'Content-Disposition: attachment; filename="' . $name . '"' );
			$writer_class = WPFactory_WC_PEX_Uploads::sheet_class( 'Writer\\Xlsx' );
			( new $writer_class( $book ) )->save( 'php://output' );
			exit;
		}
	}

endif;
