<?php
/**
 * Product Import Export with Excel & CSV for WooCommerce - Export with the import's columns.
 *
 * Writes every record of a data type with the same columns the import reads (headers are the field names the column
 * matching knows), so an exported file imports back unchanged: products of the types the processor knows, image web
 * addresses, category paths, attributes; categories and tags. Column groups that no exported record uses (attribute
 * groups) are left out.
 *
 * Exports are built on the server in the background (Action Scheduler, and a slice on each progress check while the
 * screen watches), in batches, so a large store never times out and no table is drawn in the page. Filters per data
 * type: products status, type, category. The file is xlsx or csv, named after the store, the data type and the date, and kept a day.
 * AJAX: wpfactory_wc_pex_export_start (pex_kind, format, filters[]), wpfactory_wc_pex_export_status (job);
 * download: admin-post.php?action=wpfactory_wc_pex_export_file&job=... The one-request download
 * admin-post.php?action=wpfactory_wc_pex_export&kind=...&format=xlsx|csv[&passwords=1] stays for small exports.
 * The same files ship in the Pro plugin (qa/sync-engine.py).
 *
 * @author  WPFactory
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPFactory_WC_PEX_Export' ) ) :

	class WPFactory_WC_PEX_Export {

		/**
		 * One-request download action and nonce.
		 */
		const ACTION = 'wpfactory_wc_pex_export';

		/**
		 * Background export: scheduled action, file download action, option prefix, lock prefix.
		 */
		const HOOK   = 'wpfactory_wc_pex_export_tick';
		const FILE   = 'wpfactory_wc_pex_export_file';
		const PREFIX = 'pex_export_';
		const LOCK   = 'pex_export_lock_';

		/**
		 * Records per slice, at most, and seconds per slice.
		 */
		const BATCH   = 300;
		const SECONDS = 15;

		/**
		 * Hooks.
		 */
		public static function init() {
			add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'download' ) );
			add_action( 'admin_post_' . self::FILE, array( __CLASS__, 'download_file' ) );
			add_action( 'wp_ajax_wpfactory_wc_pex_export_start', array( __CLASS__, 'ajax_start' ) );
			add_action( 'wp_ajax_wpfactory_wc_pex_export_status', array( __CLASS__, 'ajax_status' ) );
			add_action( 'wp_ajax_wpfactory_wc_pex_export_list', array( __CLASS__, 'ajax_list' ) );
			add_action( self::HOOK, array( __CLASS__, 'tick' ) );
			add_action( 'wpfactory_wc_pex_clean_uploads', array( __CLASS__, 'clean' ) );
		}

		/**
		 * Filters from a request, kept to what each data type knows.
		 *
		 * @param string $kind Data type.
		 * @param mixed  $raw  filters[] from the request.
		 * @return array
		 */
		public static function args( $kind, $raw ) {
			$raw   = is_array( $raw ) ? wp_unslash( $raw ) : array();
			$split = function ( $key ) use ( $raw ) {
				if ( ! isset( $raw[ $key ] ) ) {
					return array();
				}
				// The export screen sends "a,b,c"; schedules and other callers send a list.
				return is_array( $raw[ $key ] ) ? $raw[ $key ] : explode( ',', (string) $raw[ $key ] );
			};
			$list  = function ( $key ) use ( $split ) {
				return array_values( array_filter( array_map( 'sanitize_key', $split( $key ) ) ) );
			};
			$date = function ( $key ) use ( $raw ) {
				$v = isset( $raw[ $key ] ) ? sanitize_text_field( (string) $raw[ $key ] ) : '';
				return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : '';
			};
			switch ( $kind ) {
				case 'products':
					$out = array(
						'status'   => $list( 'status' ),
						'type'     => $list( 'type' ),
						'category' => array_values( array_filter( array_map( 'absint', $split( 'category' ) ) ) ),
					);
					break;
				default:
					$out = array( 'status' => $list( 'status' ) );
			}
			return array_filter( $out );
		}

		/**
		 * The export of a data type in one go: column keys, header row and value rows (text).
		 *
		 * @param string $kind Data type.
		 * @param array  $args Filters.
		 * @return array|null keys, head, types, rows; null when the data type has no export.
		 */
		public static function table( $kind, $args = array() ) {
			$proc = WPFactory_WC_PEX_Engine::processor( $kind );
			if ( ! $proc ) {
				return null;
			}
			$ids  = $proc->record_ids( $args );
			$keys = $proc->export_fields( array() ); // After record_ids(): it sets options such as password hashes.
			$rows = array();
			foreach ( $ids as $id ) {
				$record = $proc->record( $id );
				if ( $record ) {
					foreach ( $proc->export_rows( $record, $keys ) as $line ) {
						$rows[] = array_map( 'strval', $line );
					}
				}
			}
			return self::finish( $proc, $keys, $rows );
		}

		/**
		 * Header and types for the columns, without the optional column groups no row uses.
		 *
		 * @param WPFactory_WC_PEX_Processor $proc Processor.
		 * @param array                        $keys Column keys.
		 * @param array                        $rows Rows in column order.
		 * @return array keys, head, types, rows
		 */
		public static function finish( $proc, $keys, $rows ) {
			$drop = array();
			foreach ( $proc->export_optional() as $group ) {
				$cols = array_keys( array_intersect( $keys, (array) $group ) );
				$used = false;
				foreach ( $rows as $row ) {
					foreach ( $cols as $c ) {
						if ( isset( $row[ $c ] ) && '' !== (string) $row[ $c ] ) {
							$used = true;
							break 2;
						}
					}
				}
				if ( ! $used ) {
					$drop = array_merge( $drop, $cols );
				}
			}
			if ( $drop ) {
				$flip = array_flip( $drop );
				$keys = array_values( array_diff_key( $keys, $flip ) );
				foreach ( $rows as $i => $row ) {
					$rows[ $i ] = array_values( array_diff_key( $row, $flip ) );
				}
			}
			$fields = $proc->fields();
			$head   = array();
			$types  = array();
			foreach ( $keys as $key ) {
				$head[]  = isset( $fields[ $key ]['label'] ) ? $fields[ $key ]['label'] : $key;
				$types[] = isset( $fields[ $key ]['type'] ) ? $fields[ $key ]['type'] : 'text';
			}
			return array(
				'keys'  => $keys,
				'head'  => $head,
				'types' => $types,
				'rows'  => $rows,
			);
		}

		/**
		 * Download address of a one-request export.
		 *
		 * @param string $kind   Data type.
		 * @param string $format xlsx or csv.
		 * @return string
		 */
		public static function url( $kind, $format = 'xlsx' ) {
			return add_query_arg(
				array(
					'action'   => self::ACTION,
					'kind'     => $kind,
					'format'   => $format,
					'_wpnonce' => wp_create_nonce( self::ACTION ),
				),
				admin_url( 'admin-post.php' )
			);
		}

		/**
		 * Writes a table as .xlsx or .csv. Numbers stay numbers; every other cell is written as text, so a SKU such as
		 * 00123 or a long barcode keeps every digit and a cell that starts with = is not a formula.
		 *
		 * @param array  $table  From table() or finish().
		 * @param string $format xlsx or csv.
		 * @param string $path   File path, or php://output.
		 */
		public static function write( $table, $format, $path ) {
			if ( has_action( 'wpfactory_wc_pex_write_' . $format ) ) {
				/**
				 * Writes an export in a format of an extension (Pro: xml).
				 *
				 * @param array  $table Table (keys, head, types, rows).
				 * @param string $path  File path or php://output.
				 */
				do_action( 'wpfactory_wc_pex_write_' . $format, $table, $path );
				return;
			}
			$book_class = WPFactory_WC_PEX_Uploads::sheet_class( 'Spreadsheet' );
			$book       = new $book_class();
			self::fill( $book->getActiveSheet(), $table );
			if ( 'csv' === $format ) {
				$writer_class = WPFactory_WC_PEX_Uploads::sheet_class( 'Writer\\Csv' );
				$writer       = new $writer_class( $book );
				$writer->setUseBOM( true );
			} else {
				$writer_class = WPFactory_WC_PEX_Uploads::sheet_class( 'Writer\\Xlsx' );
				$writer       = new $writer_class( $book );
			}
			$writer->save( $path );
			$book->disconnectWorksheets();
		}

		/**
		 * Writes a table into a sheet (header row, then the rows; numbers as numbers, the rest as text).
		 *
		 * @param object $sheet Sheet (a PhpSpreadsheet Worksheet).
		 * @param array  $table Table (head, types, rows).
		 */
		public static function fill( $sheet, $table ) {
			$coordinate = WPFactory_WC_PEX_Uploads::sheet_class( 'Cell\\Coordinate' );
			$type       = WPFactory_WC_PEX_Uploads::sheet_class( 'Cell\\DataType' );
			$as_text    = constant( $type . '::TYPE_STRING' );
			$as_number  = constant( $type . '::TYPE_NUMERIC' );
			foreach ( $table['head'] as $c => $label ) {
				$sheet->setCellValueExplicit( $coordinate::stringFromColumnIndex( $c + 1 ) . '1', (string) $label, $as_text );
			}
			foreach ( $table['rows'] as $r => $line ) {
				foreach ( array_values( $line ) as $c => $value ) {
					if ( '' === $value ) {
						continue;
					}
					$cell    = $coordinate::stringFromColumnIndex( $c + 1 ) . ( $r + 2 );
					$numeric = in_array( $table['types'][ $c ], array( 'int', 'decimal', 'price' ), true ) && is_numeric( $value ) && strlen( $value ) < 15;
					if ( $numeric ) {
						$sheet->setCellValueExplicit( $cell, (float) $value, $as_number );
					} else {
						$sheet->setCellValueExplicit( $cell, $value, $as_text );
					}
				}
			}
		}

		/**
		 * An export format: xlsx, csv, or one an extension adds (Pro: xml); xlsx when unknown.
		 *
		 * @param string $format Requested format.
		 * @return string
		 */
		public static function format( $format ) {
			/**
			 * Export formats.
			 *
			 * @param array $formats Formats.
			 */
			$formats = (array) apply_filters( 'wpfactory_wc_pex_export_formats', array( 'xlsx', 'csv' ) );
			return in_array( $format, $formats, true ) ? $format : 'xlsx';
		}

		/**
		 * File name of an export: store, data type, date.
		 *
		 * @param string $kind   Data type.
		 * @param string $format xlsx or csv.
		 * @return string
		 */
		public static function name( $kind, $format ) {
			return sanitize_file_name( sanitize_title( get_bloginfo( 'name' ) ) . '-' . $kind . '-' . wp_date( 'Y-m-d' ) . '.' . $format );
		}

		/**
		 * Sends download headers for a file name.
		 *
		 * @param string $name   File name.
		 * @param string $format xlsx or csv.
		 */
		private static function headers( $name, $format ) {
			nocache_headers();
			$types = array(
				'csv'  => 'text/csv; charset=utf-8',
				'xml'  => 'application/xml; charset=utf-8',
				'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			);
			header( 'Content-Type: ' . ( isset( $types[ $format ] ) ? $types[ $format ] : $types['xlsx'] ) );
			header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		}

		/**
		 * Streams a one-request export.
		 */
		public static function download() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to export.', 'woo-product-excel-importer' ), 403 );
			}
			check_admin_referer( self::ACTION );
			$kind   = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : '';
			$format = self::format( isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : 'xlsx' );
			$table  = self::table( $kind, self::args( $kind, $_GET ) );
			if ( ! $table ) {
				wp_die( esc_html__( 'This kind of export is not available.', 'woo-product-excel-importer' ) );
			}
			self::headers( self::name( $kind, $format ), $format );
			self::write( $table, $format, 'php://output' );
			exit;
		}

		/**
		 * A background export, read fresh.
		 *
		 * @param string $id Job id.
		 * @return array|null
		 */
		public static function get( $id ) {
			if ( ! preg_match( '/^[a-z0-9]{32}$/', (string) $id ) ) {
				return null;
			}
			wp_cache_delete( self::PREFIX . $id, 'options' );
			$job = get_option( self::PREFIX . $id, null );
			return is_array( $job ) ? $job : null;
		}

		/**
		 * Saves a background export.
		 *
		 * @param array $job Job.
		 */
		private static function put( $job ) {
			$job['updated'] = time();
			update_option( self::PREFIX . $job['id'], $job, false );
		}

		/**
		 * Working file of a background export.
		 *
		 * @param string $id   Job id.
		 * @param string $what ids, rows, or the format of the finished file.
		 * @return string
		 */
		private static function path( $id, $what ) {
			return WPFactory_WC_PEX_Uploads::dir() . '/export-' . $id . '.' . $what;
		}

		/**
		 * Starts a background export; returns the job.
		 *
		 * @param string $kind   Data type.
		 * @param string $format xlsx or csv.
		 * @param array  $args   Filters from args().
		 * @param array  $extra  Extra job keys (for extensions).
		 * @return array|WP_Error
		 */
		public static function start( $kind, $format, $args, $extra = array() ) {
			$proc = WPFactory_WC_PEX_Engine::processor( $kind );
			if ( ! $proc ) {
				return new WP_Error( 'pex_export', __( 'This kind of export is not available.', 'woo-product-excel-importer' ) );
			}
			$format = self::format( $format );
			$ids    = array_values( array_map( 'intval', $proc->record_ids( $args ) ) );
			$id     = WPFactory_WC_PEX_Uploads::token();
			file_put_contents( self::path( $id, 'ids' ), wp_json_encode( $ids ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( self::path( $id, 'rows' ), '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$job = array(
				'id'      => $id,
				'kind'    => $kind,
				'format'  => $format,
				'args'    => $args,
				'keys'    => $proc->export_fields( array() ),
				'user'    => get_current_user_id(),
				'total'   => count( $ids ),
				'done'    => 0,
				'rows'    => 0,
				'state'   => 'running',
				'started' => time(),
				'name'    => self::name( $kind, $format ),
			);
			$job = array_merge( $extra, $job ); // Extra keys for extensions (Pro: the schedule that started it).
			self::put( $job );
			self::schedule( $id );
			return $job;
		}

		/**
		 * Schedules the next slice of a background export.
		 *
		 * @param string $id Job id.
		 */
		private static function schedule( $id ) {
			if ( function_exists( 'as_enqueue_async_action' ) && ! as_has_scheduled_action( self::HOOK, array( $id ), WPFactory_WC_PEX_Jobs::GROUP ) ) {
				as_enqueue_async_action( self::HOOK, array( $id ), WPFactory_WC_PEX_Jobs::GROUP );
			}
		}

		/**
		 * Scheduled slice.
		 *
		 * @param string $id Job id.
		 */
		public static function tick( $id ) {
			self::slice( $id );
			$job = self::get( $id );
			if ( $job && 'running' === $job['state'] ) {
				self::schedule( $id );
			}
		}

		/**
		 * Exports records of a job for a few seconds; writes the file after the last one.
		 *
		 * @param string $id Job id.
		 */
		public static function slice( $id ) {
			$job = self::get( $id );
			if ( ! $job || 'running' !== $job['state'] ) {
				return;
			}
			$lock = self::LOCK . $id;
			if ( ! add_option( $lock, time(), '', false ) ) {
				wp_cache_delete( $lock, 'options' );
				if ( (int) get_option( $lock ) > time() - 120 ) {
					return; // Another runner is on this export.
				}
				update_option( $lock, time(), false );
			}
			$user = get_current_user_id();
			wp_set_current_user( (int) $job['user'] );
			try {
				$proc  = WPFactory_WC_PEX_Engine::processor( $job['kind'] );
				$ids   = json_decode( (string) file_get_contents( self::path( $id, 'ids' ) ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$start = microtime( true );
				if ( ! $proc || ! is_array( $ids ) ) {
					$job['state'] = 'failed';
					self::put( $job );
					return;
				}
				$proc->export_options( $job['args'] ); // Options such as password hashes.
				$out = '';
				$n   = 0;
				while ( $job['done'] < $job['total'] && $n < self::BATCH && microtime( true ) - $start < self::SECONDS ) {
					$record = $proc->record( $ids[ $job['done'] ] );
					if ( $record ) {
						foreach ( $proc->export_rows( $record, $job['keys'] ) as $line ) {
							$out .= wp_json_encode( array_map( 'strval', $line ) ) . "\n";
							++$job['rows'];
						}
					}
					++$job['done'];
					++$n;
				}
				file_put_contents( self::path( $id, 'rows' ), $out, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				if ( $job['done'] >= $job['total'] ) {
					$rows = array();
					$fh   = fopen( self::path( $id, 'rows' ), 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
					while ( $fh && ! feof( $fh ) ) {
						$row = json_decode( (string) fgets( $fh ), true );
						if ( is_array( $row ) ) {
							$rows[] = $row;
						}
					}
					if ( $fh ) {
						fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					}
					self::write( self::finish( $proc, $job['keys'], $rows ), $job['format'], self::path( $id, $job['format'] ) );
					wp_delete_file( self::path( $id, 'ids' ) );
					wp_delete_file( self::path( $id, 'rows' ) );
					$job['state'] = 'done';
					self::put( $job );
					/**
					 * A background export is written (Pro schedules deliver it).
					 *
					 * @param array  $job  Job.
					 * @param string $file The written file.
					 */
					do_action( 'wpfactory_wc_pex_export_done', $job, self::path( $id, $job['format'] ) );
				}
				self::put( $job );
			} catch ( \Throwable $e ) {
				$job['state']   = 'failed';
				$job['message'] = $e->getMessage();
				self::put( $job );
			} finally {
				wp_set_current_user( $user );
				delete_option( $lock );
			}
		}

		/**
		 * What a screen needs to show an export.
		 *
		 * @param array $job Job.
		 * @return array
		 */
		public static function view( $job ) {
			$out = array(
				'job'     => $job['id'],
				'kind'    => $job['kind'],
				'state'   => $job['state'],
				'done'    => (int) $job['done'],
				'total'   => (int) $job['total'],
				'rows'    => (int) $job['rows'],
				'name'    => $job['name'],
				'message' => isset( $job['message'] ) ? $job['message'] : '',
			);
			if ( 'done' === $job['state'] ) {
				$out['url'] = add_query_arg(
					array(
						'action'   => self::FILE,
						'job'      => $job['id'],
						'_wpnonce' => wp_create_nonce( self::FILE ),
					),
					admin_url( 'admin-post.php' )
				);
			}
			return $out;
		}

		/**
		 * AJAX: start a background export.
		 */
		public static function ajax_start() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to export.', 'woo-product-excel-importer' ) ), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			$kind = isset( $_POST['pex_kind'] ) ? sanitize_key( wp_unslash( $_POST['pex_kind'] ) ) : '';
			$job  = self::start( $kind, isset( $_POST['format'] ) ? sanitize_key( wp_unslash( $_POST['format'] ) ) : 'xlsx', self::args( $kind, isset( $_POST['filters'] ) ? $_POST['filters'] : array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- unslashed and sanitized per filter in args().
			if ( is_wp_error( $job ) ) {
				wp_send_json_error( array( 'message' => $job->get_error_message() ) );
			}
			wp_send_json_success( self::view( $job ) );
		}

		/**
		 * A background export of the current user, or an error answer.
		 *
		 * @param string $id Job id.
		 * @return array
		 */
		private static function own( $id ) {
			$job = self::get( $id );
			if ( ! $job || ( (int) $job['user'] !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) ) {
				wp_send_json_error( array( 'message' => __( 'This export was not found.', 'woo-product-excel-importer' ) ), 404 );
			}
			return $job;
		}

		/**
		 * AJAX: progress of a background export; while the screen watches, each check also exports a slice.
		 */
		public static function ajax_status() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array(), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			$job = self::own( isset( $_POST['job'] ) ? sanitize_key( wp_unslash( $_POST['job'] ) ) : '' );
			if ( 'running' === $job['state'] ) {
				self::slice( $job['id'] );
				$job = self::get( $job['id'] );
			}
			wp_send_json_success( self::view( $job ) );
		}

		/**
		 * AJAX: the current user's exports of the last day, and scheduled exports kept on the server, newest first.
		 */
		public static function ajax_list() {
			global $wpdb;
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array(), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			$out   = array();
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( $names as $name ) {
				$job = self::get( substr( $name, strlen( self::PREFIX ) ) );
				$mine = $job && ( (int) $job['user'] === get_current_user_id() || ( ! empty( $job['schedule'] ) && current_user_can( 'manage_options' ) ) );
				if ( $mine && ( empty( $job['schedule'] ) || self::kept( $job ) ) ) {
					$out[] = self::view( $job ) + array( 'started' => (int) $job['started'] );
				}
			}
			usort(
				$out,
				function ( $a, $b ) {
					return $b['started'] - $a['started'];
				}
			);
			wp_send_json_success( array_slice( $out, 0, 10 ) );
		}

		/**
		 * Streams a finished background export.
		 */
		public static function download_file() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to export.', 'woo-product-excel-importer' ), 403 );
			}
			check_admin_referer( self::FILE );
			$job  = self::get( isset( $_GET['job'] ) ? sanitize_key( wp_unslash( $_GET['job'] ) ) : '' );
			$path = $job ? self::path( $job['id'], $job['format'] ) : '';
			if ( ! $job || 'done' !== $job['state'] || ( (int) $job['user'] !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) || ! file_exists( $path ) ) {
				wp_die( esc_html__( 'This export is no longer on the server. Export again.', 'woo-product-excel-importer' ) );
			}
			self::headers( $job['name'], $job['format'] );
			header( 'Content-Length: ' . filesize( $path ) );
			readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
			exit;
		}

		/**
		 * Whether a finished export is kept on the server for a week (Pro: scheduled exports set to stay here).
		 *
		 * @param array $job Export job.
		 * @return bool
		 */
		private static function kept( $job ) {
			/**
			 * Whether an export is kept for 7 days and listed on the export screen.
			 *
			 * @param bool  $kept Kept.
			 * @param array $job  Export job.
			 */
			return (bool) apply_filters( 'wpfactory_wc_pex_export_kept', false, $job );
		}

		/**
		 * Daily clean-up: export files and jobs after a day (kept exports after 7 days).
		 */
		public static function clean() {
			global $wpdb;
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$keep  = array();
			foreach ( $names as $name ) {
				$job = self::get( substr( $name, strlen( self::PREFIX ) ) );
				if ( ! $job ) {
					continue;
				}
				$age = self::kept( $job ) ? 7 * DAY_IN_SECONDS : DAY_IN_SECONDS;
				if ( (int) $job['updated'] < time() - $age ) {
					foreach ( array( 'ids', 'rows', 'xlsx', 'csv', 'xml' ) as $what ) {
						wp_delete_file( self::path( $job['id'], $what ) );
					}
					delete_option( $name );
				} elseif ( DAY_IN_SECONDS < $age ) {
					$keep[ $job['id'] ] = true;
				}
			}
			foreach ( (array) glob( WPFactory_WC_PEX_Uploads::dir() . '/export-*.*' ) as $f ) {
				$id = preg_replace( '/^export-|\.[a-z]+$/', '', basename( (string) $f ) );
				if ( is_file( $f ) && ! isset( $keep[ $id ] ) && filemtime( $f ) < time() - DAY_IN_SECONDS ) {
					wp_delete_file( $f );
				}
			}
		}
	}

endif;
