<?php
/**
 * Product Import Export with Excel & CSV for WooCommerce - Imports that keep running after the merchant leaves the page.
 *
 * The import screen starts a job with the same request it sends for a row. The job then sends every row to the same
 * row handler on the server: in short slices while the screen is open (each progress check runs one), and through
 * WooCommerce's Action Scheduler when nobody watches. A lock keeps two runners apart. Each row runs in a database
 * transaction, so a row that fails leaves nothing half saved in the database. A row that stops the server twice is
 * skipped and reported, so a job never repeats the same row forever. The rows are imported exactly as the screen
 * imports them; only who sends them changes. The same class ships in the Pro plugin.
 *
 * @author  WPFactory
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPFactory_WC_PEX_Jobs' ) ) :

	class WPFactory_WC_PEX_Jobs {

		/**
		 * True while the runner imports a row (the row handler then skips the browser nonce and returns instead of
		 * ending the request).
		 *
		 * @var bool
		 */
		public static $active = false;

		/**
		 * Result of the last row from the import engine (WPFactory_WC_PEX_Engine), when the handler is the engine.
		 *
		 * @var array|null
		 */
		public static $result = null;

		/**
		 * Row handlers by AJAX action, filled by the plugin: action => array( callable, kind, total field ).
		 *
		 * @var array
		 */
		public static $handlers = array();

		/**
		 * Seconds of rows per progress check, and per scheduled run.
		 */
		const SLICE_POLL = 8;
		const SLICE_RUN  = 20;

		/**
		 * Scheduled action and its group.
		 */
		const HOOK  = 'wpfactory_wc_pex_job_tick';
		const GROUP = 'wpfactory-pex';

		/**
		 * Prefix of the options that hold jobs, and of their locks.
		 */
		const PREFIX = 'pex_job_';
		const LOCK   = 'pex_job_lock_';

		/**
		 * A row that stops the server this many times is skipped.
		 */
		const MAX_TRIES = 2;

		/**
		 * Hooks.
		 */
		public static function init() {
			add_action( self::HOOK, array( __CLASS__, 'tick' ) );
			add_action( 'wp_ajax_wpfactory_wc_pex_job_start', array( __CLASS__, 'ajax_start' ) );
			add_action( 'wp_ajax_wpfactory_wc_pex_job_status', array( __CLASS__, 'ajax_status' ) );
			add_action( 'wp_ajax_wpfactory_wc_pex_job_control', array( __CLASS__, 'ajax_control' ) );
			add_action( 'wpfactory_wc_pex_clean_uploads', array( __CLASS__, 'clean' ) );
		}

		/**
		 * Registers a row handler.
		 *
		 * @param string   $action      AJAX action the screen sends for a row.
		 * @param callable $callback    Row handler.
		 * @param string   $kind        products or terms
		 * @param string   $total_field Form field with the number of rows (importfinalupload...).
		 */
		public static function register( $action, $callback, $kind, $total_field ) {
			self::$handlers[ $action ] = array( $callback, $kind, $total_field );
		}

		/**
		 * The capability for every screen and action of the plugin (default manage_woocommerce, as the menu).
		 *
		 * @return string
		 */
		public static function capability() {
			/**
			 * The capability for the plugin's screens, imports and exports (besides the plugin's own capability).
			 *
			 * @param string $capability Capability (default manage_woocommerce).
			 */
			return (string) apply_filters( 'wpfactory_wc_pex_capability', 'manage_woocommerce' );
		}

		/**
		 * Who may import and export (the screens, the row handlers and the menu check the same): the capability above,
		 * or the plugin's own capability (wpeieWoo in free, wpeiePro in Pro, given to the roles chosen in 12.x).
		 */
		public static function allowed() {
			return current_user_can( self::capability() ) || ( defined( 'WPFACTORY_WC_PEX_LEGACY_CAP' ) && current_user_can( WPFACTORY_WC_PEX_LEGACY_CAP ) );
		}

		/**
		 * The capability the menu item asks for: one the current user has, so every allowed user sees the menu.
		 *
		 * @return string
		 */
		public static function menu_capability() {
			if ( defined( 'WPFACTORY_WC_PEX_LEGACY_CAP' ) && current_user_can( WPFACTORY_WC_PEX_LEGACY_CAP ) ) {
				return WPFACTORY_WC_PEX_LEGACY_CAP;
			}
			return self::capability();
		}

		/**
		 * A job, read fresh from the database (another request may have paused it).
		 *
		 * @param string $token Upload token.
		 * @return array|null
		 */
		public static function get_job( $token ) {
			if ( ! preg_match( '/^[a-z0-9]{32}$/', (string) $token ) ) {
				return null;
			}
			wp_cache_delete( self::PREFIX . $token, 'options' );
			$job = get_option( self::PREFIX . $token, null );
			return is_array( $job ) ? $job : null;
		}

		/**
		 * Saves a job.
		 *
		 * @param array $job Job.
		 */
		private static function put_job( $job ) {
			$job['updated'] = time();
			update_option( self::PREFIX . $job['token'], $job, false );
		}

		/**
		 * What a screen needs to show a job.
		 *
		 * @param array $job Job.
		 * @return array
		 */
		public static function view( $job ) {
			return array(
				'token'   => $job['token'],
				'kind'    => $job['kind'],
				'file'    => $job['file'],
				'total'   => (int) $job['total'] - 1,
				'done'    => (int) $job['done'],
				'counts'  => $job['counts'],
				'state'   => $job['state'],
				'last'    => $job['last'],
				'started' => (int) $job['started'],
				'updated' => isset( $job['updated'] ) ? (int) $job['updated'] : 0,
			);
		}

		/**
		 * Jobs of the current user that are still running or paused, newest first.
		 *
		 * @return array
		 */
		public static function open_jobs() {
			$out = array();
			foreach ( self::all_tokens() as $token ) {
				$job = self::get_job( $token );
				if ( $job && in_array( $job['state'], array( 'running', 'paused' ), true ) && (int) $job['user'] === get_current_user_id() ) {
					$out[] = self::view( $job );
				}
			}
			usort(
				$out,
				function ( $x, $y ) {
					return $y['started'] - $x['started'];
				}
			);
			return $out;
		}

		/**
		 * Tokens of every stored job.
		 *
		 * @return array
		 */
		public static function all_tokens() {
			global $wpdb;
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$out   = array();
			foreach ( (array) $names as $name ) {
				$token = substr( $name, strlen( self::PREFIX ) );
				if ( preg_match( '/^[a-z0-9]{32}$/', $token ) ) {
					$out[] = $token;
				}
			}
			return $out;
		}

		/**
		 * Asks for a run through Action Scheduler (WooCommerce), else WP-Cron, unless one is already waiting. A run
		 * that is in progress does not count, so a run can queue the next one.
		 *
		 * @param string $token Upload token.
		 * @param int    $delay Seconds from now.
		 */
		public static function schedule( $token, $delay = 0 ) {
			if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_get_scheduled_actions' ) ) {
				$waiting = as_get_scheduled_actions(
					array(
						'hook'     => self::HOOK,
						'args'     => array( $token ),
						'group'    => self::GROUP,
						'status'   => ActionScheduler_Store::STATUS_PENDING,
						'per_page' => 1,
					),
					'ids'
				);
				if ( ! $waiting ) {
					as_schedule_single_action( time() + $delay, self::HOOK, array( $token ), self::GROUP );
				}
				return;
			}
			if ( ! wp_next_scheduled( self::HOOK, array( $token ) ) ) {
				wp_schedule_single_event( time() + $delay, self::HOOK, array( $token ) );
			}
		}

		/**
		 * Removes the waiting runs of a job.
		 *
		 * @param string $token Upload token.
		 */
		public static function unschedule( $token ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::HOOK, array( $token ), self::GROUP );
			}
			wp_clear_scheduled_hook( self::HOOK, array( $token ) );
		}

		/**
		 * Scheduled run: a slice of rows, then the next run while the job is running. A later run is queued first, so
		 * the job goes on even if this run is stopped by the server.
		 *
		 * @param string $token Upload token.
		 */
		public static function tick( $token ) {
			/**
			 * Seconds of rows per slice ('run' for scheduled runs, 'poll' for the screen's progress checks).
			 *
			 * @param int    $seconds Seconds.
			 * @param string $kind    run or poll.
			 */
			self::schedule( $token, 90 );
			$ran = self::run_slice( $token, (int) apply_filters( 'wpfactory_wc_pex_job_slice', self::SLICE_RUN, 'run' ) );
			self::unschedule( $token );
			$job = self::get_job( $token );
			if ( $job && 'running' === $job['state'] ) {
				self::schedule( $token, $ran ? 0 : 60 ); // Another runner holds the job: look again in a minute.
			}
		}

		/**
		 * Imports rows of a job for a few seconds, one row at a time through its row handler.
		 *
		 * @param string $token   Upload token.
		 * @param int    $seconds Time for this slice.
		 * @return bool False when another runner holds the job.
		 */
		public static function run_slice( $token, $seconds ) {
			global $wpdb;
			$lock = self::LOCK . $token;
			if ( ! add_option( $lock, time(), '', false ) ) {
				wp_cache_delete( $lock, 'options' );
				if ( (int) get_option( $lock ) > time() - 120 ) {
					return false; // Another runner is on this job.
				}
				update_option( $lock, time(), false );
			}
			$job = self::get_job( $token );
			if ( ! $job || 'running' !== $job['state'] || ! isset( self::$handlers[ $job['action'] ] ) ) {
				delete_option( $lock );
				return true;
			}
			$handler = self::$handlers[ $job['action'] ][0];
			require_once ABSPATH . 'wp-admin/includes/post.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$user  = get_current_user_id();
			$post  = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$req   = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$start = microtime( true );
			wp_set_current_user( (int) $job['user'] );
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( $seconds + 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- a background slice needs its seconds plus a margin; hosts that forbid it keep their limit.
			}
			self::$active = true;
			try {
				while ( $job['next'] <= $job['total'] && microtime( true ) - $start < $seconds ) {
					$row = (int) $job['next'];
					// A row that stopped the server before (no result was saved) is tried again, then skipped.
					$job['tries'] = ( isset( $job['current'] ) && (int) $job['current'] === $row ) ? (int) $job['tries'] + 1 : 1;
					$job['current'] = $row;
					if ( $job['tries'] > self::MAX_TRIES ) {
						$html = "<p class='error'>" . esc_html__( 'This row stopped the import on the server and was skipped.', 'woo-product-excel-importer' ) . '</p>';
					} else {
						self::put_job( $job );
						$_POST    = array_merge( $job['request'], array( 'start' => (string) $row ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
						$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- the job's own stored request, checked when the job started.
						ob_start();
						/**
						 * Whether each row runs in a database transaction (default true).
						 *
						 * @param bool $use Use a transaction.
						 */
						$transaction = (bool) apply_filters( 'wpfactory_wc_pex_row_transaction', true );
						if ( $transaction ) {
							$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- a fixed transaction statement.
						}
						self::$result = null;
						try {
							call_user_func( $handler );
							if ( $transaction ) {
								$failed = is_array( self::$result ) && 'failed' === self::$result['result'];
								$wpdb->query( $failed ? 'ROLLBACK' : 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- a fixed transaction statement.
							}
						} catch ( \Throwable $e ) {
							if ( $transaction ) {
								$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- a fixed transaction statement.
							}
							echo "<p class='error'>" . esc_html( $e->getMessage() ) . '</p>';
						}
						$html = (string) ob_get_clean();
					}
					if ( is_array( self::$result ) ) {
						$result = array(
							'row'    => $row,
							'result' => self::$result['result'],
							'text'   => mb_substr( trim( self::$result['label'] . ' ' . self::$result['message'] ), 0, 200 ),
						);
						if ( ! empty( self::$result['missing'] ) ) {
							$html = WPFactory_WC_PEX_Uploads::missing();
						}
						self::$result = null;
					} else {
						$result = self::row_result( $row, $html );
					}
					$job['counts'][ $result['result'] ] = ( isset( $job['counts'][ $result['result'] ] ) ? $job['counts'][ $result['result'] ] : 0 ) + 1;
					$job['last'][] = $result;
					$job['last']   = array_slice( $job['last'], -8 );
					$job['next']   = $row + 1;
					$job['done']   = $row - 1;
					unset( $job['current'], $job['tries'] );
					if ( false !== strpos( $html, WPFactory_WC_PEX_Uploads::missing() ) ) {
						$job['state'] = 'failed'; // The uploaded sheet is gone: nothing more can be imported.
					} elseif ( $job['next'] > $job['total'] ) {
						$job['state'] = 'done';
					}
					$fresh = self::get_job( $token );
					if ( $fresh && 'running' !== $fresh['state'] && 'running' === $job['state'] ) {
						$job['state'] = $fresh['state']; // Paused or stopped from the screen meanwhile.
					}
					self::put_job( $job );
					if ( in_array( $job['state'], array( 'done', 'failed' ), true ) ) {
						self::ended( $job );
					}
					if ( 'running' !== $job['state'] ) {
						break;
					}
				}
			} finally {
				self::$active = false;
				$_POST        = $post; // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$_REQUEST     = $req; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				wp_set_current_user( $user );
				delete_option( $lock );
			}
			return true;
		}

		/**
		 * Result of one row from what its handler printed.
		 *
		 * @param int    $row  Row number in the sheet.
		 * @param string $html What the handler printed.
		 * @return array { row, result: ok|notice|failed, text }
		 */
		private static function row_result( $row, $html ) {
			$result = 'ok';
			if ( preg_match( "/class=['\"][^'\"]*\\berror\\b/", $html ) || '' === trim( wp_strip_all_tags( $html ) ) ) {
				$result = 'failed';
			} elseif ( preg_match( "/class=['\"][^'\"]*\\bwarning\\b/", $html ) && ! preg_match( "/class=['\"][^'\"]*\\bsuccess\\b/", $html ) ) {
				$result = 'notice';
			}
			// The handler's progress line ("3 / 140 Please dont close this page...") is not part of the row's result.
			$html = preg_replace( "#<div class='(importMessage|importMessageSussess)'>.*$#s", '', $html );
			return array(
				'row'    => $row,
				'result' => $result,
				'text'   => mb_substr( trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ) ), 0, 200 ),
			);
		}

		/**
		 * AJAX: start a job with the row request of the screen (its mapping and options), checked like a row request.
		 */
		public static function ajax_start() {
			if ( ! self::allowed() ) {
				wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to import.', 'woo-product-excel-importer' ) ), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			// Kept as WordPress hands it to the row handler (slashed): the rows run exactly as when the screen sends them.
			$job = self::start_job( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value is sanitized where the row handler uses it.
			if ( is_wp_error( $job ) ) {
				wp_send_json_error( array( 'message' => $job->get_error_message() ) );
			}
			wp_send_json_success( self::view( $job ) );
		}

		/**
		 * Starts a job with a row request (as the screen sends it: row_action, the upload token, the mapping and
		 * options); also used by Pro's whole-store workbook. Returns the job, or a WP_Error with the reason.
		 *
		 * @param array $request Request fields (slashed, as in $_POST).
		 * @return array|WP_Error
		 */
		public static function start_job( $request ) {
			$action = isset( $request['row_action'] ) ? sanitize_key( wp_unslash( $request['row_action'] ) ) : '';
			$token  = isset( $request[ WPFactory_WC_PEX_Uploads::FIELD ] ) && preg_match( '/^[a-z0-9]{32}$/', (string) $request[ WPFactory_WC_PEX_Uploads::FIELD ] ) ? (string) $request[ WPFactory_WC_PEX_Uploads::FIELD ] : '';
			if ( ! isset( self::$handlers[ $action ] ) ) {
				return new WP_Error( 'pex_job', __( 'This kind of import cannot run in the background.', 'woo-product-excel-importer' ) );
			}
			list( , $kind, $total_field ) = self::$handlers[ $action ];
			if ( '*' === $kind ) {
				// The import engine handles every data type; the request names it.
				$kind = isset( $request['pex_kind'] ) ? sanitize_key( wp_unslash( $request['pex_kind'] ) ) : '';
				if ( ! class_exists( 'WPFactory_WC_PEX_Engine' ) || ! WPFactory_WC_PEX_Engine::processor( $kind ) ) {
					return new WP_Error( 'pex_job', __( 'This kind of import is not available.', 'woo-product-excel-importer' ) );
				}
			}
			$post  = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$_POST = $request; // Uploads::path() reads the token of the request.
			$path  = '' === $token ? '' : WPFactory_WC_PEX_Uploads::path( $kind );
			$_POST = $post;
			if ( '' === $path ) {
				return new WP_Error( 'pex_job', wp_strip_all_tags( WPFactory_WC_PEX_Uploads::missing() ) );
			}
			if ( class_exists( 'WPFactory_WC_PEX_Engine' ) && WPFactory_WC_PEX_Engine::ACTION === $action && empty( $request['pex_dry'] ) ) {
				// Nothing is saved until the file was checked with these settings and its problem rows are fixed or skipped.
				$why = WPFactory_WC_PEX_Engine::can_run( $kind, $token, $request );
				if ( '' !== $why ) {
					return new WP_Error( 'pex_job', $why );
				}
			}
			$existing = self::get_job( $token );
			if ( $existing && in_array( $existing['state'], array( 'running', 'paused' ), true ) ) {
				return $existing; // Started already (a second click).
			}
			unset( $request['action'], $request['row_action'], $request['secNonce'], $request['_wp_http_referer'], $request['start'] );
			$request['action'] = $action;
			$job               = array(
				'token'   => $token,
				'action'  => $action,
				'kind'    => $kind,
				'user'    => get_current_user_id(),
				'file'    => isset( $request['pex_file_name'] ) ? sanitize_file_name( wp_unslash( $request['pex_file_name'] ) ) : '',
				'total'   => isset( $request[ $total_field ] ) ? (int) $request[ $total_field ] : 0,
				'next'    => 2,
				'done'    => 0,
				'counts'  => array(
					'ok'     => 0,
					'notice' => 0,
					'failed' => 0,
				),
				'state'   => 'running',
				'started' => time(),
				'last'    => array(),
				'request' => $request,
			);
			self::put_job( $job );
			self::schedule( $token );
			return $job;
		}

		/**
		 * A job of the current user, or an error answer.
		 *
		 * @return array
		 */
		private static function own_job() {
			if ( ! self::allowed() ) {
				wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to import.', 'woo-product-excel-importer' ) ), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			$job = self::get_job( WPFactory_WC_PEX_Uploads::request_token() );
			if ( ! $job || ( (int) $job['user'] !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) ) {
				wp_send_json_error( array( 'message' => __( 'This import was not found.', 'woo-product-excel-importer' ) ), 404 );
			}
			return $job;
		}

		/**
		 * AJAX: progress of a job; while the screen watches, each check also imports a slice of rows.
		 */
		public static function ajax_status() {
			$job = self::own_job();
			if ( 'running' === $job['state'] ) {
				self::run_slice( $job['token'], (int) apply_filters( 'wpfactory_wc_pex_job_slice', self::SLICE_POLL, 'poll' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName -- documented in tick().
				$job = self::get_job( $job['token'] );
				if ( 'running' === $job['state'] ) {
					self::schedule( $job['token'] );
				}
			}
			wp_send_json_success( self::view( $job ) );
		}

		/**
		 * AJAX: pause, resume or stop a job.
		 */
		public static function ajax_control() {
			$job  = self::own_job();
			$want = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in own_job().
			if ( 'pause' === $want && 'running' === $job['state'] ) {
				$job['state'] = 'paused';
			} elseif ( 'resume' === $want && 'paused' === $job['state'] ) {
				$job['state'] = 'running';
			} elseif ( 'stop' === $want && in_array( $job['state'], array( 'running', 'paused' ), true ) ) {
				$job['state'] = 'stopped';
				self::unschedule( $job['token'] );
				self::ended( $job ); // Before the sheet goes: the history keeps the failed rows' cells.
				$path         = WPFactory_WC_PEX_Uploads::path( $job['kind'] );
				if ( '' !== $path ) {
					WPFactory_WC_PEX_Uploads::delete( $path );
				}
			}
			self::put_job( $job );
			if ( 'running' === $job['state'] ) {
				self::schedule( $job['token'] );
			}
			wp_send_json_success( self::view( $job ) );
		}

		/**
		 * Announces a job that ended (done, failed or stopped), once.
		 *
		 * @param array $job Job.
		 */
		private static function ended( $job ) {
			/**
			 * A background job ended (done, failed or stopped).
			 *
			 * @param array $job Job.
			 */
			do_action( 'wpfactory_wc_pex_job_end', $job );
		}

		/**
		 * Daily clean-up: finished jobs after two days, paused ones after two weeks (with their sheets).
		 */
		public static function clean() {
			foreach ( self::all_tokens() as $token ) {
				$job = self::get_job( $token );
				if ( ! $job ) {
					continue;
				}
				$age = time() - (int) $job['updated'];
				if ( ( in_array( $job['state'], array( 'done', 'stopped', 'failed' ), true ) && $age > 2 * DAY_IN_SECONDS ) || ( 'paused' === $job['state'] && $age > 14 * DAY_IN_SECONDS ) ) {
					delete_option( self::PREFIX . $token );
				}
			}
		}

		/**
		 * Whether a sheet belongs to a job that may still run (its file must stay).
		 *
		 * @param string $token Upload token.
		 */
		public static function keeps( $token ) {
			$job = self::get_job( $token );
			return $job && in_array( $job['state'], array( 'running', 'paused' ), true );
		}
	}

endif;
