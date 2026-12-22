<?php
/**
 * Product Import Export with Excel & CSV for WooCommerce - Column matching.
 *
 * Suggests a field for every column of an uploaded sheet, in this order:
 * 1. a template the merchant chose (Pro, filter wpfactory_wc_pex_match_template);
 * 2. the matching accepted last time for a file with the same headers (remembered per header fingerprint when a check
 *    or an import starts, option wpfactory_wc_pex_column_memory, not autoloaded, the last 50 layouts), so a file is
 *    never matched (or paid for with AI) twice;
 * 3. the field's own name or label, then common names: our own exports, WooCommerce's CSV export, other shops
 *    (synonyms per processor, filter wpfactory_wc_pex_column_synonyms);
 * 4. columns our earlier exports wrote that the import does not take are skipped;
 * 5. a column whose name contains a field name is offered with status "check".
 * Each field takes one column. Store data is never changed here; only the remembered matching is saved. The same files ship in the Pro plugin
 * (qa/sync-engine.py).
 *
 * @author  WPFactory
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPFactory_WC_PEX_Matcher' ) ) :

	class WPFactory_WC_PEX_Matcher {

		/**
		 * Remembered matchings: fingerprint => kind, columns (normalized header => field or '' for skipped), used.
		 */
		const MEMORY = 'wpfactory_wc_pex_column_memory';

		/**
		 * Remembered file layouts kept.
		 */
		const KEEP = 50;

		/**
		 * Rows searched for a column's first value.
		 */
		const SAMPLE_ROWS = 50;

		/**
		 * Hooks.
		 */
		public static function init() {
			add_action( 'wp_ajax_wpfactory_wc_pex_match', array( __CLASS__, 'ajax_match' ) );
		}

		/**
		 * A header as compared: lower case, no accents, no text in brackets (units), words only.
		 *
		 * @param string $header Header text.
		 * @return string
		 */
		public static function normalize( $header ) {
			$plain = remove_accents( wp_strip_all_tags( (string) $header ) );
			$short = preg_replace( '/\([^)]*\)|\[[^\]]*\]/u', ' ', $plain );
			$h     = '' !== trim( (string) $short ) ? $short : $plain;
			$h     = function_exists( 'mb_strtolower' ) ? mb_strtolower( $h, 'UTF-8' ) : strtolower( $h );
			$h     = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $h );
			return trim( (string) $h );
		}

		/**
		 * Header row of a sheet: column letter => header text.
		 *
		 * @param array $rows Sheet rows (row number => column letter => value).
		 * @return array
		 */
		public static function headers( $rows ) {
			$out = array();
			if ( isset( $rows[1] ) && is_array( $rows[1] ) ) {
				foreach ( $rows[1] as $col => $value ) {
					$out[ (string) $col ] = trim( (string) $value );
				}
			}
			return $out;
		}

		/**
		 * Fingerprint of a file layout: the data type and the set of headers (column order does not matter).
		 *
		 * @param string $kind    Data type.
		 * @param array  $headers Column letter => header.
		 * @return string
		 */
		public static function fingerprint( $kind, $headers ) {
			$names = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'normalize' ), $headers ), 'strlen' ) ) );
			sort( $names );
			return md5( $kind . '|' . implode( "\n", $names ) );
		}

		/**
		 * Column matches as kept in memory and templates: normalized header => field, or '' for a skipped column.
		 *
		 * @param array $headers Column letter => header.
		 * @param array $map     Field => column letter.
		 * @return array Empty when no column goes to a field.
		 */
		public static function columns_of( $headers, $map ) {
			$by  = array_flip( $map );
			$out = array();
			foreach ( $headers as $col => $header ) {
				$n = self::normalize( $header );
				if ( '' !== $n && ! isset( $out[ $n ] ) ) {
					$out[ $n ] = isset( $by[ $col ] ) ? (string) $by[ $col ] : '';
				}
			}
			return array_filter( $out ) ? $out : array();
		}

		/**
		 * Remembers the matching a check or an import started with, for the next file with the same headers.
		 *
		 * @param string $kind    Data type.
		 * @param array  $headers Column letter => header.
		 * @param array  $map     Field => column letter.
		 */
		public static function remember( $kind, $headers, $map ) {
			$columns = self::columns_of( $headers, $map );
			if ( ! $columns ) {
				return;
			}
			$all = get_option( self::MEMORY, array() );
			$all = is_array( $all ) ? $all : array();
			$fp  = self::fingerprint( $kind, $headers );
			unset( $all[ $fp ] );
			$all = array(
				$fp => array(
					'kind'    => $kind,
					'columns' => $columns,
					'used'    => time(),
				),
			) + $all;
			update_option( self::MEMORY, array_slice( $all, 0, self::KEEP, true ), false );
		}

		/**
		 * The remembered matching of a file layout, or null.
		 *
		 * @param string $kind        Data type.
		 * @param string $fingerprint From fingerprint().
		 * @return array|null
		 */
		public static function recall( $kind, $fingerprint ) {
			$all = get_option( self::MEMORY, array() );
			return ( is_array( $all ) && isset( $all[ $fingerprint ]['kind'], $all[ $fingerprint ]['columns'] ) && $kind === $all[ $fingerprint ]['kind'] ) ? $all[ $fingerprint ] : null;
		}

		/**
		 * Names each field is known by: normalized name => array of field => score (3 own name or label, 2 synonym).
		 *
		 * @param WPFactory_WC_PEX_Processor $proc Processor.
		 * @param string                       $kind Data type.
		 * @return array
		 */
		private static function names( $proc, $kind ) {
			/**
			 * Other names of the import fields, as column headers in files from other shops and tools.
			 *
			 * @param array  $synonyms Field => list of names.
			 * @param string $kind     Data type.
			 */
			$synonyms = (array) apply_filters( 'wpfactory_wc_pex_column_synonyms', $proc->synonyms(), $kind );
			$index    = array();
			foreach ( $proc->fields() as $key => $field ) {
				$own = array( $key, isset( $field['label'] ) ? $field['label'] : '' );
				foreach ( $own as $name ) {
					$n = self::normalize( $name );
					if ( '' !== $n && ! isset( $index[ $n ][ $key ] ) ) {
						$index[ $n ][ $key ] = 3;
					}
				}
				foreach ( isset( $synonyms[ $key ] ) ? (array) $synonyms[ $key ] : array() as $name ) {
					$n = self::normalize( $name );
					if ( '' !== $n && ! isset( $index[ $n ][ $key ] ) ) {
						$index[ $n ][ $key ] = 2;
					}
				}
			}
			return $index;
		}

		/**
		 * First value of a column (passwords hidden).
		 *
		 * @param array  $rows   Sheet rows.
		 * @param string $col    Column letter.
		 * @param bool   $secret Hide the value.
		 * @return string
		 */
		private static function sample( $rows, $col, $secret ) {
			$last = self::SAMPLE_ROWS + 1;
			foreach ( $rows as $n => $row ) {
				if ( (int) $n < 2 ) {
					continue;
				}
				if ( (int) $n > $last ) {
					break;
				}
				$v = isset( $row[ $col ] ) ? trim( (string) $row[ $col ] ) : '';
				if ( '' !== $v ) {
					return $secret ? '********' : ( mb_strlen( $v ) > 80 ? mb_substr( $v, 0, 79 ) . '...' : $v );
				}
			}
			return '';
		}

		/**
		 * Suggested matching of a sheet.
		 *
		 * @param WPFactory_WC_PEX_Processor $proc     Processor of the data type.
		 * @param string                       $kind     Data type.
		 * @param array                        $rows     Sheet rows.
		 * @param array|null                   $template Template (columns, and optionally name, mode, match) or null.
		 * @return array columns (col, header, sample, field, status matched|check|skip|none, how), map, counts.
		 */
		public static function suggest( $proc, $kind, $rows, $template = null ) {
			$fields  = $proc->fields();
			$headers = self::headers( $rows );
			$fp      = self::fingerprint( $kind, $headers );
			$memory  = self::recall( $kind, $fp );
			$index   = self::names( $proc, $kind );
			$ignored = array_map( array( __CLASS__, 'normalize' ), $proc->not_imported() );
			$cols    = array();
			$norm    = array();
			$taken   = array();
			foreach ( $headers as $col => $header ) {
				if ( '' === $header && '' === self::sample( $rows, $col, false ) ) {
					continue;
				}
				$norm[ $col ] = self::normalize( $header );
				$cols[ $col ] = array(
					'col'    => $col,
					'header' => $header,
					'field'  => '',
					'status' => 'none',
					'how'    => '',
				);
			}
			$set = function ( $col, $field, $status, $how ) use ( &$cols, &$taken ) {
				$cols[ $col ]['field']  = $field;
				$cols[ $col ]['status'] = $status;
				$cols[ $col ]['how']    = $how;
				if ( '' !== $field ) {
					$taken[ $field ] = $col;
				}
			};

			// 1 and 2. A chosen template, then the matching remembered for these headers.
			$known = array(
				'template'   => is_array( $template ) && isset( $template['columns'] ) ? (array) $template['columns'] : array(),
				'remembered' => $memory ? (array) $memory['columns'] : array(),
			);
			foreach ( $known as $how => $columns ) {
				foreach ( array_keys( $cols ) as $col ) {
					$n = $norm[ $col ];
					if ( 'none' !== $cols[ $col ]['status'] || '' === $n || ! array_key_exists( $n, $columns ) ) {
						continue;
					}
					$field = (string) $columns[ $n ];
					if ( '' === $field ) {
						$set( $col, '', 'skip', $how );
					} elseif ( isset( $fields[ $field ] ) && ! isset( $taken[ $field ] ) ) {
						$set( $col, $field, 'matched', $how );
					}
				}
			}

			// 3. Own names and labels first, then synonyms.
			foreach ( array( 3 => 'name', 2 => 'synonym' ) as $score => $how ) {
				foreach ( array_keys( $cols ) as $col ) {
					$n = $norm[ $col ];
					if ( 'none' !== $cols[ $col ]['status'] || ! isset( $index[ $n ] ) ) {
						continue;
					}
					foreach ( $index[ $n ] as $field => $s ) {
						if ( $s === $score && ! isset( $taken[ $field ] ) ) {
							$set( $col, $field, 'matched', $how );
							break;
						}
					}
				}
			}

			// 4. Columns of our earlier exports that the import does not take.
			foreach ( array_keys( $cols ) as $col ) {
				if ( 'none' === $cols[ $col ]['status'] && '' !== $norm[ $col ] && in_array( $norm[ $col ], $ignored, true ) ) {
					$set( $col, '', 'skip', 'not_imported' );
				}
			}

			// 5. A column whose name contains a field name: suggested, to be checked. IDs are never guessed.
			foreach ( array_keys( $cols ) as $col ) {
				$n = $norm[ $col ];
				if ( 'none' !== $cols[ $col ]['status'] || '' === $n ) {
					continue;
				}
				$best = '';
				$len  = 0;
				foreach ( $index as $name => $by ) {
					if ( strlen( $name ) < 3 || strlen( $name ) <= $len || false === strpos( ' ' . $n . ' ', ' ' . $name . ' ' ) ) {
						continue;
					}
					foreach ( array_keys( $by ) as $field ) {
						if ( 'id' !== $field && ! isset( $taken[ $field ] ) ) {
							$best = $field;
							$len  = strlen( $name );
							break;
						}
					}
				}
				if ( '' !== $best ) {
					$set( $col, $best, 'check', 'similar' );
				}
			}

			$map     = array();
			$matched = 0;
			foreach ( $cols as $col => $c ) {
				$secret                = 'password' === $c['field'] || false !== strpos( $norm[ $col ], 'pass' );
				$cols[ $col ]['sample'] = self::sample( $rows, $col, $secret );
				if ( '' !== $c['field'] ) {
					$map[ $c['field'] ] = $col;
				}
				if ( 'matched' === $c['status'] ) {
					++$matched;
				}
			}
			return array(
				'fingerprint' => $fp,
				'columns'     => array_values( $cols ),
				'map'         => $map,
				'matched'     => $matched,
				'total'       => count( $cols ),
				'remembered'  => null !== $memory,
			);
		}

		/**
		 * AJAX: the suggested matching of the uploaded sheet, with the fields to choose from.
		 * Request: secNonce, pex_kind, pex_file, optional pex_template (Pro).
		 */
		public static function ajax_match() {
			if ( ! WPFactory_WC_PEX_Jobs::allowed() ) {
				wp_send_json_error( array(), 403 );
			}
			check_ajax_referer( 'excel_process', 'secNonce' );
			$kind = isset( $_POST['pex_kind'] ) ? sanitize_key( wp_unslash( $_POST['pex_kind'] ) ) : '';
			$proc = WPFactory_WC_PEX_Engine::processor( $kind );
			if ( ! $proc ) {
				wp_send_json_error( array( 'message' => __( 'This kind of import is not available.', 'woo-product-excel-importer' ) ) );
			}
			$path = WPFactory_WC_PEX_Uploads::path( $kind );
			if ( '' === $path ) {
				wp_send_json_error( array( 'message' => wp_strip_all_tags( WPFactory_WC_PEX_Uploads::missing() ) ) );
			}
			$rows = WPFactory_WC_PEX_Uploads::rows( $path );
			$tid  = isset( $_POST['pex_template'] ) ? sanitize_key( wp_unslash( $_POST['pex_template'] ) ) : '';
			/**
			 * A saved set of column matches to apply first (Pro templates), or null.
			 *
			 * @param array|null $template    Array with id, name, columns (normalized header => field), mode, match.
			 * @param string     $id          Template chosen on the screen ('' for none).
			 * @param string     $kind        Data type.
			 */
			$template = apply_filters( 'wpfactory_wc_pex_match_template', null, $tid, $kind );
			$template = is_array( $template ) && isset( $template['columns'] ) ? $template : null;
			$out      = self::suggest( $proc, $kind, $rows, $template );
			$fields   = array();
			foreach ( $proc->fields() as $key => $field ) {
				$fields[ $key ] = isset( $field['label'] ) ? $field['label'] : $key;
			}
			$out['fields']     = $fields;
			$out['match_keys'] = $proc->match_keys();
			$out['required']   = $proc->required_for_new();
			$out['template']   = $template ? array_intersect_key( $template, array_flip( array( 'id', 'name', 'mode', 'match', 'emails' ) ) ) : null;
			/**
			 * Saved templates of a data type for the column matching screen (Pro): list of id, name.
			 *
			 * @param array  $templates Templates.
			 * @param string $kind      Data type.
			 */
			$out['templates'] = array_values( (array) apply_filters( 'wpfactory_wc_pex_match_templates', array(), $kind ) );
			if ( $template ) {
				/* translators: %s: template name */
				$out['message'] = sprintf( __( 'Template "%s" applied. Check the highlighted columns.', 'woo-product-excel-importer' ), isset( $template['name'] ) ? $template['name'] : '' );
			} elseif ( $out['remembered'] ) {
				$out['message'] = __( 'This file has the same columns as one you imported before, so your matching from last time is filled in.', 'woo-product-excel-importer' );
			} else {
				$out['message'] = sprintf(
					/* translators: 1: matched columns, 2: all columns */
					_n( 'We matched %1$d of %2$d column by name. Check the highlighted ones; skipped columns are not imported.', 'We matched %1$d of %2$d columns by name. Check the highlighted ones; skipped columns are not imported.', $out['total'], 'woo-product-excel-importer' ),
					$out['matched'],
					$out['total']
				);
			}
			wp_send_json_success( $out );
		}
	}

endif;
