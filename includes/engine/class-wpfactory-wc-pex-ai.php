<?php
/**
 * Product Import Export with Excel & CSV for WooCommerce - AI on WPFactory AI credits.
 *
 * Four helpers, paid with WPFactory AI credits (free monthly allowance, no API key), free and Pro alike:
 * - match columns: the columns the rules could not match get a field, "ignore" or a value rule;
 * - match values: statuses, categories and countries from another platform get the store's own (remembered per
 *   column, so the next file of the same kind is matched for free);
 * - explain problems: the check's problem rows explained in plain words, with a suggested fix;
 * - write missing product text: descriptions, short descriptions, image alt text, SEO title and description, as drafts
 *   the merchant applies (and can undo; undone within 30 minutes is refunded).
 * Nothing is sent until an administrator connects the site on the AI Credits screen. No personal data leaves the
 * site: for customer, order and subscription files only the column names and a shape computed here (email, date,
 * money...) are sent, never a cell; for other files up to 3 sample rows, without columns that look personal. AI never
 * writes to the store by itself: the merchant accepts, and the check still runs before anything is saved.
 * Filters: wpfactory_wc_pex_ai_complete (an answer instead of the service: tests, or another provider),
 * wpfactory_wc_pex_ai_personal_columns (more header words kept on the site). The same file ships in Pro.
 *
 * @author  WPFactory
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPFactory_WC_PEX_AI' ) ) :

	class WPFactory_WC_PEX_AI {

		/**
		 * Product id on the WPFactory AI server; models.
		 */
		const PRODUCT = 'product-excel';
		const FAST    = 'claude-haiku-5-5';
		const BETTER  = 'claude-sonnet-5-5';

		/**
		 * Options: AI uses (numbers only), remembered value matches, applied text kept for undo.
		 */
		const LOG    = 'wpfactory_wc_pex_ai_log';
		const VALUES = 'wpfactory_wc_pex_value_memory';
		const UNDO   = 'wpfactory_wc_pex_ai_undo';

		/**
		 * Data types whose cells never leave the site.
		 */
		const PERSONAL_KINDS = array( 'customers', 'orders', 'subscriptions' );

		/**
		 * Hooks.
		 */
		public static function init() {
			add_action( 'init', array( __CLASS__, 'register' ) );
			add_filter( 'wpfactory_wc_pex_cell', array( __CLASS__, 'remembered_value' ), 10, 3 );
			foreach ( array( 'status', 'columns', 'values', 'values_save', 'explain', 'text', 'text_apply', 'text_undo' ) as $a ) {
				add_action( 'wp_ajax_wpfactory_wc_pex_ai_' . $a, array( __CLASS__, 'ajax_' . $a ) );
			}
		}

		/**
		 * Registers the product with the WPFactory AI library (bundled; the newest copy on the site loads).
		 */
		public static function register() {
			if ( function_exists( 'wpfactory_ai' ) ) {
				wpfactory_ai()->register_product( self::product(), array( 'name' => __( 'Product Import Export', 'woo-product-excel-importer' ) ) );
			}
		}

		/**
		 * Product id on the WPFactory AI server ('product-excel'; a filter can point it at another registered product).
		 *
		 * @return string
		 */
		public static function product() {
			/**
			 * Product id on the WPFactory AI server.
			 *
			 * @param string $product Product id.
			 */
			return (string) apply_filters( 'wpfactory_wc_pex_ai_product', self::PRODUCT );
		}

		/**
		 * Whether the site is connected to WPFactory AI (or a test answer is set).
		 *
		 * @return bool
		 */
		public static function ready() {
			return has_filter( 'wpfactory_wc_pex_ai_complete' ) || ( function_exists( 'wpfactory_ai' ) && wpfactory_ai()->is_connected() );
		}

		/**
		 * Sends a request (Anthropic Messages body) and reads the forced tool's answer.
		 *
		 * @param array  $body Request body.
		 * @param string $task Task (map-columns, match-values, explain-problems, write-text).
		 * @return array|WP_Error array( input, credits, request_id )
		 */
		public static function complete( $body, $task ) {
			/**
			 * An answer instead of the WPFactory AI service (tests, or another provider): a Messages API reply array, or
			 * null to call the service.
			 *
			 * @param array|null $reply Reply.
			 * @param array      $body  Request body.
			 * @param string     $task  Task.
			 */
			$reply = apply_filters( 'wpfactory_wc_pex_ai_complete', null, $body, $task );
			if ( null === $reply ) {
				if ( ! function_exists( 'wpfactory_ai' ) ) {
					return new WP_Error( 'pex_ai', __( 'AI is not available on this site.', 'woo-product-excel-importer' ) );
				}
				$reply = wpfactory_ai()->call( self::product(), $body, array( 'task' => $task ) );
				if ( is_wp_error( $reply ) ) {
					return $reply; // The library's own plain message; nothing was charged.
				}
			}
			$input = null;
			foreach ( isset( $reply['message']['content'] ) ? (array) $reply['message']['content'] : array() as $block ) {
				if ( isset( $block['type'] ) && 'tool_use' === $block['type'] ) {
					$input = (array) $block['input'];
				}
			}
			$credits = isset( $reply['credits'] ) ? (int) $reply['credits'] : 0;
			$rid     = isset( $reply['request_id'] ) ? (string) $reply['request_id'] : '';
			if ( null === $input ) {
				if ( '' !== $rid && function_exists( 'wpfactory_ai' ) ) {
					wpfactory_ai()->refund( $rid ); // No usable answer: the credits come back.
				}
				return new WP_Error( 'pex_ai', __( 'The AI did not give a usable answer. Nothing was charged; try again.', 'woo-product-excel-importer' ) );
			}
			self::log( $task, $rid, $credits );
			return array(
				'input'      => $input,
				'credits'    => $credits,
				'request_id' => $rid,
			);
		}

		/**
		 * Keeps an AI use (numbers only, never the text sent).
		 *
		 * @param string $task    Task.
		 * @param string $rid     Request id.
		 * @param int    $credits Credits.
		 */
		private static function log( $task, $rid, $credits ) {
			$log   = (array) get_option( self::LOG, array() );
			$log[] = array(
				'task'       => $task,
				'request_id' => $rid,
				'credits'    => $credits,
				'at'         => time(),
				'user'       => get_current_user_id(),
			);
			update_option( self::LOG, array_slice( $log, -200 ), false );
		}

		/**
		 * A forced tool for a request.
		 *
		 * @param string $name   Tool name.
		 * @param string $desc   What it returns.
		 * @param array  $schema JSON schema of its input.
		 * @return array
		 */
		private static function tool( $name, $desc, $schema ) {
			return array(
				'tools'       => array(
					array(
						'name'         => $name,
						'description'  => $desc,
						'input_schema' => $schema,
					),
				),
				'tool_choice' => array(
					'type' => 'tool',
					'name' => $name,
				),
			);
		}

		/**
		 * Header words that keep a column on the site (personal data).
		 *
		 * @return array
		 */
		public static function personal_words() {
			/**
			 * Header words whose columns are never sent (more personal data).
			 *
			 * @param array $words Words.
			 */
			return (array) apply_filters( 'wpfactory_wc_pex_ai_personal_columns', array( 'email', 'mail', 'phone', 'tel', 'mobile', 'address', 'street', 'zip', 'postcode', 'postal', 'ip', 'note', 'password', 'pass', 'author', 'reviewer', 'customer', 'user', 'login', 'first name', 'last name', 'birth', 'iban', 'card', 'token' ) );
		}

		/**
		 * The shape of a column's values, computed on the site (the only thing sent for personal files).
		 *
		 * @param array $values Cells.
		 * @return string
		 */
		public static function shape( $values ) {
			$values = array_values( array_filter( array_map( 'strval', $values ), 'strlen' ) );
			if ( ! $values ) {
				return 'empty';
			}
			$votes = array();
			foreach ( array_slice( $values, 0, 30 ) as $v ) {
				$v = trim( $v );
				if ( is_email( $v ) ) {
					$s = 'email';
				} elseif ( preg_match( '/^\+?[\d\s().-]{7,}$/', $v ) && preg_match_all( '/\d/', $v ) >= 7 ) {
					$s = 'phone';
				} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?/', $v ) ) {
					$s = 'date Y-m-d';
				} elseif ( preg_match( '#^\d{1,2}[/.]\d{1,2}[/.]\d{2,4}#', $v ) ) {
					$s = 'date d/m/Y or m/d/Y';
				} elseif ( preg_match( '/^[\$€£¥]\s?-?[\d.,]+$|^-?[\d.,]+\s?(USD|EUR|GBP|[\$€£])$/u', $v ) ) {
					$s = 'money with currency sign';
				} elseif ( is_numeric( str_replace( array( ',', ' ' ), array( '.', '' ), $v ) ) ) {
					$s = 'number';
				} elseif ( in_array( strtolower( $v ), array( 'yes', 'no', 'true', 'false', 'y', 'n', '0', '1' ), true ) ) {
					$s = 'yes or no';
				} elseif ( preg_match( '/^[A-Z]{2,3}$/', $v ) ) {
					$s = 'ISO code';
				} elseif ( null !== WPFactory_WC_PEX_Processor::country( $v ) ) {
					$s = 'country name';
				} elseif ( preg_match( '/^\d+\s+\S+/', $v ) ) {
					$s = 'address line';
				} elseif ( preg_match( '/^[A-Z][a-z]+(\s[A-Z][a-z]+){1,2}$/', $v ) ) {
					$s = 'person or place name';
				} else {
					$s = mb_strlen( $v ) > 80 ? 'long text' : 'short text';
				}
				$votes[ $s ] = ( isset( $votes[ $s ] ) ? $votes[ $s ] : 0 ) + 1;
			}
			arsort( $votes );
			return (string) key( $votes );
		}

		/**
		 * Whether a column must stay on the site: personal data type, header word or shape.
		 *
		 * @param string $kind   Data type.
		 * @param string $header Header.
		 * @param string $shape  Shape.
		 * @return bool
		 */
		public static function personal( $kind, $header, $shape ) {
			if ( in_array( $kind, self::PERSONAL_KINDS, true ) ) {
				return true;
			}
			$h = strtolower( (string) $header );
			foreach ( self::personal_words() as $w ) {
				// Short words only as whole words: "ip" is personal, "shipping" and "description" are not.
				if ( strlen( $w ) <= 3 ? preg_match( '/(^|[^a-z])' . preg_quote( $w, '/' ) . '($|[^a-z])/', $h ) : false !== strpos( $h, $w ) ) {
					return true;
				}
			}
			return in_array( $shape, array( 'email', 'phone', 'address line' ), true );
		}

		/**
		 * Checks an AI request: capability, nonce, connection.
		 */
		private static function guard() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array(), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			if ( ! self::ready() ) {
				wp_send_json_error(
					array(
						'connect' => function_exists( 'wpfactory_ai' ) ? wpfactory_ai()->admin_url() : '',
						'message' => __( 'Connect this site to WPFactory AI first (free monthly credits, no API key).', 'woo-product-excel-importer' ),
					)
				);
			}
		}

		/**
		 * The rows of the upload in the request, with its processor.
		 *
		 * @return array array( kind, processor, rows )
		 */
		private static function upload() {
			$kind = isset( $_POST['pex_kind'] ) ? sanitize_key( wp_unslash( $_POST['pex_kind'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
			$proc = WPFactory_WC_PEX_Engine::processor( $kind );
			$path = $proc ? WPFactory_WC_PEX_Uploads::path( $kind ) : '';
			if ( '' === $path ) {
				wp_send_json_error( array( 'message' => wp_strip_all_tags( WPFactory_WC_PEX_Uploads::missing() ) ) );
			}
			return array( $kind, $proc, WPFactory_WC_PEX_Uploads::rows( $path ) );
		}

		/**
		 * AJAX: connection state and balance for the screen.
		 */
		public static function ajax_status() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array(), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			$lib = function_exists( 'wpfactory_ai' );
			wp_send_json_success(
				array(
					'connected' => self::ready(),
					'connect'   => $lib ? wpfactory_ai()->admin_url() : '',
					'pill'      => $lib && self::ready() ? wpfactory_ai()->pill( self::product() ) : '',
				)
			);
		}

		/**
		 * A column as the AI sees it: header, shape, and samples when allowed.
		 *
		 * @param string $kind Data type.
		 * @param array  $rows Rows.
		 * @param string $col  Column letter.
		 * @return array
		 */
		private static function column( $kind, $rows, $col ) {
			$values = array();
			foreach ( $rows as $n => $r ) {
				if ( (int) $n > 1 && isset( $r[ $col ] ) && '' !== trim( (string) $r[ $col ] ) ) {
					$values[] = (string) $r[ $col ];
				}
			}
			$header = isset( $rows[1][ $col ] ) ? (string) $rows[1][ $col ] : '';
			$shape  = self::shape( $values );
			$out    = array(
				'column' => $col,
				'header' => $header,
				'shape'  => $shape,
			);
			if ( ! self::personal( $kind, $header, $shape ) ) {
				$out['samples'] = array_map(
					function ( $v ) {
						return mb_substr( $v, 0, 60 );
					},
					array_slice( $values, 0, 3 )
				);
			}
			return $out;
		}

		/**
		 * AJAX: match the columns the rules left (A1). Answers suggestions; nothing is saved.
		 */
		public static function ajax_columns() {
			self::guard();
			list( $kind, $proc, $rows ) = self::upload();
			$match                      = WPFactory_WC_PEX_Matcher::suggest( $proc, $kind, $rows );
			$left                       = array();
			foreach ( $match['columns'] as $c ) {
				if ( '' === $c['field'] || 'check' === $c['status'] ) {
					$left[] = self::column( $kind, $rows, $c['col'] );
				}
			}
			if ( ! $left ) {
				wp_send_json_success(
					array(
						'columns' => array(),
						'message' => __( 'Every column is matched already.', 'woo-product-excel-importer' ),
					)
				);
			}
			$fields = array();
			foreach ( $proc->fields() as $key => $f ) {
				$fields[] = array_filter(
					array(
						'key'     => $key,
						'label'   => $f['label'],
						'type'    => $f['type'],
						'allowed' => isset( $f['options'] ) ? array_slice( array_keys( $f['options'] ), 0, 30 ) : null,
					)
				);
			}
			$body = array_merge(
				array(
					'model'      => self::FAST,
					'max_tokens' => count( $left ) >= 100 ? 1600 : 800,
					'system'     => 'You match spreadsheet columns to WooCommerce import fields. Use only the field keys given. When no field fits, answer "ignore". Never guess an ID field. Give a value rule only when the samples need one (date format, decimal comma, weight unit, words for yes and no).',
					'messages'   => array(
						array(
							'role'    => 'user',
							'content' => wp_json_encode(
								array(
									'data_type' => $kind,
									'store'     => array(
										'language' => get_locale(),
										'currency' => get_woocommerce_currency(),
									),
									'fields'    => $fields,
									'columns'   => $left,
								)
							),
						),
					),
				),
				self::tool(
					'match_columns',
					'The field for each column.',
					array(
						'type'       => 'object',
						'properties' => array(
							'columns' => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'column'     => array( 'type' => 'string' ),
										'field'      => array( 'type' => 'string' ),
										'confidence' => array( 'type' => 'number' ),
										'rule'       => array( 'type' => 'string' ),
									),
									'required'   => array( 'column', 'field', 'confidence' ),
								),
							),
						),
						'required'   => array( 'columns' ),
					)
				)
			);
			$r    = self::complete( $body, 'map-columns' );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( array( 'message' => $r->get_error_message() ) );
			}
			$known = $proc->fields();
			$out   = array();
			foreach ( (array) ( isset( $r['input']['columns'] ) ? $r['input']['columns'] : array() ) as $c ) {
				$field = isset( $c['field'] ) ? sanitize_key( $c['field'] ) : '';
				if ( ! isset( $c['column'] ) || ! preg_match( '/^[A-Z]{1,3}$/', (string) $c['column'] ) ) {
					continue;
				}
				$out[] = array(
					'column'     => (string) $c['column'],
					'field'      => isset( $known[ $field ] ) ? $field : 'ignore',
					'confidence' => isset( $c['confidence'] ) ? max( 0, min( 1, (float) $c['confidence'] ) ) : 0,
					'rule'       => isset( $c['rule'] ) ? sanitize_text_field( $c['rule'] ) : '',
				);
			}
			wp_send_json_success(
				array(
					'columns' => $out,
					'credits' => $r['credits'],
				)
			);
		}

		/**
		 * The store's own values a column's values may match (statuses, categories, countries).
		 *
		 * @param array $def Field definition.
		 * @return array|null
		 */
		private static function store_values( $def ) {
			if ( 'enum' === $def['type'] ) {
				return array_keys( $def['options'] );
			}
			if ( 'terms' === $def['type'] || ( isset( $def['taxonomy'] ) && $def['taxonomy'] ) ) {
				$tax = isset( $def['taxonomy'] ) ? $def['taxonomy'] : 'product_cat';
				return array_slice( (array) get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false, 'fields' => 'names' ) ), 0, 300 );
			}
			if ( 'country' === $def['type'] ) {
				return array_keys( WC()->countries->get_countries() );
			}
			return null;
		}

		/**
		 * AJAX: match the values of status, category and country columns that do not match the store (A2).
		 */
		public static function ajax_values() {
			self::guard();
			list( $kind, $proc, $rows ) = self::upload();
			$map                        = WPFactory_WC_PEX_Engine::map( isset( $_POST['pex_map'] ) ? $_POST['pex_map'] : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- unslashed and sanitized in map(); nonce checked in guard().
			$fields                     = $proc->fields();
			$groups                     = array();
			foreach ( $map as $field => $col ) {
				if ( ! isset( $fields[ $field ] ) ) {
					continue;
				}
				$list = self::store_values( $fields[ $field ] );
				if ( null === $list || self::personal( 'products', $fields[ $field ]['label'], '' ) ) {
					continue;
				}
				$distinct = array();
				foreach ( $rows as $n => $r ) {
					$v = (int) $n > 1 && isset( $r[ $col ] ) ? trim( (string) $r[ $col ] ) : '';
					if ( '' === $v || isset( $distinct[ $v ] ) ) {
						continue;
					}
					$plain = array( $v );
					if ( 'terms' === $fields[ $field ]['type'] ) {
						$plain = WPFactory_WC_PEX_Processor::split( $v );
					}
					foreach ( $plain as $p ) {
						if ( ! self::fits( $p, $fields[ $field ], $list ) && null === self::remembered( $kind, $field, $p ) ) {
							$distinct[ $p ] = true;
						}
					}
				}
				if ( $distinct ) {
					$groups[] = array(
						'field'  => $field,
						'label'  => $fields[ $field ]['label'],
						'values' => array_slice( array_keys( $distinct ), 0, 200 ),
						'store'  => $list,
					);
				}
			}
			if ( ! $groups ) {
				wp_send_json_success(
					array(
						'matches' => array(),
						'message' => __( 'Every value matches your store.', 'woo-product-excel-importer' ),
					)
				);
			}
			$body = array_merge(
				array(
					'model'      => self::FAST,
					'max_tokens' => 1500,
					'system'     => 'You match values from another store platform to this WooCommerce store\'s own values. Use only the store values given; answer "create" when a new category should be created, or "none" when nothing fits. Never invent store values.',
					'messages'   => array(
						array(
							'role'    => 'user',
							'content' => wp_json_encode( array( 'groups' => $groups ) ),
						),
					),
				),
				self::tool(
					'match_values',
					'The store value for each value.',
					array(
						'type'       => 'object',
						'properties' => array(
							'matches' => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'field'      => array( 'type' => 'string' ),
										'value'      => array( 'type' => 'string' ),
										'target'     => array( 'type' => 'string' ),
										'confidence' => array( 'type' => 'number' ),
									),
									'required'   => array( 'field', 'value', 'target' ),
								),
							),
						),
						'required'   => array( 'matches' ),
					)
				)
			);
			$r    = self::complete( $body, 'match-values' );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( array( 'message' => $r->get_error_message() ) );
			}
			$allowed = array();
			foreach ( $groups as $g ) {
				$allowed[ $g['field'] ] = $g;
			}
			$out = array();
			foreach ( (array) ( isset( $r['input']['matches'] ) ? $r['input']['matches'] : array() ) as $m ) {
				$field = isset( $m['field'] ) ? sanitize_key( $m['field'] ) : '';
				if ( ! isset( $allowed[ $field ] ) || ! in_array( (string) $m['value'], $allowed[ $field ]['values'], true ) ) {
					continue;
				}
				$target = (string) $m['target'];
				if ( ! in_array( $target, array_map( 'strval', $allowed[ $field ]['store'] ), true ) && ! in_array( $target, array( 'create', 'none' ), true ) ) {
					$target = 'none'; // Never a store value that does not exist.
				}
				$out[] = array(
					'field'      => $field,
					'value'      => (string) $m['value'],
					'target'     => $target,
					'confidence' => isset( $m['confidence'] ) ? max( 0, min( 1, (float) $m['confidence'] ) ) : 0,
				);
			}
			wp_send_json_success(
				array(
					'matches' => $out,
					'credits' => $r['credits'],
				)
			);
		}

		/**
		 * Whether a value already fits a field (no AI needed).
		 *
		 * @param string $v    Value.
		 * @param array  $def  Field definition.
		 * @param array  $list Store values.
		 * @return bool
		 */
		private static function fits( $v, $def, $list ) {
			if ( 'enum' === $def['type'] ) {
				return null !== WPFactory_WC_PEX_Processor::enum( $v, $def['options'] );
			}
			if ( 'country' === $def['type'] ) {
				return null !== WPFactory_WC_PEX_Processor::country( $v );
			}
			$names = array_map( 'strtolower', array_map( 'strval', $list ) );
			$parts = array_map( 'trim', explode( '>', $v ) );
			return in_array( strtolower( end( $parts ) ), $names, true );
		}

		/**
		 * A remembered match for a value, or null.
		 *
		 * @param string $kind  Data type.
		 * @param string $field Field.
		 * @param string $value Value.
		 * @return string|null
		 */
		public static function remembered( $kind, $field, $value ) {
			$mem = (array) get_option( self::VALUES, array() );
			$key = strtolower( trim( (string) $value ) );
			return isset( $mem[ $kind ][ $field ][ $key ] ) ? (string) $mem[ $kind ][ $field ][ $key ] : null;
		}

		/**
		 * A cell read with the value matches the merchant accepted (engine filter wpfactory_wc_pex_cell).
		 *
		 * @param mixed  $raw   Cell.
		 * @param string $field Field.
		 * @param string $kind  Data type.
		 * @return mixed
		 */
		public static function remembered_value( $raw, $field, $kind ) {
			static $mem = null;
			if ( null === $mem ) {
				$mem = (array) get_option( self::VALUES, array() );
			}
			if ( ! is_scalar( $raw ) || empty( $mem[ $kind ][ $field ] ) ) {
				return $raw;
			}
			$key = strtolower( trim( (string) $raw ) );
			if ( isset( $mem[ $kind ][ $field ][ $key ] ) && 'none' !== $mem[ $kind ][ $field ][ $key ] && 'create' !== $mem[ $kind ][ $field ][ $key ] ) {
				return $mem[ $kind ][ $field ][ $key ];
			}
			return $raw;
		}

		/**
		 * AJAX: keep the value matches the merchant accepted (used by every later import of this data type).
		 */
		public static function ajax_values_save() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array(), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			$kind    = isset( $_POST['pex_kind'] ) ? sanitize_key( wp_unslash( $_POST['pex_kind'] ) ) : '';
			$matches = isset( $_POST['matches'] ) ? json_decode( wp_unslash( (string) $_POST['matches'] ), true ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every match is sanitized below.
			$mem     = (array) get_option( self::VALUES, array() );
			$n       = 0;
			foreach ( (array) $matches as $m ) {
				if ( empty( $m['field'] ) || ! isset( $m['value'], $m['target'] ) ) {
					continue;
				}
				$mem[ $kind ][ sanitize_key( $m['field'] ) ][ strtolower( trim( sanitize_text_field( (string) $m['value'] ) ) ) ] = sanitize_text_field( (string) $m['target'] );
				++$n;
			}
			update_option( self::VALUES, $mem, false );
			wp_send_json_success( array( 'saved' => $n ) );
		}

		/**
		 * A problem message with its specifics taken out, to group rows with the same problem.
		 *
		 * @param string $message Message.
		 * @return string
		 */
		private static function pattern( $message ) {
			$m = preg_replace( '/^Row \d+,?\s*/', '', (string) $message ); // The column stays: "Quantity: needs a whole number".
			return trim( (string) preg_replace( '/"[^"]*"|\b\d+([.,]\d+)?\b/u', '#', $m ) );
		}

		/**
		 * AJAX: explain the problems of the check (A3).
		 */
		public static function ajax_explain() {
			self::guard();
			list( $kind, $proc, $rows ) = self::upload();
			$report                     = WPFactory_WC_PEX_Report::load( $kind, WPFactory_WC_PEX_Uploads::request_token() );
			if ( ! $report ) {
				wp_send_json_error( array( 'message' => __( 'Check the file first.', 'woo-product-excel-importer' ) ) );
			}
			$groups = array();
			foreach ( $report['rows'] as $n => $r ) {
				if ( 'failed' !== $r['result'] ) {
					continue;
				}
				$p = self::pattern( $r['message'] );
				if ( ! isset( $groups[ $p ] ) ) {
					$groups[ $p ] = array(
						'problem'  => $p,
						'count'    => 0,
						'examples' => array(),
					);
				}
				++$groups[ $p ]['count'];
				if ( count( $groups[ $p ]['examples'] ) < 3 && ! in_array( $kind, self::PERSONAL_KINDS, true ) ) {
					$ex = array( 'message' => $r['message'] );
					foreach ( isset( $rows[ $n ] ) ? $rows[ $n ] : array() as $col => $cell ) {
						$h = isset( $rows[1][ $col ] ) ? (string) $rows[1][ $col ] : '';
						if ( '' !== $h && ! self::personal( $kind, $h, self::shape( array( $cell ) ) ) ) {
							$ex['cells'][ $h ] = mb_substr( (string) $cell, 0, 60 );
						}
					}
					$groups[ $p ]['examples'][] = $ex;
				}
			}
			if ( ! $groups ) {
				wp_send_json_success(
					array(
						'groups'  => array(),
						'message' => __( 'The check found no problem.', 'woo-product-excel-importer' ),
					)
				);
			}
			$fixes = array( 'match_other_column', 'change_mode', 'import_products_first', 'accept_closest', 'skip_rows', 'fix_in_file' );
			$body  = array_merge(
				array(
					'model'      => self::FAST,
					'max_tokens' => 1000,
					'system'     => 'You explain import problems to a shop owner in plain, short words (no jargon), one paragraph per problem, and pick one fix from the list given. Only use the facts given.',
					'messages'   => array(
						array(
							'role'    => 'user',
							'content' => wp_json_encode(
								array(
									'data_type' => $kind,
									'mode'      => isset( $_POST['pex_mode'] ) ? sanitize_key( wp_unslash( $_POST['pex_mode'] ) ) : 'upsert', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
									'problems'  => array_values( $groups ),
									'fixes'     => $fixes,
								)
							),
						),
					),
				),
				self::tool(
					'explain',
					'A plain explanation and a fix per problem.',
					array(
						'type'       => 'object',
						'properties' => array(
							'groups' => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'problem'     => array( 'type' => 'string' ),
										'explanation' => array( 'type' => 'string' ),
										'fix'         => array(
											'type' => 'string',
											'enum' => $fixes,
										),
									),
									'required'   => array( 'problem', 'explanation', 'fix' ),
								),
							),
						),
						'required'   => array( 'groups' ),
					)
				)
			);
			$r     = self::complete( $body, 'explain-problems' );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( array( 'message' => $r->get_error_message() ) );
			}
			$out  = array();
			$keys = array_keys( $groups );
			foreach ( (array) ( isset( $r['input']['groups'] ) ? $r['input']['groups'] : array() ) as $g ) {
				$p = isset( $g['problem'] ) ? (string) $g['problem'] : '';
				if ( ! isset( $groups[ $p ] ) ) {
					foreach ( $keys as $k ) {
						if ( strtolower( trim( $k ) ) === strtolower( trim( $p ) ) || 1 === count( $keys ) ) {
							$p = $k; // The answer names the problem a little differently, or there is only one.
						}
					}
				}
				$out[] = array(
					'problem'     => $p,
					'count'       => isset( $groups[ $p ] ) ? $groups[ $p ]['count'] : 0,
					'explanation' => isset( $g['explanation'] ) ? sanitize_textarea_field( $g['explanation'] ) : '',
					'fix'         => isset( $g['fix'] ) && in_array( $g['fix'], $fixes, true ) ? $g['fix'] : 'fix_in_file',
				);
			}
			wp_send_json_success(
				array(
					'groups'  => $out,
					'credits' => $r['credits'],
				)
			);
		}

		/**
		 * Whether an SEO plugin keeps SEO titles (then the AI writes them too).
		 *
		 * @return array Meta keys (title, description), or empty.
		 */
		private static function seo_keys() {
			if ( defined( 'WPSEO_VERSION' ) ) {
				return array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc' );
			}
			if ( defined( 'RANK_MATH_VERSION' ) ) {
				return array( 'rank_math_title', 'rank_math_description' );
			}
			return array();
		}

		/**
		 * Drafts of missing product text for up to 10 products (A4). Returns drafts or a WP_Error.
		 *
		 * @param array  $ids    Product ids.
		 * @param string $tone   plain, friendly or technical.
		 * @param bool   $better Better writing (the stronger model).
		 * @return array|WP_Error
		 */
		public static function write( $ids, $tone, $better ) {
			$seo      = self::seo_keys();
			$products = array();
			foreach ( array_slice( array_map( 'intval', (array) $ids ), 0, 10 ) as $id ) {
				$p = wc_get_product( $id );
				if ( ! $p || $p->is_type( 'variation' ) ) {
					continue;
				}
				$attrs = array();
				foreach ( $p->get_attributes() as $a ) {
					$attrs[ wc_attribute_label( $a->get_name() ) ] = $a->is_taxonomy() ? wc_get_product_terms( $id, $a->get_name(), array( 'fields' => 'names' ) ) : $a->get_options();
				}
				$products[] = array(
					'id'                => $id,
					'name'              => $p->get_name(),
					'sku'               => $p->get_sku(),
					'categories'        => wc_get_product_terms( $id, 'product_cat', array( 'fields' => 'names' ) ),
					'attributes'        => $attrs,
					'description'       => mb_substr( wp_strip_all_tags( $p->get_description() ), 0, 1500 ),
					'short_description' => wp_strip_all_tags( $p->get_short_description() ),
					'has_image'         => (bool) $p->get_image_id(),
				);
			}
			if ( ! $products ) {
				return new WP_Error( 'pex_ai', __( 'Choose products to write for.', 'woo-product-excel-importer' ) );
			}
			$item = array(
				'id'                => array( 'type' => 'integer' ),
				'description'       => array( 'type' => 'string' ),
				'short_description' => array( 'type' => 'string' ),
				'alt_text'          => array( 'type' => 'string' ),
			);
			if ( $seo ) {
				$item['seo_title']       = array( 'type' => 'string' );
				$item['seo_description'] = array( 'type' => 'string' );
			}
			$tool = self::tool(
				'write_text',
				'Text for each product.',
				array(
					'type'       => 'object',
					'properties' => array(
						'products' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => $item,
								'required'   => array( 'id' ),
							),
						),
					),
					'required'   => array( 'products' ),
				)
			);
			$body = array_merge(
				array(
					'model'      => $better ? self::BETTER : self::FAST,
					'max_tokens' => 4000,
					'system'     => sprintf( 'You write WooCommerce product text for the store "%s" in the language %s, in a %s tone. Base the text on the product data (name, categories, attributes, existing text): describe what the product is and what it is for, as the name and category show. Never invent prices, sizes, materials, shipping times or claims; where the text needs such a fact and the data does not give it, put a short [placeholder] inside the sentence. Never answer with only a placeholder. Leave a text empty when the product already has it. Short description: one or two sentences. Alt text: what the main image most likely shows, under 120 characters. HTML: paragraphs only.', get_bloginfo( 'name' ), get_locale(), in_array( $tone, array( 'plain', 'friendly', 'technical' ), true ) ? $tone : 'plain' ),
					'messages'   => array(
						array(
							'role'    => 'user',
							'content' => wp_json_encode( array( 'products' => $products ) ),
						),
					),
				),
				$tool
			);
			if ( $better ) {
				// The stronger model does not take a forced tool: the tool is named in the prompt.
				$body['tool_choice']                 = array( 'type' => 'auto' );
				$body['tools'][0]['strict']          = true;
				$body['messages'][0]['content']     .= "\nAnswer with the write_text tool.";
			}
			$r = self::complete( $body, 'write-text' );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$allowed = wp_list_pluck( $products, 'id' );
			$drafts  = array();
			foreach ( (array) ( isset( $r['input']['products'] ) ? $r['input']['products'] : array() ) as $d ) {
				if ( empty( $d['id'] ) || ! in_array( (int) $d['id'], $allowed, true ) ) {
					continue;
				}
				$drafts[] = array(
					'id'                => (int) $d['id'],
					'description'       => isset( $d['description'] ) ? wp_kses_post( $d['description'] ) : '',
					'short_description' => isset( $d['short_description'] ) ? wp_kses_post( $d['short_description'] ) : '',
					'alt_text'          => isset( $d['alt_text'] ) ? sanitize_text_field( $d['alt_text'] ) : '',
					'seo_title'         => isset( $d['seo_title'] ) ? sanitize_text_field( $d['seo_title'] ) : '',
					'seo_description'   => isset( $d['seo_description'] ) ? sanitize_text_field( $d['seo_description'] ) : '',
				);
			}
			return array(
				'drafts'     => $drafts,
				'credits'    => $r['credits'],
				'request_id' => $r['request_id'],
			);
		}

		/**
		 * AJAX: drafts of missing product text (A4).
		 */
		public static function ajax_text() {
			self::guard();
			$ids = isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
			$r   = self::write( $ids, isset( $_POST['tone'] ) ? sanitize_key( wp_unslash( $_POST['tone'] ) ) : 'plain', ! empty( $_POST['better'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( array( 'message' => $r->get_error_message() ) );
			}
			wp_send_json_success( $r );
		}

		/**
		 * Applies drafts to their products; the old text is kept so it can be undone. Returns the undo id.
		 *
		 * @param array  $drafts     Drafts (only the texts the merchant kept).
		 * @param string $request_id Request id of the AI use (for a refund on undo).
		 * @return string
		 */
		public static function apply( $drafts, $request_id ) {
			$seo  = self::seo_keys();
			$undo = array();
			foreach ( (array) $drafts as $d ) {
				$p = wc_get_product( isset( $d['id'] ) ? (int) $d['id'] : 0 );
				if ( ! $p || ! current_user_can( 'edit_post', $p->get_id() ) ) {
					continue;
				}
				$old = array(
					'id'                => $p->get_id(),
					'description'       => $p->get_description( 'edit' ),
					'short_description' => $p->get_short_description( 'edit' ),
					'alt_text'          => $p->get_image_id() ? (string) get_post_meta( $p->get_image_id(), '_wp_attachment_image_alt', true ) : '',
				);
				if ( ! empty( $d['description'] ) ) {
					$p->set_description( wp_kses_post( $d['description'] ) );
				}
				if ( ! empty( $d['short_description'] ) ) {
					$p->set_short_description( wp_kses_post( $d['short_description'] ) );
				}
				if ( $seo ) {
					$old['seo'] = array( $p->get_meta( $seo[0], true, 'edit' ), $p->get_meta( $seo[1], true, 'edit' ) );
					if ( ! empty( $d['seo_title'] ) ) {
						$p->update_meta_data( $seo[0], sanitize_text_field( $d['seo_title'] ) );
					}
					if ( ! empty( $d['seo_description'] ) ) {
						$p->update_meta_data( $seo[1], sanitize_text_field( $d['seo_description'] ) );
					}
				}
				$p->save();
				if ( ! empty( $d['alt_text'] ) && $p->get_image_id() ) {
					update_post_meta( $p->get_image_id(), '_wp_attachment_image_alt', sanitize_text_field( $d['alt_text'] ) );
				}
				$undo[] = $old;
			}
			$id          = WPFactory_WC_PEX_Uploads::token();
			$all         = (array) get_option( self::UNDO, array() );
			$all[ $id ]  = array(
				'at'         => time(),
				'request_id' => (string) $request_id,
				'user'       => get_current_user_id(),
				'old'        => $undo,
			);
			update_option( self::UNDO, array_slice( $all, -50, null, true ), false );
			return $id;
		}

		/**
		 * AJAX: apply drafts.
		 */
		public static function ajax_text_apply() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array(), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			$drafts = isset( $_POST['drafts'] ) ? json_decode( wp_unslash( (string) $_POST['drafts'] ), true ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in apply().
			$undo   = self::apply( (array) $drafts, isset( $_POST['request_id'] ) ? sanitize_text_field( wp_unslash( $_POST['request_id'] ) ) : '' );
			wp_send_json_success( array( 'undo' => $undo ) );
		}

		/**
		 * Undoes applied drafts; within 30 minutes the credits come back.
		 *
		 * @param string $id Undo id.
		 * @return array|WP_Error array( restored, refunded )
		 */
		public static function undo( $id ) {
			$all = (array) get_option( self::UNDO, array() );
			if ( ! isset( $all[ $id ] ) ) {
				return new WP_Error( 'pex_ai', __( 'This text can no longer be undone.', 'woo-product-excel-importer' ) );
			}
			$seo = self::seo_keys();
			$n   = 0;
			foreach ( $all[ $id ]['old'] as $old ) {
				$p = wc_get_product( $old['id'] );
				if ( ! $p ) {
					continue;
				}
				$p->set_description( $old['description'] );
				$p->set_short_description( $old['short_description'] );
				if ( $seo && isset( $old['seo'] ) ) {
					$p->update_meta_data( $seo[0], $old['seo'][0] );
					$p->update_meta_data( $seo[1], $old['seo'][1] );
				}
				$p->save();
				if ( $p->get_image_id() ) {
					update_post_meta( $p->get_image_id(), '_wp_attachment_image_alt', $old['alt_text'] );
				}
				++$n;
			}
			$refunded = false;
			if ( time() - (int) $all[ $id ]['at'] < 30 * MINUTE_IN_SECONDS && '' !== $all[ $id ]['request_id'] && function_exists( 'wpfactory_ai' ) && ! has_filter( 'wpfactory_wc_pex_ai_complete' ) ) {
				$refunded = ! is_wp_error( wpfactory_ai()->refund( $all[ $id ]['request_id'] ) );
			}
			unset( $all[ $id ] );
			update_option( self::UNDO, $all, false );
			return array(
				'restored' => $n,
				'refunded' => $refunded,
			);
		}

		/**
		 * AJAX: undo applied drafts.
		 */
		public static function ajax_text_undo() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array(), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			$r = self::undo( isset( $_POST['undo'] ) ? sanitize_key( wp_unslash( $_POST['undo'] ) ) : '' );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( array( 'message' => $r->get_error_message() ) );
			}
			wp_send_json_success( $r );
		}
	}

endif;
