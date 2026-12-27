<?php
/**
 * Product Import Export with Excel & CSV for WooCommerce - Row processor base.
 *
 * One processor per data type (products, customers, coupons...). A row goes through prepare(), which finds the
 * existing record by the chosen key, decides what to do in the chosen mode and lists every change without saving,
 * then apply(), which saves through WooCommerce's own objects. Unmapped fields never change. Modes:
 * - add: create new records; rows that match an existing record are skipped.
 * - update: change existing records; rows that match nothing are skipped.
 * - upsert: add and update.
 * - overwrite: add and update; an empty cell in a mapped column clears that field.
 * In add, update and upsert an empty cell leaves the field as it is. A row with an unreadable value saves nothing.
 * The same files ship in the Pro plugin (qa/sync-engine.py).
 *
 * @author  WPFactory
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPFactory_WC_PEX_Processor' ) ) :

	abstract class WPFactory_WC_PEX_Processor {

		/**
		 * Modes.
		 */
		const MODES = array( 'add', 'update', 'upsert', 'overwrite' );

		/**
		 * Data type key (products, customers...).
		 *
		 * @var string
		 */
		public $kind = '';

		/**
		 * Whether rows with the same match key value are one record (an order and its lines); the engine then does not
		 * report them as the same record twice.
		 *
		 * @var bool
		 */
		public $grouped = false;

		/**
		 * Parsed values of the row being prepared (after adjust()).
		 *
		 * @var array
		 */
		protected $values = array();

		/**
		 * Options of the row being prepared: mode, match, and from the engine rows (the whole sheet), row (number),
		 * map, token, dry.
		 *
		 * @var array
		 */
		protected $opts = array();

		/**
		 * Notes added while saving (an image that could not be downloaded...), reported as warnings.
		 *
		 * @var array
		 */
		protected $notes = array();

		/**
		 * Fields, kept for an export (export_value() runs for every cell).
		 *
		 * @var array|null
		 */
		private $defs = null;

		/**
		 * Fields: key => array( label, type, [options], [match] ). Types: text, html, int, decimal, price, bool, date,
		 * email, enum, list, terms, products, images, url, slug, title, country, password. Each data type returns them
		 * through extend().
		 *
		 * @return array
		 */
		abstract public function fields();

		/**
		 * Fields after the wpfactory_wc_pex_fields filter, which adds columns (Pro: meta of known plugins, SEO, ACF,
		 * languages). An added field may carry 'get' => callable( $object, $key ), 'set' => callable( $object, $value,
		 * $key ), and 'after' => true to set it after the record is saved: callable( $id, $value, $key ).
		 *
		 * @param array $fields Fields.
		 * @return array
		 */
		protected function extend( $fields ) {
			/**
			 * Fields of a data type (extra columns).
			 *
			 * @param array                        $fields Fields.
			 * @param string                       $kind   Data type.
			 * @param WPFactory_WC_PEX_Processor $proc   Processor.
			 */
			return (array) apply_filters( 'wpfactory_wc_pex_fields', $fields, $this->kind, $this );
		}

		/**
		 * Current value of a field, through its own reader when an added field has one.
		 *
		 * @param object $object Record.
		 * @param string $field  Field key.
		 * @param array  $def    Field definition.
		 * @return mixed
		 */
		protected function read_field( $object, $field, $def ) {
			return ( ! empty( $def['get'] ) && is_callable( $def['get'] ) ) ? call_user_func( $def['get'], $object, $field ) : $this->current( $object, $field );
		}

		/**
		 * An option of the row being prepared or saved (token, dry, mode, match, row...), for extensions.
		 *
		 * @param string $key Option.
		 * @return mixed
		 */
		public function option( $key ) {
			return isset( $this->opts[ $key ] ) ? $this->opts[ $key ] : null;
		}

		/**
		 * Reads a row without deciding anything: parsed values (after adjust()), problems by field, and the match key.
		 *
		 * @param array $row  Row.
		 * @param array $map  Field key => column letter.
		 * @param array $opts mode, match.
		 * @return array array( values, errors, match )
		 */
		public function read_row( array $row, array $map, array $opts ) {
			$fields     = $this->fields();
			$keys       = $this->match_keys();
			$mode       = isset( $opts['mode'] ) ? $opts['mode'] : 'upsert';
			$match      = isset( $opts['match'] ) && isset( $keys[ $opts['match'] ] ) ? $opts['match'] : key( $keys );
			$values     = array();
			$errors     = array();
			$this->opts = $opts;
			$cells      = has_filter( 'wpfactory_wc_pex_cell' );
			foreach ( $map as $field => $col ) {
				if ( ! isset( $fields[ $field ] ) || '' === (string) $col ) {
					continue;
				}
				$raw = isset( $row[ $col ] ) ? $row[ $col ] : null;
				$raw = is_string( $raw ) ? trim( $raw ) : $raw;
				if ( $cells && null !== $raw && '' !== $raw ) {
					/**
					 * A cell before it is read (value matches the merchant accepted, such as another platform's statuses).
					 *
					 * @param mixed  $raw   Cell.
					 * @param string $field Field.
					 * @param string $kind  Data type.
					 */
					$raw = apply_filters( 'wpfactory_wc_pex_cell', $raw, $field, $this->kind );
				}
				if ( null === $raw || '' === $raw ) {
					if ( 'overwrite' === $mode && ! isset( $keys[ $field ] ) ) {
						$values[ $field ] = null; // Clears the field on an existing record.
					}
					continue;
				}
				$parsed = $this->parse( $field, $raw, $fields[ $field ] );
				if ( is_wp_error( $parsed ) ) {
					$errors[ $field ] = $fields[ $field ]['label'] . ': ' . $parsed->get_error_message();
				} else {
					$values[ $field ] = $parsed;
				}
			}
			if ( ! $errors ) {
				$adjusted = $this->adjust( $values );
				if ( is_wp_error( $adjusted ) ) {
					$errors['row'] = $adjusted->get_error_message();
				} else {
					$values = $adjusted;
				}
			}
			return array( $values, $errors, $match );
		}

		/**
		 * The existing record a row's values point to: id, 0, or a WP_Error (for extensions).
		 *
		 * @param string $match  Match key.
		 * @param array  $values Parsed values.
		 * @return int|WP_Error
		 */
		public function locate( $match, $values ) {
			return $this->find( $match, $values );
		}

		/**
		 * Name of a record for messages (for extensions).
		 *
		 * @param object $object Record.
		 * @return string
		 */
		public function name_of( $object ) {
			return (string) $this->label( $object );
		}

		/**
		 * Keys an existing record can be found by: field key => label. The first one is the default.
		 *
		 * @return array
		 */
		abstract public function match_keys();

		/**
		 * Existing record id for a key value, 0 when none, or WP_Error when the value matches more than one.
		 *
		 * @param string $key   Match key.
		 * @param mixed  $value Parsed value.
		 * @return int|WP_Error
		 */
		abstract protected function find_by( $key, $value );

		/**
		 * The record object for an id, or null.
		 *
		 * @param int $id Id.
		 */
		abstract protected function load( $id );

		/**
		 * A new, unsaved record object for the parsed values.
		 *
		 * @param array $values Parsed values.
		 */
		abstract protected function blank( $values );

		/**
		 * Current value of a field, for the change list (scalar or array).
		 *
		 * @param object $object Record.
		 * @param string $field  Field key.
		 */
		abstract protected function current( $object, $field );

		/**
		 * Sets a field on the record (null clears it).
		 *
		 * @param object $object Record.
		 * @param string $field  Field key.
		 * @param mixed  $value  Parsed value or null.
		 */
		abstract protected function assign( $object, $field, $value );

		/**
		 * Saves the record; returns its id or a WP_Error.
		 *
		 * @param object $object Record.
		 * @param array  $values Parsed values (some types need them after saving).
		 * @return int|WP_Error
		 */
		abstract protected function save( $object, $values );

		/**
		 * Name of a record for messages.
		 *
		 * @param object $object Record.
		 */
		abstract protected function label( $object );

		/**
		 * Fields a new record needs (key => label); a row without them is skipped.
		 *
		 * @return array
		 */
		public function required_for_new( $values = array() ) {
			return array();
		}

		/**
		 * Changes the parsed values of a row before it is matched (a variation row drops the fields variations do not
		 * have...). Returns the values, or a WP_Error that fails the row.
		 *
		 * @param array $values Parsed values.
		 * @return array|WP_Error
		 */
		protected function adjust( $values ) {
			return $values;
		}

		/**
		 * The existing record a row is about: id, 0, or a WP_Error. Default: by the match key.
		 *
		 * @param string $match  Match key.
		 * @param array  $values Parsed values.
		 * @return int|WP_Error
		 */
		protected function find( $match, $values ) {
			return ( isset( $values[ $match ] ) && '' !== $values[ $match ] ) ? $this->find_by( $match, $values[ $match ] ) : 0;
		}

		/**
		 * IDs of the records to export, in order (empty when this data type has no export). Also sets the export
		 * options of $args (export_options()).
		 *
		 * @param array $args Filters.
		 * @return int[]
		 */
		public function record_ids( $args = array() ) {
			$this->export_options( $args );
			return array();
		}

		/**
		 * Export options that change columns or values (customers: password hashes).
		 *
		 * @param array $args Filters and options.
		 */
		public function export_options( $args ) {
		}

		/**
		 * A record to export, or null.
		 *
		 * @param int $id Id.
		 */
		public function record( $id ) {
			return $this->load( (int) $id );
		}

		/**
		 * Records to export, in order.
		 *
		 * @param array $args Filters.
		 * @return array
		 */
		public function records( $args = array() ) {
			$out = array();
			foreach ( $this->record_ids( $args ) as $id ) {
				$r = $this->record( $id );
				if ( $r ) {
					$out[] = $r;
				}
			}
			return $out;
		}

		/**
		 * Fields the export never writes.
		 *
		 * @return array
		 */
		public function export_skip() {
			return array();
		}

		/**
		 * Groups of export columns left out when no exported record uses them (attribute groups, fees...).
		 *
		 * @return array List of field lists.
		 */
		public function export_optional() {
			return array();
		}

		/**
		 * Fields written by the export, in column order (every field the import reads back).
		 *
		 * @param array $records Unused (kept for callers of earlier versions).
		 * @return array
		 */
		public function export_fields( $records = array() ) {
			return array_values( array_diff( array_keys( $this->fields() ), $this->export_skip() ) );
		}

		/**
		 * A field of a record as the export writes it, in the form the import reads back.
		 *
		 * @param object $object Record.
		 * @param string $field  Field.
		 * @return string
		 */
		public function export_value( $object, $field ) {
			if ( null === $this->defs ) {
				$this->defs = $this->fields();
			}
			return self::format( $this->read_field( $object, $field, isset( $this->defs[ $field ] ) ? $this->defs[ $field ] : array() ) );
		}

		/**
		 * The rows a record is exported as (one by default; an order has a row per line), each in column order.
		 *
		 * @param object $object Record.
		 * @param array  $keys   Columns.
		 * @return array
		 */
		public function export_rows( $object, $keys ) {
			$line = array();
			foreach ( $keys as $key ) {
				$line[] = (string) $this->export_value( $object, $key );
			}
			return array( $line );
		}

		/**
		 * A value as text for a sheet: yes or no, lists joined with " | ", dates as Y-m-d H:i:s.
		 *
		 * @param mixed $value Value.
		 * @return string
		 */
		public static function format( $value ) {
			if ( null === $value ) {
				return '';
			}
			if ( is_bool( $value ) ) {
				return $value ? 'yes' : 'no';
			}
			if ( $value instanceof DateTimeInterface ) {
				return $value->format( 'Y-m-d H:i:s' );
			}
			if ( is_array( $value ) ) {
				return self::join( array_map( array( __CLASS__, 'format' ), $value ) );
			}
			return (string) $value;
		}

		/**
		 * Other names of the fields as column headers (our own exports, WooCommerce's CSV export, other shops), for the
		 * column matching. Field key => list of names; compared without case, accents, punctuation or text in brackets.
		 *
		 * @return array
		 */
		public function synonyms() {
			return array();
		}

		/**
		 * Columns our earlier exports wrote that this import does not take; the column matching skips them.
		 *
		 * @return array
		 */
		public function not_imported() {
			return array();
		}

		/**
		 * What a row would do, without saving anything.
		 *
		 * @param array $row  Row as toArray() returns it (column letter => cell).
		 * @param array $map  Field key => column letter.
		 * @param array $opts mode, match.
		 * @return array { action: create|update|skip|fail, id, label, values, changes, errors, message }
		 */
		public function prepare( array $row, array $map, array $opts ) {
			/**
			 * Modes an import may use (Pro adds delete).
			 *
			 * @param array                        $modes Modes.
			 * @param WPFactory_WC_PEX_Processor $proc  Processor.
			 */
			$modes        = (array) apply_filters( 'wpfactory_wc_pex_modes', self::MODES, $this );
			$opts['mode'] = isset( $opts['mode'] ) && in_array( $opts['mode'], $modes, true ) ? $opts['mode'] : 'upsert';
			/**
			 * A plan made by an extension instead of the processor (Pro: delete mode); null lets the processor decide.
			 *
			 * @param array|null                   $plan Plan.
			 * @param WPFactory_WC_PEX_Processor $proc Processor.
			 * @param array                        $row  Row.
			 * @param array                        $map  Mapping.
			 * @param array                        $opts Options.
			 */
			$short = apply_filters( 'wpfactory_wc_pex_plan', null, $this, $row, $map, $opts );
			if ( is_array( $short ) ) {
				return $short;
			}
			$fields                       = $this->fields();
			$keys                         = $this->match_keys();
			$mode                         = $opts['mode'];
			list( $values, $errors, $match ) = $this->read_row( $row, $map, $opts );
			$this->values = $values;
			$plan         = array(
				'action'  => 'skip',
				'id'      => 0,
				'label'   => '',
				'values'  => $values,
				'changes' => array(),
				'errors'   => $errors,
				'warnings' => array(),
				'message'  => '',
				'mode'     => $mode,
			);
			if ( $errors ) {
				$plan['action']  = 'fail';
				$plan['message'] = implode( '; ', $errors );
				return $plan;
			}
			$found = $this->find( $match, $values );
			if ( is_wp_error( $found ) ) {
				$plan['action']  = 'fail';
				$plan['message'] = $found->get_error_message();
				return $plan;
			}
			$id = (int) $found;
			if ( $id ) {
				$object        = $this->load( $id );
				$plan['id']    = $id;
				$plan['label'] = $object ? $this->label( $object ) : (string) $id;
				if ( 'add' === $mode ) {
					$plan['message'] = __( 'Already in your store; skipped (mode: add only).', 'woo-product-excel-importer' );
					return $plan;
				}
				foreach ( $values as $field => $value ) {
					if ( isset( $keys[ $field ] ) && $field === $match ) {
						continue; // The key found the record; it is not a change.
					}
					$old = $object ? $this->read_field( $object, $field, $fields[ $field ] ) : null;
					if ( ! $this->same( $old, $value, $fields[ $field ] ) ) {
						$plan['changes'][ $field ] = array( $old, $value );
					}
				}
				$plan['changes'] = $this->mask( $plan['changes'] );
				$plan['action'] = 'update';
				if ( ! $plan['changes'] ) {
					$plan['action']  = 'skip';
					$plan['message'] = __( 'No change.', 'woo-product-excel-importer' );
					return $plan;
				}
				$this->checks( $plan, array_intersect_key( $values, $plan['changes'] ), $object );
				return $plan;
			}
			if ( 'update' === $mode ) {
				$plan['message'] = isset( $values[ $match ] )
					/* translators: %s: name of the column used to find existing records, for example SKU */
					? sprintf( __( 'No record with this %s; skipped (mode: update only).', 'woo-product-excel-importer' ), $keys[ $match ] )
					/* translators: %s: name of the column used to find existing records, for example SKU */
					: sprintf( __( 'The %s cell is empty; skipped (mode: update only).', 'woo-product-excel-importer' ), $keys[ $match ] );
				return $plan;
			}
			foreach ( $this->required_for_new( $values ) as $field => $label ) {
				if ( ! isset( $values[ $field ] ) || '' === $values[ $field ] || null === $values[ $field ] ) {
					/* translators: %s: column name */
					$plan['message'] = sprintf( __( 'A new record needs %s; skipped.', 'woo-product-excel-importer' ), $label );
					return $plan;
				}
			}
			$plan['values']  = array_filter(
				$values,
				function ( $v ) {
					return null !== $v;
				}
			);
			$plan['changes'] = array_map(
				function ( $v ) {
					return array( null, $v );
				},
				$plan['values']
			);
			$plan['changes'] = $this->mask( $plan['changes'] );
			$plan['action']  = 'create';
			$plan['label']   = $this->label_for_new( $plan['values'] );
			$this->checks( $plan, $plan['values'], null );
			return $plan;
		}

		/**
		 * Saves a prepared row.
		 *
		 * @param array $plan From prepare().
		 * @return array { result: created|updated|skipped|failed, id, label, message, changes }
		 */
		public function apply( array $plan ) {
			/**
			 * A row saved by an extension instead of the processor (Pro: delete mode); null lets the processor save it.
			 *
			 * @param array|null                   $out  Result.
			 * @param WPFactory_WC_PEX_Processor $proc Processor.
			 * @param array                        $plan Plan.
			 */
			$short = apply_filters( 'wpfactory_wc_pex_apply', null, $this, $plan );
			if ( is_array( $short ) ) {
				return $short;
			}
			$out = array(
				'result'  => 'skipped',
				'id'      => $plan['id'],
				'label'   => $plan['label'],
				'message'  => $plan['message'],
				'changes'  => $plan['changes'],
				'warnings' => isset( $plan['warnings'] ) ? $plan['warnings'] : array(),
			);
			if ( 'fail' === $plan['action'] ) {
				$out['result'] = 'failed';
				return $out;
			}
			if ( 'skip' === $plan['action'] ) {
				return $out;
			}
			$this->notes = array();
			$object      = 'create' === $plan['action'] ? $this->blank( $plan['values'] ) : $this->load( $plan['id'] );
			if ( ! $object ) {
				$out['result']  = 'failed';
				$out['message'] = __( 'The record could not be opened.', 'woo-product-excel-importer' );
				return $out;
			}
			/**
			 * Before a record is written (Pro: backup for undo). The object is as it is in the store.
			 *
			 * @param WPFactory_WC_PEX_Processor $proc   Processor.
			 * @param array                        $plan   Plan.
			 * @param object                       $object Record (new and empty when it is added).
			 */
			do_action( 'wpfactory_wc_pex_before_write', $this, $plan, $object );
			try {
				$values = 'create' === $plan['action'] ? $plan['values'] : array_intersect_key( $plan['values'], $plan['changes'] );
				$defs   = $this->fields();
				$after  = array();
				foreach ( $values as $field => $value ) {
					$def = isset( $defs[ $field ] ) ? $defs[ $field ] : array();
					if ( ! empty( $def['set'] ) && is_callable( $def['set'] ) ) {
						if ( ! empty( $def['after'] ) ) {
							$after[ $field ] = $value;
						} else {
							call_user_func( $def['set'], $object, $value, $field );
						}
						continue;
					}
					$this->assign( $object, $field, $value );
				}
				$id = $this->save( $object, $values );
				if ( ! is_wp_error( $id ) ) {
					foreach ( $after as $field => $value ) {
						call_user_func( $defs[ $field ]['set'], (int) $id, $value, $field );
					}
				}
			} catch ( \Throwable $e ) {
				$id = new WP_Error( 'pex_save', $e->getMessage() );
			}
			if ( is_wp_error( $id ) ) {
				$out['result']  = 'failed';
				$out['message'] = $id->get_error_message();
				return $out;
			}
			$out['id']     = (int) $id;
			$out['result'] = 'create' === $plan['action'] ? 'created' : 'updated';
			$fresh         = $this->load( $id );
			$out['label']  = $fresh ? $this->label( $fresh ) : $plan['label'];
			if ( $this->notes ) {
				$out['warnings'] = array_merge( $out['warnings'], $this->notes );
				$out['message']  = trim( $out['message'] . ' ' . implode( '; ', $this->notes ) );
			}
			/**
			 * After a record was written.
			 *
			 * @param WPFactory_WC_PEX_Processor $proc Processor.
			 * @param array                        $plan Plan.
			 * @param array                        $out  Result.
			 */
			do_action( 'wpfactory_wc_pex_after_write', $this, $plan, $out );
			return $out;
		}

		/**
		 * Rules a record must pass before it is saved (a sale price below the regular price, a free SKU...). Errors
		 * stop the row; warnings let it through and are reported.
		 *
		 * @param array       $values Values that will be written (null clears).
		 * @param object|null $object Existing record, or null for a new one.
		 * @return array { errors: string[], warnings: string[] }
		 */
		protected function check( $values, $object ) {
			return array(
				'errors'   => array(),
				'warnings' => array(),
			);
		}

		/**
		 * Applies check() to a plan.
		 *
		 * @param array       $plan   Plan (changed in place).
		 * @param array       $values Values that will be written.
		 * @param object|null $object Existing record or null.
		 */
		private function checks( &$plan, $values, $object ) {
			$c = $this->check( $values, $object );
			if ( ! empty( $c['errors'] ) ) {
				$plan['action']  = 'fail';
				$plan['message'] = implode( '; ', $c['errors'] );
			}
			if ( ! empty( $c['warnings'] ) ) {
				$plan['warnings'] = $c['warnings'];
				if ( 'fail' !== $plan['action'] ) {
					$plan['message'] = trim( $plan['message'] . ' ' . implode( '; ', $c['warnings'] ) );
				}
			}
		}

		/**
		 * Prepares and saves a row.
		 *
		 * @param array $row  Row.
		 * @param array $map  Field key => column letter.
		 * @param array $opts mode, match.
		 * @return array From apply().
		 */
		public function run( array $row, array $map, array $opts ) {
			return $this->apply( $this->prepare( $row, $map, $opts ) );
		}

		/**
		 * Change list without secrets: a password shows as set, never its value.
		 *
		 * @param array $changes Field => array( old, new ).
		 */
		protected function mask( $changes ) {
			$fields = $this->fields();
			foreach ( $changes as $field => $pair ) {
				if ( isset( $fields[ $field ] ) && 'password' === $fields[ $field ]['type'] ) {
					$changes[ $field ] = array( null, __( '(new password)', 'woo-product-excel-importer' ) );
				}
			}
			return $changes;
		}

		/**
		 * Name of a record that does not exist yet.
		 *
		 * @param array $values Parsed values.
		 */
		protected function label_for_new( $values ) {
			foreach ( array( 'name', 'code', 'email', 'username', 'sku' ) as $f ) {
				if ( ! empty( $values[ $f ] ) && is_scalar( $values[ $f ] ) ) {
					return (string) $values[ $f ];
				}
			}
			return __( 'New record', 'woo-product-excel-importer' );
		}

		/**
		 * Whether an old and a new value are the same for the change list.
		 *
		 * @param mixed $old   Current value.
		 * @param mixed $new   New value (null clears).
		 * @param array $field Field definition.
		 */
		protected function same( $old, $new, $field ) {
			if ( null === $new ) {
				return '' === $old || null === $old || array() === $old || false === $old;
			}
			if ( in_array( $field['type'], array( 'title', 'html' ), true ) && is_string( $old ) && '' !== $old ) {
				// Read the current text the way a cell is read, so text that only differs by what the import cleans
				// (invisible characters, HTML this user may not post) is not rewritten.
				$read = $this->parse( '', $old, $field );
				$old  = is_wp_error( $read ) ? $old : $read;
			}
			if ( is_array( $new ) || is_array( $old ) ) {
				$a = array_map( 'strval', (array) $old );
				$b = array_map( 'strval', (array) $new );
				sort( $a );
				sort( $b );
				return $a === $b;
			}
			if ( in_array( $field['type'], array( 'price', 'decimal', 'int' ), true ) ) {
				return '' !== (string) $old && is_numeric( $old ) && is_numeric( $new ) && abs( (float) $old - (float) $new ) < 0.000001;
			}
			if ( 'bool' === $field['type'] ) {
				return (bool) $old === (bool) $new;
			}
			if ( 'date' === $field['type'] ) {
				$o = $old instanceof DateTimeInterface ? $old->getTimestamp() : ( '' === (string) $old ? null : strtotime( (string) $old ) );
				$n = $new instanceof DateTimeInterface ? $new->getTimestamp() : strtotime( (string) $new );
				return $o === $n;
			}
			return (string) $old === (string) $new;
		}

		/**
		 * Reads a cell for a field type; returns the value or a WP_Error with a plain message.
		 *
		 * @param string $key   Field key.
		 * @param mixed  $raw   Cell (trimmed, not empty).
		 * @param array  $field Field definition.
		 * @return mixed|WP_Error
		 */
		protected function parse( $key, $raw, $field ) {
			$s = is_scalar( $raw ) ? (string) $raw : '';
			switch ( $field['type'] ) {
				case 'html':
					// As in the editor: kept as written for users who may post any HTML, cleaned for everyone else.
					return current_user_can( 'unfiltered_html' ) ? $s : wp_kses_post( $s );
				case 'title':
					return current_user_can( 'unfiltered_html' ) ? trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', wp_check_invalid_utf8( $s ) ) ) : str_replace( 'pexpct7f3', '%', sanitize_text_field( str_replace( '%', 'pexpct7f3', $s ) ) );
				case 'int':
					$n = preg_match( '/^-?\d{1,3}(,\d{3})+$/', trim( $s ) ) ? str_replace( ',', '', trim( $s ) ) : str_replace( array( ' ', ',' ), array( '', '.' ), $s ); // "1,234": thousands.
					if ( ! is_numeric( $n ) || floor( (float) $n ) != (float) $n ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
						return new WP_Error( 'pex_int', __( 'needs a whole number', 'woo-product-excel-importer' ) );
					}
					return (int) $n;
				case 'decimal':
				case 'price':
					$n = self::number( $s );
					if ( null === $n ) {
						return new WP_Error( 'pex_number', __( 'needs a number', 'woo-product-excel-importer' ) );
					}
					if ( 'price' === $field['type'] && $n < 0 ) {
						return new WP_Error( 'pex_price', __( 'cannot be below 0', 'woo-product-excel-importer' ) );
					}
					return wc_format_decimal( $n );
				case 'bool':
					$b = self::boolean( $s );
					if ( null === $b ) {
						return new WP_Error( 'pex_bool', __( 'needs yes or no', 'woo-product-excel-importer' ) );
					}
					return $b;
				case 'date':
					$s = self::day_first( $s );
					$t = is_numeric( $s ) && (float) $s > 20000 && (float) $s < 80000 ? (int) round( ( (float) $s - 25569 ) * 86400 ) : strtotime( $s ); // Excel serial date or text.
					if ( false === $t || null === $t ) {
						return new WP_Error( 'pex_date', __( 'needs a date', 'woo-product-excel-importer' ) );
					}
					return is_numeric( $s ) ? gmdate( 'Y-m-d H:i:s', $t ) : $s;
				case 'email':
					$e = sanitize_email( $s );
					if ( ! is_email( $e ) ) {
						return new WP_Error( 'pex_email', __( 'needs an email address', 'woo-product-excel-importer' ) );
					}
					return $e;
				case 'enum':
					$v = self::enum( $s, $field['options'] );
					if ( null === $v ) {
						/* translators: %s: allowed values */
						return new WP_Error( 'pex_enum', sprintf( __( 'needs one of: %s', 'woo-product-excel-importer' ), implode( ', ', array_keys( $field['options'] ) ) ) );
					}
					return $v;
				case 'list':
				case 'terms':
				case 'products':
				case 'images':
					return self::split( $s );
				case 'country':
					$c = self::country( $s );
					if ( null === $c ) {
						return new WP_Error( 'pex_country', __( 'needs a country code or name', 'woo-product-excel-importer' ) );
					}
					return $c;
				case 'password':
					return $s;
				case 'slug':
					$slug = sanitize_title( $s );
					if ( '' === $slug ) {
						return new WP_Error( 'pex_slug', __( 'needs letters or numbers', 'woo-product-excel-importer' ) );
					}
					return $slug;
				case 'url':
					$u = esc_url_raw( $s, array( 'http', 'https' ) );
					if ( '' === $u ) {
						return new WP_Error( 'pex_url', __( 'needs a web address starting with http:// or https://', 'woo-product-excel-importer' ) );
					}
					return $u;
				default:
					// Percent signs kept: sanitize_text_field() drops "%ca" in SEO variables such as %%category%%.
					return str_replace( 'pexpct7f3', '%', sanitize_text_field( str_replace( '%', 'pexpct7f3', $s ) ) );
			}
		}

		/**
		 * A list for a cell, read back by split(): items joined with " | "; a single item keeps its commas as "\,".
		 *
		 * @param array $items Items.
		 * @return string
		 */
		public static function join( $items ) {
			$items = array_values( array_map( 'strval', (array) $items ) );
			if ( 1 === count( $items ) ) {
				return str_replace( array( ',', ';' ), array( '\,', '\;' ), $items[0] );
			}
			return implode( ' | ', $items );
		}

		/**
		 * A list from a cell: split on "|" when the cell has one, else on commas and semicolons ("\," keeps a comma).
		 *
		 * @param string $s Cell.
		 * @return array
		 */
		public static function split( $s ) {
			$parts = false !== strpos( $s, '|' ) ? explode( '|', $s ) : preg_split( '/(?<!\\\\)[,;]/', $s );
			$parts = array_map(
				function ( $part ) {
					return trim( str_replace( array( '\,', '\;' ), array( ',', ';' ), $part ) );
				},
				$parts
			);
			return array_values( array_filter( $parts, 'strlen' ) );
		}

		/**
		 * A number from a cell: "1 234,50", "1.234,50", "1,234.50", "$12", "12 EUR"; null when it is not one.
		 *
		 * @param string $s Cell.
		 * @return float|null
		 */
		public static function number( $s ) {
			$s = preg_replace( '/[^\d,.\-]/u', '', (string) $s );
			if ( '' === $s || '-' === $s ) {
				return null;
			}
			$last_comma = strrpos( $s, ',' );
			$last_dot   = strrpos( $s, '.' );
			if ( false !== $last_comma && false !== $last_dot ) {
				$s = $last_comma > $last_dot ? str_replace( array( '.', ',' ), array( '', '.' ), $s ) : str_replace( ',', '', $s );
			} elseif ( false !== $last_comma ) {
				// "1,234,567" is thousands; "1,234" too when the store writes decimals with a dot (a cell shown as #,##0).
				$thousands = 3 === strlen( $s ) - $last_comma - 1 && ( substr_count( $s, ',' ) > 1 || ( preg_match( '/^-?\d{1,3},\d{3}$/', $s ) && ',' !== self::decimal_separator() ) );
				$s         = $thousands ? str_replace( ',', '', $s ) : str_replace( ',', '.', $s );
			}
			return is_numeric( $s ) ? (float) $s : null;
		}

		/**
		 * "25/12/2026" as "2026-12-25": a day/month/year date written with slashes, dots or dashes is read day first when
		 * the day is above 12 or the site's date format starts with the day; other text is kept as it is.
		 *
		 * @param string $s Cell.
		 * @return string
		 */
		private static function day_first( $s ) {
			if ( ! preg_match( '#^\s*(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4})(.*)$#', $s, $m ) ) {
				return $s;
			}
			$a = (int) $m[1];
			$b = (int) $m[2];
			if ( $b > 12 || ( $a <= 12 && ! preg_match( '/^[djlDN]/', (string) get_option( 'date_format' ) ) ) ) {
				return $s; // Month first, as strtotime() reads slashes.
			}
			return checkdate( $b, $a, (int) $m[3] ) ? sprintf( '%04d-%02d-%02d', $m[3], $b, $a ) . rtrim( $m[4] ) : $s;
		}

		/**
		 * The store's decimal separator.
		 *
		 * @return string
		 */
		private static function decimal_separator() {
			return function_exists( 'wc_get_price_decimal_separator' ) ? (string) wc_get_price_decimal_separator() : '.';
		}

		/**
		 * Yes or no from a cell; null when it is neither.
		 *
		 * @param string $s Cell.
		 * @return bool|null
		 */
		public static function boolean( $s ) {
			$s = strtolower( trim( (string) $s ) );
			if ( in_array( $s, array( 'yes', 'y', '1', 'true', 'on', 'x' ), true ) ) {
				return true;
			}
			if ( in_array( $s, array( 'no', 'n', '0', 'false', 'off' ), true ) ) {
				return false;
			}
			return null;
		}

		/**
		 * An allowed value from a cell (key, label or synonym, case blind); null when none fits.
		 *
		 * @param string $s       Cell.
		 * @param array  $options Key => array of labels and synonyms.
		 * @return string|null
		 */
		public static function enum( $s, $options ) {
			$n = strtolower( trim( preg_replace( '/[\s_-]+/', ' ', (string) $s ) ) );
			foreach ( $options as $key => $names ) {
				foreach ( array_merge( array( $key ), (array) $names ) as $name ) {
					if ( strtolower( trim( preg_replace( '/[\s_-]+/', ' ', (string) $name ) ) ) === $n ) {
						return (string) $key;
					}
				}
			}
			return null;
		}

		/**
		 * A two-letter country code from a code or an English or local name; null when unknown.
		 *
		 * @param string $s Cell.
		 * @return string|null
		 */
		public static function country( $s ) {
			$s         = trim( (string) $s );
			$countries = WC()->countries->get_countries();
			if ( 2 === strlen( $s ) && isset( $countries[ strtoupper( $s ) ] ) ) {
				return strtoupper( $s );
			}
			$n = strtolower( remove_accents( $s ) );
			foreach ( $countries as $code => $name ) {
				$plain = strtolower( remove_accents( wp_strip_all_tags( html_entity_decode( $name ) ) ) );
				if ( $plain === $n || preg_replace( '/\s*\(.*\)$/', '', $plain ) === $n ) {
					return $code;
				}
			}
			$aliases = array(
				'usa'            => 'US',
				'united states'  => 'US',
				'uk'             => 'GB',
				'great britain'  => 'GB',
				'england'        => 'GB',
				'deutschland'    => 'DE',
				'holland'        => 'NL',
				'the netherlands' => 'NL',
			);
			return isset( $aliases[ $n ] ) ? $aliases[ $n ] : null;
		}
	}

endif;
