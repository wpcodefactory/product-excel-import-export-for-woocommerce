<?php
/**
 * Product Import Export with Excel & CSV for WooCommerce - Terms processor.
 *
 * Product categories, tags and attribute terms through the import engine: taxonomy, name, slug, parent (by its path
 * "Clothing > Shirts" or slug), description, category image (web address, downloaded once and reused), display type and
 * order. Existing terms are found by slug, ID or path within their taxonomy; parents are created first when a row
 * names one that is not there yet. Export with the same columns, parents before their children.
 *
 * @author  WPFactory
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPFactory_WC_PEX_Processor_Terms' ) && class_exists( 'WPFactory_WC_PEX_Processor' ) ) :

	class WPFactory_WC_PEX_Processor_Terms extends WPFactory_WC_PEX_Processor {

		/**
		 * Data type key.
		 *
		 * @var string
		 */
		public $kind = 'terms';

		/**
		 * Changes to write while saving.
		 *
		 * @var array
		 */
		private $pending = array();

		/**
		 * Taxonomies the import knows: product categories, tags and every global attribute.
		 *
		 * @return array taxonomy => names a cell may use.
		 */
		public static function taxonomies() {
			$out = array(
				'product_cat' => array( __( 'Product category', 'woo-product-excel-importer' ), 'category', 'categories', 'product categories' ),
				'product_tag' => array( __( 'Product tag', 'woo-product-excel-importer' ), 'tag', 'tags', 'product tags' ),
			);
			foreach ( wc_get_attribute_taxonomies() as $a ) {
				$out[ 'pa_' . $a->attribute_name ] = array( $a->attribute_label, $a->attribute_name );
			}
			return $out;
		}

		/**
		 * Fields.
		 */
		public function fields() {
			return $this->extend(
				array(
					'taxonomy'     => array( 'label' => __( 'Taxonomy', 'woo-product-excel-importer' ), 'type' => 'enum', 'options' => self::taxonomies(), 'fixed' => true ),
					'id'           => array( 'label' => __( 'Term ID', 'woo-product-excel-importer' ), 'type' => 'int' ),
					'name'         => array( 'label' => __( 'Name', 'woo-product-excel-importer' ), 'type' => 'title' ),
					'slug'         => array( 'label' => __( 'Slug', 'woo-product-excel-importer' ), 'type' => 'slug' ),
					'parent'       => array( 'label' => __( 'Parent', 'woo-product-excel-importer' ), 'type' => 'text', 'ref' => true ),
					'description'  => array( 'label' => __( 'Description', 'woo-product-excel-importer' ), 'type' => 'html' ),
					'image'        => array( 'label' => __( 'Image', 'woo-product-excel-importer' ), 'type' => 'text' ),
					'display_type' => array(
						'label'   => __( 'Display type', 'woo-product-excel-importer' ),
						'type'    => 'enum',
						'options' => array(
							'default'       => array( 'standard' ),
							'products'      => array(),
							'subcategories' => array(),
							'both'          => array(),
						),
					),
					'order'        => array( 'label' => __( 'Order', 'woo-product-excel-importer' ), 'type' => 'int' ),
				)
			);
		}

		/**
		 * Match keys.
		 */
		public function match_keys() {
			return array(
				'slug' => __( 'Slug', 'woo-product-excel-importer' ),
				'id'   => __( 'Term ID', 'woo-product-excel-importer' ),
				'name' => __( 'Name and parent', 'woo-product-excel-importer' ),
			);
		}

		/**
		 * A new term needs a name (its taxonomy is the Taxonomy column, else the one chosen on the screen, else
		 * product categories).
		 *
		 * @param array $values Values.
		 */
		public function required_for_new( $values = array() ) {
			return array(
				'name' => __( 'Name', 'woo-product-excel-importer' ),
			);
		}

		/**
		 * Other column names: our 3.0 categories import and other shops.
		 *
		 * @return array
		 */
		public function synonyms() {
			return array(
				'taxonomy'     => array( 'type', 'term type' ),
				'id'           => array( 'term id', 'category id' ),
				'name'         => array( 'term', 'category', 'category name', 'title' ),
				'parent'       => array( 'parent category', 'parent slug', 'parent name' ),
				'image'        => array( 'thumbnail', 'image url', 'category image' ),
				'order'        => array( 'menu order', 'position', 'sort order' ),
			);
		}

		/**
		 * The taxonomy of the row (the file may leave it out for categories).
		 *
		 * @param array|null $values Row values (default: the row being prepared).
		 * @return string
		 */
		private function taxonomy( $values = null ) {
			$values = null === $values ? $this->values : $values;
			if ( ! empty( $values['taxonomy'] ) ) {
				return $values['taxonomy'];
			}
			$chosen = (string) $this->option( 'taxonomy' );
			return ( '' !== $chosen && array_key_exists( $chosen, self::taxonomies() ) ) ? $chosen : 'product_cat';
		}

		/**
		 * A term by its path ("Clothing > Shirts") or slug in a taxonomy; 0 when none.
		 *
		 * @param string $ref      Path, slug or name.
		 * @param string $taxonomy Taxonomy.
		 * @return int
		 */
		public static function term_of( $ref, $taxonomy ) {
			$parts  = array_map( 'trim', explode( '>', (string) $ref ) );
			$parent = 0;
			$id     = 0;
			if ( 1 === count( $parts ) ) {
				$t = get_term_by( 'slug', sanitize_title( $parts[0] ), $taxonomy );
				if ( $t ) {
					return (int) $t->term_id;
				}
			}
			foreach ( $parts as $name ) {
				$found = get_terms(
					array(
						'taxonomy'   => $taxonomy,
						'name'       => $name,
						'parent'     => $parent,
						'hide_empty' => false,
						'fields'     => 'ids',
					)
				);
				if ( ! $found || is_wp_error( $found ) ) {
					return 0;
				}
				$id     = (int) $found[0];
				$parent = $id;
			}
			return $id;
		}

		/**
		 * Path of a term ("Clothing > Shirts").
		 *
		 * @param int    $id       Term id.
		 * @param string $taxonomy Taxonomy.
		 * @return string
		 */
		public static function path_of( $id, $taxonomy ) {
			$names = array();
			foreach ( array_reverse( get_ancestors( $id, $taxonomy, 'taxonomy' ) ) as $up ) {
				$u = get_term( $up, $taxonomy );
				if ( $u && ! is_wp_error( $u ) ) {
					$names[] = $u->name;
				}
			}
			$t       = get_term( $id, $taxonomy );
			$names[] = $t && ! is_wp_error( $t ) ? $t->name : '';
			return implode( ' > ', $names );
		}

		/**
		 * The existing term: by slug, ID, or name under its parent.
		 *
		 * @param string $match  Match key.
		 * @param array  $values Values.
		 */
		protected function find( $match, $values ) {
			$tax = $this->taxonomy( $values );
			if ( 'id' === $match && ! empty( $values['id'] ) ) {
				$t = get_term( (int) $values['id'], $tax );
				return ( $t && ! is_wp_error( $t ) ) ? (int) $t->term_id : 0;
			}
			if ( 'slug' === $match && ! empty( $values['slug'] ) ) {
				$t = get_term_by( 'slug', $values['slug'], $tax );
				return $t ? (int) $t->term_id : 0;
			}
			if ( ! empty( $values['name'] ) ) {
				$path = ! empty( $values['parent'] ) ? $values['parent'] . ' > ' . $values['name'] : $values['name'];
				return self::term_of( false !== strpos( (string) $values['name'], '>' ) ? $values['name'] : $path, $tax );
			}
			return 0;
		}

		/**
		 * Existing term (not used: find() decides).
		 *
		 * @param string $key   Key.
		 * @param mixed  $value Value.
		 */
		protected function find_by( $key, $value ) {
			return 0;
		}

		/**
		 * Term object.
		 *
		 * @param int $id Id.
		 */
		protected function load( $id ) {
			$t = get_term( (int) $id );
			return ( $t instanceof WP_Term ) ? $t : null;
		}

		/**
		 * New term.
		 *
		 * @param array $values Values.
		 */
		protected function blank( $values ) {
			$t           = new WP_Term( new stdClass() );
			$t->term_id  = 0;
			$t->taxonomy = $this->taxonomy( $values );
			return $t;
		}

		/**
		 * Term name for messages.
		 *
		 * @param WP_Term $t Term.
		 */
		protected function label( $t ) {
			return self::path_of( $t->term_id, $t->taxonomy );
		}

		/**
		 * Current value.
		 *
		 * @param WP_Term $t     Term.
		 * @param string  $field Field.
		 */
		protected function current( $t, $field ) {
			switch ( $field ) {
				case 'taxonomy':
					return $t->taxonomy;
				case 'id':
					return (int) $t->term_id;
				case 'name':
					return $t->name;
				case 'slug':
					return urldecode( $t->slug );
				case 'parent':
					return $t->parent ? self::path_of( $t->parent, $t->taxonomy ) : '';
				case 'description':
					return $t->description;
				case 'image':
					$img = (int) get_term_meta( $t->term_id, 'thumbnail_id', true );
					$src = $img ? (string) get_post_meta( $img, '_wc_attachment_source', true ) : '';
					return '' !== $src ? $src : ( $img ? (string) wp_get_attachment_url( $img ) : '' );
				case 'display_type':
					$d = (string) get_term_meta( $t->term_id, 'display_type', true );
					return '' === $d ? 'default' : $d;
				case 'order':
					$o = get_term_meta( $t->term_id, 'order', true );
					return '' === $o ? '' : (int) $o;
			}
			return '';
		}

		/**
		 * The parent compares as the term it names; the taxonomy of an existing term never changes.
		 *
		 * @param mixed $old   Current value.
		 * @param mixed $new   New value.
		 * @param array $field Field definition.
		 */
		protected function same( $old, $new, $field ) {
			if ( ! empty( $field['ref'] ) && null !== $new ) {
				return self::term_of( (string) $old, $this->taxonomy() ) === self::term_of( (string) $new, $this->taxonomy() );
			}
			if ( ! empty( $field['fixed'] ) ) {
				return true;
			}
			return parent::same( $old, $new, $field );
		}

		/**
		 * Rules: the taxonomy exists; a parent named in the file is in the store or added by a row above.
		 *
		 * @param array        $values Values.
		 * @param WP_Term|null $t      Existing term.
		 */
		protected function check( $values, $t ) {
			$out = array(
				'errors'   => array(),
				'warnings' => array(),
			);
			if ( ! empty( $values['parent'] ) && ! self::term_of( $values['parent'], $this->taxonomy() ) ) {
				/* translators: %s: parent path */
				$out['warnings'][] = sprintf( __( 'The parent %s is not in the store yet: it is added.', 'woo-product-excel-importer' ), $values['parent'] );
			}
			return $out;
		}

		/**
		 * Sets a field (written when saving).
		 *
		 * @param WP_Term $t     Term.
		 * @param string  $field Field.
		 * @param mixed   $value Value or null.
		 */
		protected function assign( $t, $field, $value ) {
			$this->pending[ $field ] = $value;
		}

		/**
		 * Saves a prepared row.
		 *
		 * @param array $plan From prepare().
		 * @return array
		 */
		public function apply( array $plan ) {
			$this->pending = array();
			return parent::apply( $plan );
		}

		/**
		 * The parent's id, adding the missing terms of its path.
		 *
		 * @param string $path     Path.
		 * @param string $taxonomy Taxonomy.
		 * @return int
		 */
		private function parent_id( $path, $taxonomy ) {
			$parent = 0;
			foreach ( array_filter( array_map( 'trim', explode( '>', (string) $path ) ), 'strlen' ) as $name ) {
				$found = get_terms(
					array(
						'taxonomy'   => $taxonomy,
						'name'       => $name,
						'parent'     => $parent,
						'hide_empty' => false,
						'fields'     => 'ids',
					)
				);
				if ( $found && ! is_wp_error( $found ) ) {
					$parent = (int) $found[0];
					continue;
				}
				$by_slug = ( 0 === $parent && false === strpos( (string) $path, '>' ) ) ? get_term_by( 'slug', sanitize_title( $name ), $taxonomy ) : false;
				if ( $by_slug ) {
					$parent = (int) $by_slug->term_id; // A parent cell may hold the parent's slug.
					continue;
				}
				$made   = wp_insert_term( $name, $taxonomy, array( 'parent' => $parent ) );
				$parent = is_wp_error( $made ) ? $parent : (int) $made['term_id'];
			}
			return $parent;
		}

		/**
		 * Saves the term and its meta.
		 *
		 * @param WP_Term $t      Term.
		 * @param array   $values Values.
		 */
		protected function save( $t, $values ) {
			$p    = $this->pending;
			$tax  = $t->term_id ? $t->taxonomy : $this->taxonomy( $p );
			$args = array();
			if ( array_key_exists( 'slug', $p ) && null !== $p['slug'] ) {
				$args['slug'] = $p['slug'];
			}
			if ( array_key_exists( 'description', $p ) ) {
				$args['description'] = null === $p['description'] ? '' : (string) $p['description'];
			}
			if ( array_key_exists( 'parent', $p ) ) {
				$args['parent'] = null === $p['parent'] ? 0 : $this->parent_id( $p['parent'], $tax );
			}
			if ( $t->term_id ) {
				if ( array_key_exists( 'name', $p ) && null !== $p['name'] ) {
					$args['name'] = $p['name'];
				}
				$r = wp_update_term( $t->term_id, $tax, wp_slash( $args ) );
			} else {
				$r = wp_insert_term( wp_slash( (string) $p['name'] ), $tax, wp_slash( $args ) );
			}
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$id = (int) $r['term_id'];
			if ( array_key_exists( 'display_type', $p ) && 'product_cat' === $tax ) {
				update_term_meta( $id, 'display_type', null === $p['display_type'] || 'default' === $p['display_type'] ? '' : $p['display_type'] );
			}
			if ( array_key_exists( 'order', $p ) ) {
				update_term_meta( $id, 'order', null === $p['order'] ? 0 : (int) $p['order'] );
			}
			if ( array_key_exists( 'image', $p ) && 'product_cat' === $tax ) {
				$img = null === $p['image'] ? 0 : $this->image( (string) $p['image'] );
				if ( is_wp_error( $img ) ) {
					$this->notes[] = $img->get_error_message();
				} else {
					update_term_meta( $id, 'thumbnail_id', (int) $img );
				}
			}
			return $id;
		}

		/**
		 * An image by attachment ID or web address (downloaded once, reused through _wc_attachment_source).
		 *
		 * @param string $ref ID or web address.
		 * @return int|WP_Error
		 */
		private function image( $ref ) {
			if ( ctype_digit( $ref ) && wp_get_attachment_url( (int) $ref ) ) {
				return (int) $ref;
			}
			$url = esc_url_raw( $ref, array( 'http', 'https' ) );
			if ( '' === $url ) {
				return new WP_Error( 'pex_image', __( 'The image needs a web address.', 'woo-product-excel-importer' ) );
			}
			$known = get_posts(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'any',
					'meta_key'    => '_wc_attachment_source', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'  => $url, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					'fields'      => 'ids',
					'numberposts' => 1,
				)
			);
			if ( $known ) {
				return (int) $known[0];
			}
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$id = media_sideload_image( $url, 0, null, 'id' );
			if ( is_wp_error( $id ) ) {
				/* translators: %s: web address */
				return new WP_Error( 'pex_image', sprintf( __( 'The image %s could not be downloaded.', 'woo-product-excel-importer' ), $url ) );
			}
			update_post_meta( $id, '_wc_attachment_source', $url );
			return (int) $id;
		}

		/**
		 * Terms to export: categories, tags and attribute terms, each parent before its children (filter: taxonomy).
		 *
		 * @param array $args taxonomy (list).
		 * @return int[]
		 */
		public function record_ids( $args = array() ) {
			$taxes = ! empty( $args['taxonomy'] ) ? array_intersect( (array) $args['taxonomy'], array_keys( self::taxonomies() ) ) : array_keys( self::taxonomies() );
			$out   = array();
			foreach ( $taxes as $tax ) {
				$terms = get_terms(
					array(
						'taxonomy'   => $tax,
						'hide_empty' => false,
						'orderby'    => 'term_id',
					)
				);
				if ( is_wp_error( $terms ) ) {
					continue;
				}
				$by = array();
				foreach ( $terms as $t ) {
					$by[ (int) $t->parent ][] = (int) $t->term_id;
				}
				$walk = function ( $parent ) use ( &$walk, &$out, $by ) {
					foreach ( isset( $by[ $parent ] ) ? $by[ $parent ] : array() as $id ) {
						$out[] = $id;
						$walk( $id );
					}
				};
				$walk( 0 );
			}
			return $out;
		}
	}

endif;
