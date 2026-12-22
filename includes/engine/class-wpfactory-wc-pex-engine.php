<?php
/**
 * Product Import Export with Excel & CSV for WooCommerce - Import engine.
 *
 * Runs one sheet row through the processor of its data type, with the mode and match key the import screen chose.
 * The same request runs from the screen (AJAX action wpfactory_wc_pex_row) and from a background job
 * (WPFactory_WC_PEX_Jobs). Request fields: pex_kind, pex_mode (add, update, upsert, overwrite), pex_match,
 * pex_map[field] = column letter, pex_file (upload token), pex_total, start (row number), pex_dry (prepare only),
 * pex_extra[] (options an extension reads). Each saved row runs in a database transaction.
 *
 * @author  WPFactory
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPFactory_WC_PEX_Engine' ) ) :

	class WPFactory_WC_PEX_Engine {

		/**
		 * Row action.
		 */
		const ACTION = 'wpfactory_wc_pex_row';

		/**
		 * Hooks.
		 */
		public static function init() {
			add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'row' ) );
			add_action( 'wp_ajax_wpfactory_wc_pex_fields', array( __CLASS__, 'ajax_fields' ) );
			add_action( 'wp_ajax_wpfactory_wc_pex_upload', array( __CLASS__, 'ajax_upload' ) );
			WPFactory_WC_PEX_Report::init();
			WPFactory_WC_PEX_Matcher::init();
			WPFactory_WC_PEX_Export::init();
			WPFactory_WC_PEX_History::init();
			WPFactory_WC_PEX_AI::init();
			WPFactory_WC_PEX_Jobs::register( self::ACTION, array( __CLASS__, 'row' ), '*', 'pex_total' );
		}

		/**
		 * Processor classes by data type.
		 *
		 * @return array
		 */
		public static function processors() {
			/**
			 * Processor classes by data type (Pro adds its own).
			 *
			 * @param array $classes Data type => class name.
			 */
			return (array) apply_filters(
				'wpfactory_wc_pex_processors',
				array(
					'products' => 'WPFactory_WC_PEX_Processor_Products',
					'terms'    => 'WPFactory_WC_PEX_Processor_Terms',
				)
			);
		}

		/**
		 * The processor of a data type, or null.
		 *
		 * @param string $kind Data type.
		 * @return WPFactory_WC_PEX_Processor|null
		 */
		public static function processor( $kind ) {
			$classes = self::processors();
			return isset( $classes[ $kind ] ) && class_exists( $classes[ $kind ] ) ? new $classes[ $kind ]() : null;
		}

		/**
		 * Column mapping from the request: field key => column letter.
		 *
		 * @param mixed $raw pex_map from the request.
		 * @return array
		 */
		public static function map( $raw ) {
			$map = array();
			foreach ( (array) $raw as $field => $col ) {
				$col = strtoupper( sanitize_text_field( wp_unslash( (string) $col ) ) );
				if ( preg_match( '/^[A-Z]{1,3}$/', $col ) ) {
					$map[ sanitize_key( $field ) ] = $col;
				}
			}
			return $map;
		}

		/**
		 * Fingerprint of the settings a check was made with: data type, mode, match key, mapping, extra options.
		 *
		 * @param array $request Request fields.
		 * @return string
		 */
		public static function settings( $request ) {
			$map = self::map( isset( $request['pex_map'] ) ? $request['pex_map'] : array() );
			ksort( $map );
			return md5(
				wp_json_encode(
					array(
						isset( $request['pex_kind'] ) ? sanitize_key( wp_unslash( $request['pex_kind'] ) ) : '',
						isset( $request['pex_mode'] ) ? sanitize_key( wp_unslash( $request['pex_mode'] ) ) : 'upsert',
						isset( $request['pex_match'] ) ? sanitize_key( wp_unslash( $request['pex_match'] ) ) : '',
						$map,
						self::extra( $request ),
						isset( $request['pex_taxonomy'] ) ? sanitize_key( wp_unslash( $request['pex_taxonomy'] ) ) : '',
					)
				)
			);
		}

		/**
		 * Extra import options from a request (pex_extra[]: flags an extension reads, such as Pro's trash).
		 *
		 * @param array $request Request fields.
		 * @return array
		 */
		public static function extra( $request ) {
			$out = isset( $request['pex_extra'] ) ? array_values( array_filter( array_map( 'sanitize_key', (array) wp_unslash( $request['pex_extra'] ) ) ) ) : array();
			sort( $out );
			return $out;
		}

		/**
		 * Whether a real run may start: a finished check made with the same settings, and either no problem rows or the
		 * merchant chose to skip them. Returns '' or the reason in plain words.
		 *
		 * @param string $kind    Data type.
		 * @param string $token   Upload token.
		 * @param array  $request Request fields.
		 * @return string
		 */
		public static function can_run( $kind, $token, $request ) {
			/**
			 * Whether a real import needs a finished check of the same file and settings first (default true).
			 *
			 * @param bool $require Require the check.
			 */
			if ( ! apply_filters( 'wpfactory_wc_pex_require_check', true ) ) {
				return '';
			}
			$report = WPFactory_WC_PEX_Report::load( $kind, $token );
			if ( ! $report || empty( $report['done'] ) ) {
				return __( 'Check the file first: nothing is saved until the check has gone through every row.', 'woo-product-excel-importer' );
			}
			if ( self::settings( $request ) !== $report['settings'] ) {
				return __( 'The import settings changed after the check. Check the file again.', 'woo-product-excel-importer' );
			}
			if ( $report['summary']['failed'] > 0 && empty( $request['pex_skip_bad'] ) ) {
				return sprintf(
					/* translators: %d: number of rows */
					_n( '%d row has a problem. Fix it in your file and upload it again, or skip it.', '%d rows have a problem. Fix them in your file and upload it again, or skip them.', $report['summary']['failed'], 'woo-product-excel-importer' ),
					$report['summary']['failed']
				);
			}
			return '';
		}

		/**
		 * The earlier row with the same match key value, or 0 (for the check: only one of two equal rows can be
		 * imported as it is).
		 *
		 * @param array  $rows  Sheet rows.
		 * @param string $col   Column letter of the match key.
		 * @param int    $i     Row number.
		 * @param string $token Upload token (the index is built once per request).
		 * @return int
		 */
		private static function duplicate_of( $rows, $col, $i, $token ) {
			static $index = array();
			$key = $token . '|' . $col;
			if ( ! isset( $index[ $key ] ) ) {
				$index[ $key ] = array();
				foreach ( $rows as $n => $row ) {
					$v = isset( $row[ $col ] ) ? strtolower( trim( (string) $row[ $col ] ) ) : '';
					if ( '' !== $v && (int) $n > 1 && ! isset( $index[ $key ][ $v ] ) ) {
						$index[ $key ][ $v ] = (int) $n;
					}
				}
			}
			$v = isset( $rows[ $i ][ $col ] ) ? strtolower( trim( (string) $rows[ $i ][ $col ] ) ) : '';
			return ( '' !== $v && isset( $index[ $key ][ $v ] ) && $index[ $key ][ $v ] < $i ) ? $index[ $key ][ $v ] : 0;
		}

		/**
		 * Runs one row. From the screen: answers JSON. From a background job: hands the result to the runner.
		 */
		public static function row() {
			global $wpdb;
			$bg = class_exists( 'WPFactory_WC_PEX_Jobs' ) && WPFactory_WC_PEX_Jobs::$active;
			if ( ! $bg ) {
				if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
					wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to import.', 'woo-product-excel-importer' ) ), 403 );
				}
				check_ajax_referer( 'excel_process', 'secNonce' );
			}
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above, or when the background job started.
			$kind = isset( $_POST['pex_kind'] ) ? sanitize_key( wp_unslash( $_POST['pex_kind'] ) ) : '';
			$i    = isset( $_POST['start'] ) ? (int) $_POST['start'] : 0;
			$dry  = ! empty( $_POST['pex_dry'] );
			$proc = self::processor( $kind );
			$out  = array(
				'row'     => $i,
				'result'  => 'failed',
				'id'      => 0,
				'label'   => '',
				'message' => '',
				'changes' => array(),
			);
			$path = $proc ? WPFactory_WC_PEX_Uploads::path( $kind ) : '';
			if ( ! $proc ) {
				$out['message'] = __( 'This kind of import is not available.', 'woo-product-excel-importer' );
			} elseif ( '' === $path ) {
				$out['message'] = wp_strip_all_tags( WPFactory_WC_PEX_Uploads::missing() );
				$out['missing'] = true;
			} else {
				$rows = WPFactory_WC_PEX_Uploads::rows( $path );
				$row  = isset( $rows[ $i ] ) && is_array( $rows[ $i ] ) ? $rows[ $i ] : array();
				$map  = self::map( isset( $_POST['pex_map'] ) ? $_POST['pex_map'] : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- unslashed, sanitized and checked against A to ZZZ in map().
				$opts = array(
					'mode'  => isset( $_POST['pex_mode'] ) ? sanitize_key( wp_unslash( $_POST['pex_mode'] ) ) : 'upsert',
					'match' => isset( $_POST['pex_match'] ) ? sanitize_key( wp_unslash( $_POST['pex_match'] ) ) : '',
					'rows'  => $rows,
					'row'   => $i,
					'map'   => $map,
					'token' => WPFactory_WC_PEX_Uploads::request_token(),
					'dry'   => $dry,
					'extra' => self::extra( $_POST ),
					// Terms: the taxonomy rows without a Taxonomy column go to (chosen on the screen).
					'taxonomy' => isset( $_POST['pex_taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['pex_taxonomy'] ) ) : '',
				);
				$token = WPFactory_WC_PEX_Uploads::request_token();
				$keys  = $proc->match_keys();
				$match = isset( $keys[ $opts['match'] ] ) ? $opts['match'] : key( $keys );
				// Rows with the same key are one record for processors that group rows (an order and its lines).
				$first = ( empty( $proc->grouped ) && isset( $map[ $match ] ) ) ? self::duplicate_of( $rows, $map[ $match ], $i, $token ) : 0;
				$check = $dry ? null : WPFactory_WC_PEX_Report::load( $kind, $token );
				if ( 2 === $i && $map ) {
					// The matching a check or an import starts with is filled in for the next file with the same headers.
					WPFactory_WC_PEX_Matcher::remember( $kind, WPFactory_WC_PEX_Matcher::headers( $rows ), $map );
				}
				if ( $dry && 2 === $i ) {
					// A check starts at the first data row and replaces the previous one.
					WPFactory_WC_PEX_Report::start( $kind, $token, self::settings( $_POST ), isset( $_POST['pex_total'] ) ? (int) $_POST['pex_total'] : count( $rows ), isset( $_POST['pex_file_name'] ) ? sanitize_file_name( wp_unslash( $_POST['pex_file_name'] ) ) : '' );
				}
				if ( $dry && $first ) {
					$out['result']  = 'failed';
					/* translators: 1: column name, for example SKU, 2: row number */
					$out['message'] = sprintf( __( 'Same %1$s as row %2$d; only one of them can be imported. Remove or change one.', 'woo-product-excel-importer' ), $keys[ $match ], $first );
				} elseif ( ! $dry && ! empty( $_POST['pex_skip_bad'] ) && $check && isset( $check['rows'][ $i ] ) && 'failed' === $check['rows'][ $i ]['result'] ) {
					$out['result']  = 'skipped';
					$out['message'] = __( 'Skipped: this row had a problem in the check.', 'woo-product-excel-importer' );
				} elseif ( $dry ) {
					$plan = $proc->prepare( $row, $map, $opts );
					$out  = array_merge(
						$out,
						array(
							'result'  => array(
								'create' => 'created',
								'update' => 'updated',
								'delete' => 'deleted',
								'skip'   => 'skipped',
								'fail'   => 'failed',
							)[ $plan['action'] ],
							'id'      => $plan['id'],
							'label'   => $plan['label'],
							'message' => $plan['message'],
							'changes'  => $plan['changes'],
							'warnings' => isset( $plan['warnings'] ) ? $plan['warnings'] : array(),
							'dry'      => true,
						)
					);
				} else {
					// The background runner opens its own transaction around the row.
					if ( ! $bg ) {
						$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- a fixed transaction statement.
					}
					try {
						$out = array_merge( $out, $proc->run( $row, $map, $opts ) );
						if ( ! $bg ) {
							$wpdb->query( 'failed' === $out['result'] ? 'ROLLBACK' : 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- a fixed transaction statement.
						}
					} catch ( \Throwable $e ) {
						if ( ! $bg ) {
							$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- a fixed transaction statement.
						}
						$out['result']  = 'failed';
						$out['message'] = $e->getMessage();
					}
				}
			}
			$out['row'] = $i;
			if ( ! $dry && $proc && '' !== $path ) {
				WPFactory_WC_PEX_History::row( $kind, WPFactory_WC_PEX_Uploads::request_token(), $out ); // For the import history.
			}
			if ( $dry && $proc && '' !== $path ) {
				$out['dry'] = true;
				WPFactory_WC_PEX_Report::add( $kind, WPFactory_WC_PEX_Uploads::request_token(), $out );
			}
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			if ( $bg ) {
				WPFactory_WC_PEX_Jobs::$result = $out;
				return;
			}
			wp_send_json_success( $out );
		}

		/**
		 * AJAX: stores an uploaded file for an import (pex_kind, file) and reads it once; answers the upload token, the
		 * last row number and the file name. Every file type the importer reads (Pro adds XML and converts Shopify files).
		 */
		public static function ajax_upload() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to import.', 'woo-product-excel-importer' ) ), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			$kind = isset( $_POST['pex_kind'] ) ? sanitize_key( wp_unslash( $_POST['pex_kind'] ) ) : '';
			if ( ! self::processor( $kind ) ) {
				wp_send_json_error( array( 'message' => __( 'This kind of import is not available.', 'woo-product-excel-importer' ) ) );
			}
			$file = (array) WPFactory_WC_PEX_Uploads::uploaded();
			$ext  = empty( $file['tmp_name'] ) ? '' : WPFactory_WC_PEX_Uploads::accepted( $file );
			if ( '' === $ext ) {
				wp_send_json_error( array( 'message' => wp_strip_all_tags( WPFactory_WC_PEX_Uploads::unreadable() ) ) );
			}
			$token = WPFactory_WC_PEX_Uploads::token();
			$path  = WPFactory_WC_PEX_Uploads::store( $file['tmp_name'], $kind, $token, $ext );
			if ( '' === $path ) {
				wp_send_json_error( array( 'message' => __( 'The file could not be stored on the server.', 'woo-product-excel-importer' ) ) );
			}
			try {
				$rows = WPFactory_WC_PEX_Uploads::rows( $path );
			} catch ( \Throwable $e ) {
				$rows = array();
			}
			if ( count( $rows ) < 2 ) {
				WPFactory_WC_PEX_Uploads::delete( $path );
				wp_send_json_error( array( 'message' => wp_strip_all_tags( WPFactory_WC_PEX_Uploads::unreadable() ) ) );
			}
			wp_send_json_success(
				array(
					'token'   => $token,
					'total'   => (int) max( array_keys( $rows ) ),
					'file'    => sanitize_file_name( isset( $file['name'] ) ? (string) $file['name'] : '' ),
					'columns' => count( (array) $rows[1] ),
				)
			);
		}

		/**
		 * AJAX: fields, match keys and the export download (the same columns) of every data type.
		 */
		public static function ajax_fields() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array(), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			$out = array();
			foreach ( array_keys( self::processors() ) as $kind ) {
				$p = self::processor( $kind );
				if ( $p ) {
					$out[ $kind ] = array(
						'fields' => $p->fields(),
						'match'  => $p->match_keys(),
						'export' => WPFactory_WC_PEX_Export::url( $kind ),
					);
				}
			}
			wp_send_json_success( $out );
		}
	}

endif;
