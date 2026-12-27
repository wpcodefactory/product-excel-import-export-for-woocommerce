<?php
/**
 * Product Import Export with Excel & CSV for WooCommerce - Import history.
 *
 * Every import the engine saves (not a check) gets an entry when it ends: a reference for support (PEX-...), the data
 * type, the file name, who ran it, when, the mode, the counts and its state. The result of each row is kept with it, and
 * the rows that failed can be downloaded with their cells and the problem, to fix and import again. Entries and their
 * rows are kept 30 days. AJAX: wpfactory_wc_pex_history (list), wpfactory_wc_pex_history_rows (ref); download:
 * admin-post.php?action=wpfactory_wc_pex_history_file&ref=... The same files ship in the Pro plugin.
 *
 * @author  WPFactory
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPFactory_WC_PEX_History' ) ) :

	class WPFactory_WC_PEX_History {

		/**
		 * Option with the entries (newest first), how many it keeps, for how long, and the failed rows download.
		 */
		const OPTION = 'wpfactory_wc_pex_history';
		const MAX    = 300;
		const DAYS   = 30;
		const FILE   = 'wpfactory_wc_pex_history_file';

		/**
		 * Hooks.
		 */
		public static function init() {
			add_action( 'wpfactory_wc_pex_job_end', array( __CLASS__, 'end' ) );
			add_action( 'wp_ajax_wpfactory_wc_pex_history', array( __CLASS__, 'ajax_list' ) );
			add_action( 'wp_ajax_wpfactory_wc_pex_history_rows', array( __CLASS__, 'ajax_rows' ) );
			add_action( 'admin_post_' . self::FILE, array( __CLASS__, 'download' ) );
			add_action( 'wpfactory_wc_pex_clean_uploads', array( __CLASS__, 'clean' ) );
		}

		/**
		 * File with the row results of a running import, next to its sheet.
		 *
		 * @param string $kind  Data type.
		 * @param string $token Upload token.
		 * @return string
		 */
		private static function results_file( $kind, $token ) {
			return WPFactory_WC_PEX_Uploads::dir() . '/' . sanitize_key( $kind ) . '-' . $token . '.results';
		}

		/**
		 * File of a history entry.
		 *
		 * @param string $ref Reference.
		 * @return string
		 */
		private static function entry_file( $ref ) {
			return WPFactory_WC_PEX_Uploads::dir() . '/history-' . strtolower( $ref ) . '.json';
		}

		/**
		 * Keeps the result of a saved row (engine, real import).
		 *
		 * @param string $kind   Data type.
		 * @param string $token  Upload token.
		 * @param array  $result Row result.
		 */
		public static function row( $kind, $token, $result ) {
			if ( '' === (string) $token ) {
				return;
			}
			$line = array(
				'row'     => (int) $result['row'],
				'result'  => (string) $result['result'],
				'id'      => (int) $result['id'],
				'label'   => (string) $result['label'],
				'message' => (string) $result['message'],
			);
			file_put_contents( self::results_file( $kind, $token ), wp_json_encode( $line ) . "\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		/**
		 * Reference of an import, for support.
		 *
		 * @param string $token Upload token.
		 * @return string
		 */
		public static function ref( $token ) {
			return 'PEX-' . strtoupper( substr( (string) $token, 0, 8 ) );
		}

		/**
		 * Saves the entry of an import that ended (done, stopped or failed); checks are not imports.
		 *
		 * @param array $job Job (WPFactory_WC_PEX_Jobs).
		 */
		public static function end( $job ) {
			if ( ! class_exists( 'WPFactory_WC_PEX_Engine' ) || WPFactory_WC_PEX_Engine::ACTION !== $job['action'] || ! empty( $job['request']['pex_dry'] ) ) {
				return;
			}
			$file    = self::results_file( $job['kind'], $job['token'] );
			$results = array();
			$counts  = array(
				'created' => 0,
				'updated' => 0,
				'skipped' => 0,
				'failed'  => 0,
			);
			if ( file_exists( $file ) ) {
				foreach ( (array) file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
					$r = json_decode( $line, true );
					if ( is_array( $r ) ) {
						$results[ (int) $r['row'] ] = $r; // A row run twice (after a stop) counts once.
					}
				}
				wp_delete_file( $file );
			}
			ksort( $results );
			foreach ( $results as $r ) {
				$counts[ $r['result'] ] = ( isset( $counts[ $r['result'] ] ) ? $counts[ $r['result'] ] : 0 ) + 1;
			}
			// The cells of the failed rows, while the sheet is still there, so they can be fixed and imported again.
			$header = array();
			$sheet  = '';
			foreach ( array_keys( WPFactory_WC_PEX_Uploads::types() ) as $ext ) {
				$p = WPFactory_WC_PEX_Uploads::dir() . '/' . sanitize_key( $job['kind'] ) . '-' . $job['token'] . '.' . $ext;
				if ( file_exists( $p ) ) {
					$sheet = $p;
					break;
				}
			}
			if ( '' !== $sheet ) {
				$rows   = WPFactory_WC_PEX_Uploads::rows( $sheet );
				$header = isset( $rows[1] ) ? array_values( (array) $rows[1] ) : array();
				foreach ( $results as $n => $r ) {
					if ( 'failed' === $r['result'] && isset( $rows[ $n ] ) ) {
						$results[ $n ]['cells'] = array_values( (array) $rows[ $n ] );
					}
				}
			}
			$ref     = self::ref( $job['token'] );
			$request = (array) $job['request'];
			$entry   = array(
				'ref'     => $ref,
				'kind'    => $job['kind'],
				'file'    => $job['file'],
				'user'    => (int) $job['user'],
				'started' => (int) $job['started'],
				'ended'   => time(),
				'state'   => $job['state'],
				'mode'    => isset( $request['pex_mode'] ) ? sanitize_key( wp_unslash( $request['pex_mode'] ) ) : 'upsert',
				'match'   => isset( $request['pex_match'] ) ? sanitize_key( wp_unslash( $request['pex_match'] ) ) : '',
				'total'   => max( 0, (int) $job['total'] - 1 ),
				'counts'  => $counts,
			);
			file_put_contents( self::entry_file( $ref ), wp_json_encode( array( 'header' => $header, 'rows' => array_values( $results ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$list = array_values(
				array_filter(
					(array) get_option( self::OPTION, array() ),
					function ( $e ) use ( $ref ) {
						return is_array( $e ) && $e['ref'] !== $ref;
					}
				)
			);
			array_unshift( $list, $entry );
			foreach ( array_slice( $list, self::MAX ) as $old ) {
				wp_delete_file( self::entry_file( $old['ref'] ) );
			}
			update_option( self::OPTION, array_slice( $list, 0, self::MAX ), false );
			/**
			 * An import ended and its history entry was saved.
			 *
			 * @param array $entry History entry.
			 */
			do_action( 'wpfactory_wc_pex_history_saved', $entry );
		}

		/**
		 * The row results of an entry (row, result, id, label, message), or an empty list.
		 *
		 * @param string $ref Reference.
		 * @return array
		 */
		public static function rows( $ref ) {
			$file = self::entry_file( $ref );
			$data = file_exists( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			return is_array( $data ) && isset( $data['rows'] ) ? (array) $data['rows'] : array();
		}

		/**
		 * History entries the current user may see (their own; every entry for site managers), newest first.
		 *
		 * @return array
		 */
		public static function entries() {
			$all = current_user_can( 'manage_options' );
			$out = array();
			foreach ( (array) get_option( self::OPTION, array() ) as $e ) {
				if ( is_array( $e ) && ( $all || (int) $e['user'] === get_current_user_id() ) ) {
					$u          = get_userdata( (int) $e['user'] );
					$e['who']   = $u ? $u->display_name : '';
					$e['rows']  = add_query_arg(
						array(
							'action'   => self::FILE,
							'ref'      => $e['ref'],
							'_wpnonce' => wp_create_nonce( self::FILE ),
						),
						admin_url( 'admin-post.php' )
					);
					/**
					 * A history entry as the screen shows it (Pro adds the backup download and undo).
					 *
					 * @param array $e Entry.
					 */
					$out[] = apply_filters( 'wpfactory_wc_pex_history_entry', $e );
				}
			}
			return $out;
		}

		/**
		 * An entry the current user may see, or null.
		 *
		 * @param string $ref Reference.
		 * @return array|null
		 */
		private static function entry( $ref ) {
			foreach ( self::entries() as $e ) {
				if ( strtoupper( (string) $ref ) === $e['ref'] ) {
					return $e;
				}
			}
			return null;
		}

		/**
		 * AJAX: the history.
		 */
		public static function ajax_list() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array(), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			wp_send_json_success( self::entries() );
		}

		/**
		 * AJAX: the row results of an entry.
		 */
		public static function ajax_rows() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array(), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			$e    = self::entry( isset( $_POST['ref'] ) ? sanitize_text_field( wp_unslash( $_POST['ref'] ) ) : '' );
			$data = $e && file_exists( self::entry_file( $e['ref'] ) ) ? json_decode( (string) file_get_contents( self::entry_file( $e['ref'] ) ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( ! is_array( $data ) ) {
				wp_send_json_error( array( 'message' => __( 'This import is no longer in the history.', 'woo-product-excel-importer' ) ), 404 );
			}
			$rows = array_map(
				function ( $r ) {
					unset( $r['cells'] );
					return $r;
				},
				$data['rows']
			);
			wp_send_json_success(
				array(
					'entry' => $e,
					'rows'  => $rows,
				)
			);
		}

		/**
		 * Downloads the failed rows of an entry (.xlsx): the file's columns and a Problem column.
		 */
		public static function download() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to import.', 'woo-product-excel-importer' ), 403 );
			}
			check_admin_referer( self::FILE );
			$e    = self::entry( isset( $_GET['ref'] ) ? sanitize_text_field( wp_unslash( $_GET['ref'] ) ) : '' );
			$data = $e && file_exists( self::entry_file( $e['ref'] ) ) ? json_decode( (string) file_get_contents( self::entry_file( $e['ref'] ) ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( ! is_array( $data ) ) {
				wp_die( esc_html__( 'This import is no longer in the history.', 'woo-product-excel-importer' ) );
			}
			$head  = array_merge( array_map( 'strval', (array) $data['header'] ), array( __( 'Problem', 'woo-product-excel-importer' ) ) );
			$rows  = array();
			$types = array_fill( 0, count( $head ), 'text' );
			foreach ( $data['rows'] as $r ) {
				if ( 'failed' === $r['result'] ) {
					$cells  = isset( $r['cells'] ) ? array_map( 'strval', (array) $r['cells'] ) : array();
					$cells  = array_pad( array_slice( $cells, 0, count( $head ) - 1 ), count( $head ) - 1, '' );
					$rows[] = array_merge( $cells, array( $r['message'] ) );
				}
			}
			nocache_headers();
			header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
			header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( strtolower( $e['ref'] ) . '-failed-rows.xlsx' ) . '"' );
			WPFactory_WC_PEX_Export::write(
				array(
					'head'  => $head,
					'types' => $types,
					'rows'  => $rows,
				),
				'xlsx',
				'php://output'
			);
			exit;
		}

		/**
		 * Daily clean-up: entries and their rows after 30 days.
		 */
		public static function clean() {
			$keep = array();
			foreach ( (array) get_option( self::OPTION, array() ) as $e ) {
				if ( is_array( $e ) && (int) $e['ended'] > time() - self::DAYS * DAY_IN_SECONDS ) {
					$keep[] = $e;
				} elseif ( is_array( $e ) ) {
					wp_delete_file( self::entry_file( $e['ref'] ) );
				}
			}
			update_option( self::OPTION, $keep, false );
		}
	}

endif;
