<?php
/**
 * Product Import Export with Excel for WooCommerce - Products processor.
 *
 * Simple, variable, grouped and external products and variations through WC_Product, so WooCommerce's own rules apply
 * (shop price, sale dates, stock status, lookup table, variation prices). Existing products are found by SKU, ID or
 * name, only among products that are not in the trash; a variation row (a row with a parent) by SKU or ID, else by its
 * parent and attribute values. Images by web address are downloaded once and reused (meta _wc_attachment_source, as
 * WooCommerce's importer); categories with "Parent > Child" paths; attributes in numbered column groups as
 * WooCommerce's export writes them. The export writes the same columns, so an exported file imports back unchanged.
 *
 * @author  WPFactory
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPFactory_WC_PEX_Processor_Products' ) ) :

	class WPFactory_WC_PEX_Processor_Products extends WPFactory_WC_PEX_Processor {

		/**
		 * Data type key.
		 *
		 * @var string
		 */
		public $kind = 'products';

		/**
		 * Statuses a product can be found in.
		 */
		const STATUSES = array( 'publish', 'private', 'draft', 'pending', 'future' );

		/**
		 * Fields a variation does not have; a variation row ignores them.
		 */
		const NOT_FOR_VARIATIONS = array( 'name', 'slug', 'short_description', 'categories', 'tags', 'featured', 'catalog_visibility', 'reviews_allowed', 'upsell_ids', 'cross_sell_ids', 'grouped_products', 'product_url', 'button_text', 'gallery', 'purchase_note', 'sold_individually' );

		/**
		 * Attachment meta with the web address an image was downloaded from (WooCommerce's importer uses it too).
		 */
		const IMAGE_SOURCE = '_wc_attachment_source';

		/**
		 * Product meta with the ID a product had in the shop the file came from (as WooCommerce's importer stores it).
		 */
		const ORIGINAL_ID = '_original_id';

		/**
		 * Type the product is loaded as while a row changes it.
		 *
		 * @var string
		 */
		private $retype = '';

		/**
		 * Whether the row being saved creates the product.
		 *
		 * @var bool
		 */
		private $creating = false;

		/**
		 * Images and attributes of the row, written in save().
		 *
		 * @var array
		 */
		private $pending = array();

		/**
		 * Products named in the row that are further down the file: array( field, reference ).
		 *
		 * @var array
		 */
		private $waiting = array();

		/**
		 * "virtual" and "downloadable" read from the type cell.
		 *
		 * @var array
		 */
		private $type_flags = array();

		/**
		 * Number of attribute column groups (Attribute 1 name, Attribute 1 values...).
		 *
		 * @return int
		 */
		public static function attribute_count() {
			/**
			 * Number of attribute column groups the product import and export offer (default 5).
			 *
			 * @param int $count Groups.
			 */
			return max( 1, min( 50, (int) apply_filters( 'wpfactory_wc_pex_attribute_columns', 5 ) ) );
		}

		/**
		 * Fields.
		 */
		public function fields() {
			$fields = array(
				'id'                 => array( 'label' => __( 'ID', 'woo-product-excel-importer' ), 'type' => 'int' ),
				'type'               => array(
					'label'   => __( 'Type', 'woo-product-excel-importer' ),
					'type'    => 'enum',
					'options' => array(
						'simple'    => array( 'simple product' ),
						'variable'  => array( 'variable product' ),
						'grouped'   => array( 'grouped product' ),
						'external'  => array( 'external product', 'affiliate product', 'external/affiliate product', 'affiliate' ),
						'variation' => array( 'product variation' ),
					),
				),
				'parent'             => array( 'label' => __( 'Parent (SKU or ID)', 'woo-product-excel-importer' ), 'type' => 'text', 'key' => 'parent' ),
				'sku'                => array( 'label' => __( 'SKU', 'woo-product-excel-importer' ), 'type' => 'text' ),
				'name'               => array( 'label' => __( 'Name', 'woo-product-excel-importer' ), 'type' => 'title' ),
				'slug'               => array( 'label' => __( 'URL slug', 'woo-product-excel-importer' ), 'type' => 'slug' ),
				'status'             => array(
					'label'   => __( 'Status', 'woo-product-excel-importer' ),
					'type'    => 'enum',
					'options' => array(
						'publish' => array( 'published', 'public', 'active' ),
						'draft'   => array(),
						'pending' => array( 'pending review' ),
						'private' => array(),
					),
				),
				'description'        => array( 'label' => __( 'Description', 'woo-product-excel-importer' ), 'type' => 'html' ),
				'short_description'  => array( 'label' => __( 'Short description', 'woo-product-excel-importer' ), 'type' => 'html' ),
				'regular_price'      => array( 'label' => __( 'Regular price', 'woo-product-excel-importer' ), 'type' => 'price' ),
				'sale_price'         => array( 'label' => __( 'Sale price', 'woo-product-excel-importer' ), 'type' => 'price' ),
				'date_on_sale_from'  => array( 'label' => __( 'Sale starts', 'woo-product-excel-importer' ), 'type' => 'date' ),
				'date_on_sale_to'    => array( 'label' => __( 'Sale ends', 'woo-product-excel-importer' ), 'type' => 'date' ),
				'tax_status'         => array(
					'label'   => __( 'Tax status', 'woo-product-excel-importer' ),
					'type'    => 'enum',
					'options' => array(
						'taxable'  => array(),
						'shipping' => array( 'shipping only' ),
						'none'     => array( 'not taxable' ),
					),
				),
				'tax_class'          => array( 'label' => __( 'Tax class', 'woo-product-excel-importer' ), 'type' => 'text' ),
				'manage_stock'       => array( 'label' => __( 'Manage stock', 'woo-product-excel-importer' ), 'type' => 'bool' ),
				'stock_quantity'     => array( 'label' => __( 'Stock quantity', 'woo-product-excel-importer' ), 'type' => 'int' ),
				'stock_status'       => array(
					'label'   => __( 'Stock status', 'woo-product-excel-importer' ),
					'type'    => 'enum',
					'options' => array(
						'instock'     => array( 'in stock', 'available', 'yes', '1' ),
						'outofstock'  => array( 'out of stock', 'sold out', 'no', '0' ),
						'onbackorder' => array( 'on backorder', 'backorder' ),
					),
				),
				'backorders'         => array(
					'label'   => __( 'Backorders', 'woo-product-excel-importer' ),
					'type'    => 'enum',
					'options' => array(
						'no'     => array( 'do not allow', '0' ),
						'notify' => array( 'allow but notify' ),
						'yes'    => array( 'allow', '1' ),
					),
				),
				'low_stock_amount'   => array( 'label' => __( 'Low stock threshold', 'woo-product-excel-importer' ), 'type' => 'int' ),
				'sold_individually'  => array( 'label' => __( 'Sold individually', 'woo-product-excel-importer' ), 'type' => 'bool' ),
				'weight'             => array( 'label' => __( 'Weight', 'woo-product-excel-importer' ), 'type' => 'decimal' ),
				'length'             => array( 'label' => __( 'Length', 'woo-product-excel-importer' ), 'type' => 'decimal' ),
				'width'              => array( 'label' => __( 'Width', 'woo-product-excel-importer' ), 'type' => 'decimal' ),
				'height'             => array( 'label' => __( 'Height', 'woo-product-excel-importer' ), 'type' => 'decimal' ),
				'shipping_class'     => array( 'label' => __( 'Shipping class', 'woo-product-excel-importer' ), 'type' => 'text' ),
				'purchase_note'      => array( 'label' => __( 'Purchase note', 'woo-product-excel-importer' ), 'type' => 'html' ),
				'menu_order'         => array( 'label' => __( 'Catalog order', 'woo-product-excel-importer' ), 'type' => 'int' ),
				'featured'           => array( 'label' => __( 'Featured', 'woo-product-excel-importer' ), 'type' => 'bool' ),
				'catalog_visibility' => array(
					'label'   => __( 'Visibility', 'woo-product-excel-importer' ),
					'type'    => 'enum',
					'options' => array(
						'visible' => array( 'shop and search results' ),
						'catalog' => array( 'shop only' ),
						'search'  => array( 'search results only' ),
						'hidden'  => array(),
					),
				),
				'reviews_allowed'    => array( 'label' => __( 'Reviews allowed', 'woo-product-excel-importer' ), 'type' => 'bool' ),
				'virtual'            => array( 'label' => __( 'Virtual', 'woo-product-excel-importer' ), 'type' => 'bool' ),
				'downloadable'       => array( 'label' => __( 'Downloadable', 'woo-product-excel-importer' ), 'type' => 'bool' ),
				'download_limit'     => array( 'label' => __( 'Download limit', 'woo-product-excel-importer' ), 'type' => 'int' ),
				'download_expiry'    => array( 'label' => __( 'Download expiry (days)', 'woo-product-excel-importer' ), 'type' => 'int' ),
				'categories'         => array( 'label' => __( 'Categories', 'woo-product-excel-importer' ), 'type' => 'terms', 'taxonomy' => 'product_cat' ),
				'tags'               => array( 'label' => __( 'Tags', 'woo-product-excel-importer' ), 'type' => 'terms', 'taxonomy' => 'product_tag' ),
				'upsell_ids'         => array( 'label' => __( 'Upsells', 'woo-product-excel-importer' ), 'type' => 'products' ),
				'cross_sell_ids'     => array( 'label' => __( 'Cross-sells', 'woo-product-excel-importer' ), 'type' => 'products' ),
				'date_created'       => array( 'label' => __( 'Date created', 'woo-product-excel-importer' ), 'type' => 'date' ),
				'grouped_products'   => array( 'label' => __( 'Grouped products', 'woo-product-excel-importer' ), 'type' => 'products' ),
				'product_url'        => array( 'label' => __( 'External URL', 'woo-product-excel-importer' ), 'type' => 'url' ),
				'button_text'        => array( 'label' => __( 'Button text', 'woo-product-excel-importer' ), 'type' => 'text' ),
				'image'              => array( 'label' => __( 'Main image', 'woo-product-excel-importer' ), 'type' => 'images', 'single' => true ),
				'gallery'            => array( 'label' => __( 'Gallery images', 'woo-product-excel-importer' ), 'type' => 'images' ),
				'images'             => array( 'label' => __( 'Images (first is the main image)', 'woo-product-excel-importer' ), 'type' => 'images' ),
			);
			if ( method_exists( 'WC_Product', 'get_global_unique_id' ) ) {
				// WooCommerce 9.2 and later: the product's own "GTIN, UPC, EAN, or ISBN" field, right after the SKU.
				$at     = (int) array_search( 'sku', array_keys( $fields ), true ) + 1;
				$fields = array_slice( $fields, 0, $at, true )
					+ array( 'global_unique_id' => array( 'label' => __( 'GTIN, UPC, EAN, or ISBN', 'woo-product-excel-importer' ), 'type' => 'text' ) )
					+ array_slice( $fields, $at, null, true );
			}
			for ( $n = 1; $n <= self::attribute_count(); $n++ ) {
				/* translators: %d: attribute number */
				$fields[ "attribute_{$n}_name" ] = array( 'label' => sprintf( __( 'Attribute %d name', 'woo-product-excel-importer' ), $n ), 'type' => 'text', 'ci' => true );
				/* translators: %d: attribute number */
				$fields[ "attribute_{$n}_values" ] = array( 'label' => sprintf( __( 'Attribute %d values', 'woo-product-excel-importer' ), $n ), 'type' => 'list', 'ci' => true );
				/* translators: %d: attribute number */
				$fields[ "attribute_{$n}_visible" ] = array( 'label' => sprintf( __( 'Attribute %d visible', 'woo-product-excel-importer' ), $n ), 'type' => 'bool' );
				/* translators: %d: attribute number */
				$fields[ "attribute_{$n}_global" ] = array( 'label' => sprintf( __( 'Attribute %d global', 'woo-product-excel-importer' ), $n ), 'type' => 'bool' );
				/* translators: %d: attribute number */
				$fields[ "attribute_{$n}_default" ] = array( 'label' => sprintf( __( 'Attribute %d default', 'woo-product-excel-importer' ), $n ), 'type' => 'text', 'ci' => true );
			}
			return $this->extend( $fields );
		}

		/**
		 * Match keys.
		 */
		public function match_keys() {
			return array(
				'sku'  => __( 'SKU', 'woo-product-excel-importer' ),
				'id'   => __( 'ID', 'woo-product-excel-importer' ),
				'name' => __( 'Name', 'woo-product-excel-importer' ),
			);
		}

		/**
		 * A new product needs a name.
		 */
		public function required_for_new( $values = array() ) {
			if ( isset( $values['type'] ) && 'variation' === $values['type'] ) {
				return array(); // A variation is named after its parent.
			}
			return array( 'name' => __( 'Name', 'woo-product-excel-importer' ) );
		}

		/**
		 * Other column names: our exports (3.0 and earlier), WooCommerce's CSV export, Shopify and other shops.
		 *
		 * @return array
		 */
		public function synonyms() {
			return array(
				'id'                 => array( 'post id' ),
				'sku'                => array( 'product sku', 'variant sku', 'item sku', 'article number', 'item number', 'part number', 'product code', 'item code', 'reference' ),
				'global_unique_id'   => array( 'gtin', 'upc', 'isbn', 'gtin upc ean isbn', 'global unique id', 'barcode', 'variant barcode' ),
				'name'               => array( 'title', 'product name', 'product title', 'post title', 'item name' ),
				'slug'               => array( 'post name', 'handle', 'permalink' ),
				'status'             => array( 'post status', 'product status' ),
				'description'        => array( 'content', 'post content', 'long description', 'body', 'body html', 'product description', 'full description' ),
				'short_description'  => array( 'excerpt', 'post excerpt', 'summary', 'short desc' ),
				'regular_price'      => array( 'price', 'list price', 'retail price', 'normal price', 'variant price' ),
				'sale_price'         => array( 'special price', 'discount price', 'discounted price', 'offer price', 'promo price' ),
				'date_on_sale_from'  => array( 'sale starts', 'date sale price starts', 'sale price dates from', 'sale start', 'sale from', 'special price from', 'special from date' ),
				'date_on_sale_to'    => array( 'sale ends', 'date sale price ends', 'sale price dates to', 'sale end', 'sale to', 'special price to', 'special to date' ),
				'manage_stock'       => array( 'track stock', 'track inventory', 'manage inventory' ),
				'stock_quantity'     => array( 'stock', 'stock qty', 'quantity', 'qty', 'inventory', 'inventory quantity', 'variant inventory qty', 'quantity in stock', 'stock level', 'on hand' ),
				'stock_status'       => array( 'in stock', 'is in stock', 'availability' ),
				'backorders'         => array( 'backorders allowed', 'allow backorders' ),
				'low_stock_amount'   => array( 'low stock threshold', 'low stock amount', 'low stock' ),
				'weight'             => array( 'product weight', 'shipping weight' ),
				'purchase_note'      => array( 'purchase notes' ),
				'menu_order'         => array( 'catalog order', 'position', 'sort order' ),
				'featured'           => array( 'is featured' ),
				'catalog_visibility' => array( 'visibility in catalog', 'catalog visibility' ),
				'reviews_allowed'    => array( 'allow customer reviews', 'allow reviews', 'comment status' ),
				'virtual'            => array( 'is virtual' ),
				'downloadable'       => array( 'is downloadable' ),
				'download_expiry'    => array( 'download expiry days' ),
				'categories'         => array( 'category', 'product cat', 'product categories', 'product category', 'collection', 'collections' ),
				'tags'               => array( 'tag', 'product tag', 'product tags' ),
				'upsell_ids'         => array( 'upsell', 'up sells', 'upsell skus' ),
				'cross_sell_ids'     => array( 'crosssell ids', 'cross sell ids', 'crosssells', 'cross sell', 'cross sell skus' ),
				'date_created'       => array( 'created', 'created at', 'post date', 'date published', 'published at' ),
				'type'               => array( 'product type' ),
				'parent'             => array( 'parent id', 'parent sku', 'parent product', 'variation parent' ),
				'grouped_products'   => array( 'children', 'child products', 'grouped' ),
				'product_url'        => array( 'external url', 'product url', 'affiliate url', 'affiliate link', 'buy url' ),
				'button_text'        => array( 'buy button text' ),
				'image'              => array( 'image', 'image url', 'image src', 'featured image', 'main image', 'thumbnail', 'thumbnail id', 'picture', 'photo' ),
				'gallery'            => array( 'gallery', 'product image gallery', 'gallery image urls', 'additional images', 'more images' ),
				'images'             => array( 'all images', 'image urls', 'pictures', 'photos' ),
			) + $this->attribute_synonyms();
		}

		/**
		 * Attribute column names in WooCommerce's export ("Attribute 1 value(s)") and Shopify's ("Option1 Name").
		 *
		 * @return array
		 */
		private function attribute_synonyms() {
			$out = array();
			for ( $n = 1; $n <= self::attribute_count(); $n++ ) {
				$out[ "attribute_{$n}_name" ]   = array( "option{$n} name", "option {$n} name", "attribute name {$n}" );
				$out[ "attribute_{$n}_values" ] = array( "attribute {$n} value", "option{$n} value", "option {$n} value", "option{$n} values", "attribute value {$n}" );
			}
			return $out;
		}

		/**
		 * Columns of our earlier product exports that this import does not take.
		 *
		 * @return array
		 */
		public function not_imported() {
			return array( 'post type' );
		}

		/**
		 * Existing product (not a variation).
		 *
		 * @param string $key   Match key.
		 * @param mixed  $value Value.
		 */
		protected function find_by( $key, $value ) {
			if ( 'id' === $key ) {
				$p = wc_get_product( (int) $value );
				return ( $p && in_array( $p->get_status(), self::STATUSES, true ) && ! $p->is_type( 'variation' ) ) ? $p->get_id() : 0;
			}
			if ( 'sku' === $key ) {
				$id = wc_get_product_id_by_sku( (string) $value );
				$p  = $id ? wc_get_product( $id ) : null;
				return ( $p && ! $p->is_type( 'variation' ) ) ? (int) $id : 0;
			}
			$ids = get_posts(
				array(
					'post_type'        => 'product',
					'title'            => (string) $value,
					'post_status'      => self::STATUSES,
					'fields'           => 'ids',
					'numberposts'      => 2,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- an exact lookup by key; translation and query filters must not change it.
				)
			);
			if ( count( $ids ) > 1 ) {
				/* translators: %s: product name */
				return new WP_Error( 'pex_ambiguous', sprintf( __( 'More than one product is called "%s"; match by SKU or ID instead.', 'woo-product-excel-importer' ), $value ) );
			}
			return $ids ? (int) $ids[0] : 0;
		}

		/**
		 * The existing product or variation a row is about. A variation is found by SKU or ID, else by its parent and
		 * attribute values (WooCommerce's own export often leaves variation SKUs empty).
		 *
		 * @param string $match  Match key.
		 * @param array  $values Parsed values.
		 * @return int|WP_Error
		 */
		protected function find( $match, $values ) {
			if ( ! isset( $values['type'] ) || 'variation' !== $values['type'] ) {
				return parent::find( $match, $values );
			}
			foreach ( array( 'sku', 'id' ) as $key ) {
				if ( $key !== $match || empty( $values[ $key ] ) ) {
					continue;
				}
				$id = 'sku' === $key ? (int) wc_get_product_id_by_sku( (string) $values['sku'] ) : (int) $values['id'];
				$p  = $id ? wc_get_product( $id ) : null;
				if ( $p && $p->is_type( 'variation' ) ) {
					return $id;
				}
			}
			$parent = $this->parent_id( $values );
			$pp     = $parent ? wc_get_product( $parent ) : null;
			$pairs  = $pp ? $this->variation_pairs( $values, $pp ) : array();
			if ( ! $pairs ) {
				return 0;
			}
			foreach ( $pp->get_children() as $child ) {
				$v = wc_get_product( $child );
				if ( $v && $this->same_pairs( $pairs, $v->get_attributes( 'edit' ) ) ) {
					return (int) $child;
				}
			}
			return 0;
		}

		/**
		 * Product object; during an import that changes the type, the object of the new type.
		 *
		 * @param int $id Id.
		 */
		protected function load( $id ) {
			if ( '' !== $this->retype ) {
				$class = WC_Product_Factory::get_product_classname( $id, $this->retype );
				if ( $class && class_exists( $class ) ) {
					return new $class( $id );
				}
			}
			$p = wc_get_product( $id );
			return $p ? $p : null;
		}

		/**
		 * New product of the row's type (simple when the row has none); a variation gets its parent.
		 *
		 * @param array $values Values.
		 */
		protected function blank( $values ) {
			$type  = isset( $values['type'] ) ? $values['type'] : 'simple';
			$class = WC_Product_Factory::get_product_classname( 0, $type );
			$p     = ( $class && class_exists( $class ) ) ? new $class() : new WC_Product_Simple();
			$p->set_status( 'publish' );
			if ( $p->is_type( 'variation' ) ) {
				$p->set_parent_id( $this->parent_id( $values ) );
			}
			$this->creating = true;
			return $p;
		}

		/**
		 * Saves a prepared row (keeps track of a type change and of images, attributes and links to save).
		 *
		 * @param array $plan From prepare().
		 * @return array
		 */
		public function apply( array $plan ) {
			$this->retype   = ( 'update' === $plan['action'] && isset( $plan['changes']['type'], $plan['values']['type'] ) ) ? (string) $plan['values']['type'] : '';
			$this->creating = false;
			$this->pending  = array();
			$this->waiting  = array();
			$out            = parent::apply( $plan );
			$this->retype   = '';
			return $out;
		}

		/**
		 * Product name.
		 *
		 * @param WC_Product $object Product.
		 */
		protected function label( $object ) {
			return $object->get_name();
		}

		/**
		 * Name of a product that does not exist yet; a variation is named after its parent and values.
		 *
		 * @param array $values Parsed values.
		 */
		protected function label_for_new( $values ) {
			if ( ! isset( $values['type'] ) || 'variation' !== $values['type'] ) {
				return parent::label_for_new( $values );
			}
			$parent = $this->parent_id( $values );
			$name   = $parent ? wc_get_product( $parent )->get_name() : ( isset( $values['parent'] ) ? (string) $values['parent'] : '' );
			$at     = $parent ? 0 : $this->in_file( $name, true );
			if ( $at && isset( $this->opts['map']['name'], $this->opts['rows'][ $at ][ $this->opts['map']['name'] ] ) && '' !== trim( (string) $this->opts['rows'][ $at ][ $this->opts['map']['name'] ] ) ) {
				$name = trim( (string) $this->opts['rows'][ $at ][ $this->opts['map']['name'] ] ); // The parent is added by a row above.
			}
			$picked = array();
			for ( $n = 1; $n <= self::attribute_count(); $n++ ) {
				if ( ! empty( $values[ "attribute_{$n}_values" ] ) ) {
					$picked[] = (string) reset( $values[ "attribute_{$n}_values" ] );
				}
			}
			/* translators: 1: product name, 2: attribute values, for example "Red, L" */
			return $picked ? sprintf( __( '%1$s, variation %2$s', 'woo-product-excel-importer' ), $name, implode( ', ', $picked ) ) : sprintf( __( '%s, new variation', 'woo-product-excel-importer' ), $name );
		}

		/**
		 * Reads a cell. The type cell may also say "virtual" and "downloadable", as WooCommerce's export writes it
		 * ("simple, virtual").
		 *
		 * @param string $key   Field key.
		 * @param mixed  $raw   Cell.
		 * @param array  $field Field definition.
		 * @return mixed|WP_Error
		 */
		protected function parse( $key, $raw, $field ) {
			if ( 'type' !== $key ) {
				return parent::parse( $key, $raw, $field );
			}
			$type  = null;
			$flags = array();
			foreach ( self::split( is_scalar( $raw ) ? (string) $raw : '' ) as $part ) {
				$n = strtolower( $part );
				if ( in_array( $n, array( 'virtual', 'downloadable' ), true ) ) {
					$flags[ $n ] = true;
					continue;
				}
				$type = self::enum( $part, $field['options'] );
				if ( null === $type ) {
					break;
				}
			}
			if ( null === $type ) {
				/* translators: %s: allowed values */
				return new WP_Error( 'pex_enum', sprintf( __( 'needs one of: %s', 'woo-product-excel-importer' ), implode( ', ', array_keys( $field['options'] ) ) ) );
			}
			$this->type_flags = $flags;
			return $type;
		}

		/**
		 * A row with a parent is a variation: it keeps only the fields a variation has. A parent equal to the row's
		 * own ID (our 3.0 Pro export writes one for every product) is no parent.
		 *
		 * @param array $values Parsed values.
		 * @return array|WP_Error
		 */
		protected function adjust( $values ) {
			foreach ( $this->type_flags as $flag => $on ) {
				if ( ! array_key_exists( $flag, $values ) ) {
					$values[ $flag ] = $on;
				}
			}
			$this->type_flags = array();
			if ( array_key_exists( 'parent', $values ) ) {
				$ref = strtolower( trim( (string) $values['parent'] ) );
				$own = isset( $values['id'] ) ? (string) $values['id'] : '';
				if ( '' === $ref || '0' === $ref || ( '' !== $own && in_array( $ref, array( $own, 'id:' . $own ), true ) ) ) {
					unset( $values['parent'] );
				}
			}
			$type = isset( $values['type'] ) ? $values['type'] : '';
			if ( '' !== $type && 'variation' !== $type && ! empty( $values['parent'] ) ) {
				return new WP_Error( 'pex_parent', __( 'Only a variation has a parent product. Leave Parent empty or set the type to variation.', 'woo-product-excel-importer' ) );
			}
			if ( 'variation' === $type || ( '' === $type && ! empty( $values['parent'] ) ) ) {
				$values['type'] = 'variation';
				if ( array_key_exists( 'images', $values ) && ! array_key_exists( 'image', $values ) ) {
					$values['image'] = null === $values['images'] ? null : array_slice( (array) $values['images'], 0, 1 );
				}
				$drop = array_merge( self::NOT_FOR_VARIATIONS, array( 'images' ) );
				for ( $n = 1; $n <= self::attribute_count(); $n++ ) {
					$drop = array_merge( $drop, array( "attribute_{$n}_visible", "attribute_{$n}_global", "attribute_{$n}_default" ) );
				}
				$values = array_diff_key( $values, array_flip( $drop ) );
				if ( isset( $values['status'] ) && 'publish' !== $values['status'] ) {
					$values['status'] = 'private'; // A variation is enabled (published) or disabled (private).
				}
			}
			return $values;
		}

		/**
		 * Current value.
		 *
		 * @param WC_Product $p     Product.
		 * @param string     $field Field.
		 */
		protected function current( $p, $field ) {
			if ( preg_match( '/^attribute_(\d+)_(name|values|visible|global|default)$/', $field, $m ) ) {
				return $this->attribute_value( $p, (int) $m[1], $m[2] );
			}
			switch ( $field ) {
				case 'id':
					return $p->get_id();
				case 'type':
					return $p->get_type();
				case 'parent':
					return $p->get_parent_id( 'edit' ) ? (string) $p->get_parent_id( 'edit' ) : '';
				case 'grouped_products':
					return $p->is_type( 'grouped' ) ? array_map( 'strval', $p->get_children( 'edit' ) ) : array();
				case 'image':
					return $p->get_image_id( 'edit' ) ? (string) wp_get_attachment_url( $p->get_image_id( 'edit' ) ) : '';
				case 'gallery':
					return array_values( array_filter( array_map( 'wp_get_attachment_url', $p->get_gallery_image_ids( 'edit' ) ) ) );
				case 'images':
					return array_values( array_filter( array_merge( array( $this->current( $p, 'image' ) ), $this->current( $p, 'gallery' ) ) ) );
				case 'categories':
				case 'tags':
					$ids = 'categories' === $field ? $p->get_category_ids( 'edit' ) : $p->get_tag_ids( 'edit' );
					return array_map(
						function ( $id ) {
							$t = get_term( $id );
							return $t && ! is_wp_error( $t ) ? $t->name : (string) $id;
						},
						$ids
					);
				case 'shipping_class':
					$t = $p->get_shipping_class_id( 'edit' ) ? get_term( $p->get_shipping_class_id( 'edit' ) ) : null;
					return $t && ! is_wp_error( $t ) ? $t->name : '';
				case 'upsell_ids':
				case 'cross_sell_ids':
					return array_map( 'strval', 'upsell_ids' === $field ? $p->get_upsell_ids( 'edit' ) : $p->get_cross_sell_ids( 'edit' ) );
				case 'date_on_sale_from':
				case 'date_on_sale_to':
				case 'date_created':
					$dt = call_user_func( array( $p, 'get_' . $field ), 'edit' );
					return $dt ? $dt->date( 'Y-m-d H:i:s' ) : '';
				default:
					$getter = 'get_' . $field;
					return is_callable( array( $p, $getter ) ) ? $p->$getter( 'edit' ) : '';
			}
		}

		/**
		 * Sets a field. Images, attributes, the type and the parent are written in save().
		 *
		 * @param WC_Product $p     Product.
		 * @param string     $field Field.
		 * @param mixed      $value Value or null to clear.
		 */
		protected function assign( $p, $field, $value ) {
			if ( 0 === strpos( $field, 'attribute_' ) ) {
				$this->pending['attributes'] = true;
				return;
			}
			switch ( $field ) {
				case 'id':
				case 'type':
					return; // The id finds the product; the type picks its class when it is created or loaded.
				case 'parent':
					if ( $p->is_type( 'variation' ) && null !== $value ) {
						$id = $this->ref_id( $value );
						if ( $id ) {
							$p->set_parent_id( $id );
						}
					}
					return;
				case 'image':
				case 'gallery':
				case 'images':
					$this->pending[ $field ] = $value;
					return;
				case 'grouped_products':
					if ( $p->is_type( 'grouped' ) ) {
						$p->set_children( null === $value ? array() : $this->link_ids( $value, $field ) );
					}
					return;
				case 'categories':
				case 'tags':
					$ids = $this->term_ids( null === $value ? array() : $value, 'categories' === $field ? 'product_cat' : 'product_tag' );
					if ( 'categories' === $field ) {
						$p->set_category_ids( $ids );
					} else {
						$p->set_tag_ids( $ids );
					}
					return;
				case 'shipping_class':
					$id = 0;
					if ( null !== $value ) {
						$t  = get_term_by( 'slug', sanitize_title( $value ), 'product_shipping_class' );
						$t  = $t ? $t : get_term_by( 'name', $value, 'product_shipping_class' );
						$id = $t ? $t->term_id : 0;
					}
					$p->set_shipping_class_id( $id );
					return;
				case 'upsell_ids':
				case 'cross_sell_ids':
					$ids = null === $value ? array() : $this->link_ids( $value, $field );
					if ( 'upsell_ids' === $field ) {
						$p->set_upsell_ids( $ids );
					} else {
						$p->set_cross_sell_ids( $ids );
					}
					return;
				case 'stock_quantity':
					if ( null !== $value ) {
						$p->set_manage_stock( true );
					}
					$p->set_stock_quantity( null === $value ? null : $value );
					return;
				case 'status':
					$p->set_status( null === $value ? 'draft' : $value );
					return;
				case 'tax_status':
				case 'stock_status':
				case 'backorders':
				case 'catalog_visibility':
					if ( null !== $value ) {
						$setter = 'set_' . $field;
						$p->$setter( $value );
					}
					return;
				default:
					$setter = 'set_' . $field;
					if ( is_callable( array( $p, $setter ) ) ) {
						$p->$setter( null === $value ? '' : $value );
					}
			}
		}

		/**
		 * Saves the product: a variation under its variable parent (the parent gets the attribute values the
		 * variation uses), then images (downloaded once per web address), links to rows further down the file.
		 *
		 * @param WC_Product $p      Product.
		 * @param array      $values Values.
		 */
		protected function save( $p, $values ) {
			$variation = $p->is_type( 'variation' );
			$parent    = null;
			if ( $variation ) {
				$pid    = $p->get_parent_id( 'edit' ) ? $p->get_parent_id( 'edit' ) : $this->parent_id( $this->values );
				$parent = $pid ? wc_get_product( $pid ) : null;
				if ( ! $parent ) {
					/* translators: %s: SKU or ID of the parent product */
					return new WP_Error( 'pex_parent', sprintf( __( 'The parent product %s is not in your store.', 'woo-product-excel-importer' ), isset( $this->values['parent'] ) ? $this->values['parent'] : '' ) );
				}
				if ( ! $parent->is_type( 'variable' ) ) {
					/* translators: %s: product name */
					return new WP_Error( 'pex_parent', sprintf( __( 'The parent product %s is not a variable product. Set its type to variable first.', 'woo-product-excel-importer' ), $parent->get_name() ) );
				}
				$p->set_parent_id( $parent->get_id() );
			} elseif ( '' === $p->get_name( 'edit' ) ) {
				return new WP_Error( 'pex_name', __( 'A product needs a name.', 'woo-product-excel-importer' ) );
			}
			$sku = $p->get_sku( 'edit' );
			if ( '' !== $sku ) {
				$other = wc_get_product_id_by_sku( $sku );
				if ( $other && $other !== $p->get_id() ) {
					/* translators: %s: SKU */
					return new WP_Error( 'pex_sku', sprintf( __( 'Another product already has the SKU %s.', 'woo-product-excel-importer' ), $sku ) );
				}
			}
			if ( ! empty( $this->pending['attributes'] ) ) {
				if ( $variation ) {
					$this->variation_attributes( $p, $parent );
				} else {
					$this->product_attributes( $p );
				}
			}
			$id = $p->save();
			if ( ! $id ) {
				return new WP_Error( 'pex_save', __( 'The product could not be saved.', 'woo-product-excel-importer' ) );
			}
			if ( $this->creating && ! empty( $this->values['id'] ) && (int) $this->values['id'] !== (int) $id ) {
				// The ID the product had in the shop the file comes from, so "id:123" links in the file find it.
				update_post_meta( $id, self::ORIGINAL_ID, (string) (int) $this->values['id'] );
			}
			if ( array_intersect_key( $this->pending, array_flip( array( 'image', 'gallery', 'images' ) ) ) ) {
				$this->save_images( $p );
				$p->save();
			}
			if ( $variation ) {
				WC_Product_Variable::sync( $parent->get_id() );
				wc_delete_product_transients( $parent->get_id() );
			}
			$this->remember_waiting( $id );
			$this->link_waiting( $p );
			return $id;
		}

		/**
		 * Rules: a sale price below the regular price, sale dates in order, a SKU no other product has, a variation's
		 * parent in the store or earlier in the file, image references that can be used; products named in upsells,
		 * cross-sells or grouped products that are neither in the store nor in the file are reported.
		 *
		 * @param array           $values Values that will be written.
		 * @param WC_Product|null $p      Existing product or null.
		 */
		protected function check( $values, $p ) {
			$out     = array(
				'errors'   => array(),
				'warnings' => array(),
			);
			$row     = $this->values;
			$type    = isset( $row['type'] ) ? $row['type'] : ( $p ? $p->get_type() : 'simple' );
			if ( $p && ( 'variation' === $type ) !== $p->is_type( 'variation' ) ) {
				$out['errors'][] = __( 'A product cannot become a variation, and a variation cannot become a product.', 'woo-product-excel-importer' );
			}
			if ( $p && isset( $values['type'] ) && $p->is_type( 'variable' ) && 'variable' !== $values['type'] && $p->get_children() ) {
				$count           = count( $p->get_children() );
				/* translators: %d: number of variations */
				$out['warnings'][] = sprintf( _n( 'This variable product has %d variation; as another type it is no longer sold.', 'This variable product has %d variations; as another type they are no longer sold.', $count, 'woo-product-excel-importer' ), $count );
			}
			if ( 'variation' === $type && ! $p ) {
				$parent = $this->parent_id( $row );
				$ref    = isset( $row['parent'] ) ? (string) $row['parent'] : '';
				if ( ! $parent && ! $this->in_file( $ref, true ) ) {
					/* translators: %s: SKU or ID of the parent product */
					$out['errors'][] = sprintf( __( 'The parent product %s is not in your store or in an earlier row of this file.', 'woo-product-excel-importer' ), $ref );
				} elseif ( $parent && ! wc_get_product( $parent )->is_type( 'variable' ) && ! $this->in_file( $ref, true ) ) {
					/* translators: %s: product name */
					$out['errors'][] = sprintf( __( 'The parent product %s is not a variable product. Set its type to variable first.', 'woo-product-excel-importer' ), wc_get_product( $parent )->get_name() );
				}
			}
			$regular = array_key_exists( 'regular_price', $values ) ? $values['regular_price'] : ( $p ? $p->get_regular_price( 'edit' ) : '' );
			$sale    = array_key_exists( 'sale_price', $values ) ? $values['sale_price'] : ( $p ? $p->get_sale_price( 'edit' ) : '' );
			if ( null !== $sale && '' !== (string) $sale && null !== $regular && '' !== (string) $regular && (float) $sale >= (float) $regular ) {
				/* translators: 1: sale price, 2: regular price */
				$out['errors'][] = sprintf( __( 'The sale price %1$s is not below the regular price %2$s.', 'woo-product-excel-importer' ), $sale, $regular );
			}
			$from = array_key_exists( 'date_on_sale_from', $values ) ? $values['date_on_sale_from'] : ( $p && $p->get_date_on_sale_from( 'edit' ) ? $p->get_date_on_sale_from( 'edit' )->date( 'Y-m-d H:i:s' ) : '' );
			$to   = array_key_exists( 'date_on_sale_to', $values ) ? $values['date_on_sale_to'] : ( $p && $p->get_date_on_sale_to( 'edit' ) ? $p->get_date_on_sale_to( 'edit' )->date( 'Y-m-d H:i:s' ) : '' );
			if ( $from && $to && strtotime( (string) $to ) < strtotime( (string) $from ) ) {
				$out['errors'][] = __( 'The sale ends before it starts.', 'woo-product-excel-importer' );
			}
			if ( ! empty( $values['sku'] ) ) {
				$other = wc_get_product_id_by_sku( $values['sku'] );
				if ( $other && ( ! $p || $other !== $p->get_id() ) ) {
					/* translators: %s: SKU */
					$out['errors'][] = sprintf( __( 'Another product already has the SKU %s.', 'woo-product-excel-importer' ), $values['sku'] );
				}
			}
			if ( ! empty( $values['global_unique_id'] ) && function_exists( 'wc_get_product_id_by_global_unique_id' ) ) {
				$other = (int) wc_get_product_id_by_global_unique_id( (string) $values['global_unique_id'] );
				if ( $other && ( ! $p || $other !== $p->get_id() ) ) {
					/* translators: %s: GTIN, UPC, EAN or ISBN */
					$out['errors'][] = sprintf( __( 'Another product already has the GTIN, UPC, EAN, or ISBN %s.', 'woo-product-excel-importer' ), $values['global_unique_id'] );
				}
			}
			foreach ( array( 'image', 'gallery', 'images' ) as $field ) {
				foreach ( ! empty( $values[ $field ] ) ? (array) $values[ $field ] : array() as $ref ) {
					$ref = trim( (string) $ref );
					if ( ctype_digit( $ref ) && ! $this->known_image( $ref ) ) {
						/* translators: %s: attachment id */
						$out['errors'][] = sprintf( __( 'Image %s is not in your media library.', 'woo-product-excel-importer' ), $ref );
					} elseif ( ! ctype_digit( $ref ) && '' === esc_url_raw( $ref, array( 'http', 'https' ) ) ) {
						/* translators: %s: cell value */
						$out['errors'][] = sprintf( __( '%s is not the web address of an image.', 'woo-product-excel-importer' ), $ref );
					}
				}
			}
			$fields = $this->fields();
			foreach ( array( 'upsell_ids', 'cross_sell_ids', 'grouped_products' ) as $field ) {
				if ( ! empty( $values[ $field ] ) ) {
					$missing = array();
					foreach ( $values[ $field ] as $ref ) {
						if ( ! $this->ref_id( $ref ) && ! $this->in_file( $ref, false ) ) {
							$missing[] = $ref;
						}
					}
					if ( $missing ) {
						/* translators: 1: column name, 2: list of SKUs or ids */
						$out['warnings'][] = sprintf( __( '%1$s not in the store, left out: %2$s.', 'woo-product-excel-importer' ), $fields[ $field ]['label'], implode( ', ', $missing ) );
					}
				}
			}
			return $out;
		}

		/**
		 * Categories and tags compare by name (the last part of a "Parent > Child" path); products compare by product;
		 * images by file; attribute names case blind.
		 *
		 * @param mixed $old   Current value.
		 * @param mixed $new   New value.
		 * @param array $field Field definition.
		 */
		protected function same( $old, $new, $field ) {
			if ( 'terms' === $field['type'] && is_array( $new ) ) {
				$new = array_map(
					function ( $path ) {
						$parts = array_map( 'trim', explode( '>', $path ) );
						return strtolower( end( $parts ) );
					},
					$new
				);
				$old = array_map( 'strtolower', (array) $old );
			}
			if ( 'products' === $field['type'] && is_array( $new ) ) {
				$new = array_map( 'strval', $this->product_ids( $new ) );
			}
			if ( 'parent' === ( isset( $field['key'] ) ? $field['key'] : '' ) && null !== $new ) {
				return (string) $old === (string) $this->ref_id( $new );
			}
			if ( 'images' === $field['type'] && is_array( $new ) ) {
				$new = array_map(
					function ( $ref ) {
						$id = $this->known_image( trim( (string) $ref ) );
						return $id ? (string) wp_get_attachment_url( $id ) : (string) $ref;
					},
					! empty( $field['single'] ) ? array_slice( $new, 0, 1 ) : $new
				);
				return array_values( array_filter( array_map( 'strval', (array) $old ), 'strlen' ) ) === $new;
			}
			if ( ! empty( $field['ci'] ) && null !== $new ) {
				$old = is_array( $old ) ? array_map( 'strtolower', array_map( 'strval', $old ) ) : strtolower( (string) $old );
				$new = is_array( $new ) ? array_map( 'strtolower', array_map( 'strval', $new ) ) : strtolower( (string) $new );
			}
			return parent::same( $old, $new, $field );
		}

		/**
		 * Term ids for names; "Parent > Child" paths create the parents; missing terms are created.
		 *
		 * @param array  $names    Names or paths.
		 * @param string $taxonomy Taxonomy.
		 */
		protected function term_ids( $names, $taxonomy ) {
			$ids = array();
			foreach ( $names as $path ) {
				$parent = 0;
				foreach ( array_map( 'trim', explode( '>', $path ) ) as $name ) {
					if ( '' === $name ) {
						continue;
					}
					$found = term_exists( $name, $taxonomy, $parent );
					if ( ! $found ) {
						$found = wp_insert_term( $name, $taxonomy, array( 'parent' => $parent ) );
					}
					if ( is_wp_error( $found ) ) {
						break;
					}
					$parent = (int) $found['term_id'];
				}
				if ( $parent ) {
					$ids[] = $parent;
				}
			}
			return array_values( array_unique( $ids ) );
		}

		/**
		 * Product ids for references (SKU, "id:123" or 123).
		 *
		 * @param array $refs References.
		 */
		protected function product_ids( $refs ) {
			return array_values( array_unique( array_filter( array_map( array( $this, 'ref_id' ), (array) $refs ) ) ) );
		}

		/**
		 * Product or variation id for a reference: a SKU, "id:123" or 123. An ID is first looked up as the ID a product
		 * had in the shop the file comes from (stored when it was imported, as WooCommerce's importer does), then as
		 * an ID of this store.
		 *
		 * @param string $ref Reference.
		 * @return int
		 */
		protected function ref_id( $ref ) {
			$ref = trim( (string) $ref );
			if ( '' === $ref ) {
				return 0;
			}
			if ( 0 === stripos( $ref, 'name:' ) ) {
				// A product (not a variation) by its exact name: the 12.x layout names a variation's parent by title.
				$found = $this->find_by( 'name', trim( substr( $ref, 5 ) ) );
				return $found ? (int) $found : 0;
			}
			$num = preg_match( '/^id:\s*(\d+)$/i', $ref, $m ) ? (int) $m[1] : 0;
			if ( ! $num ) {
				$id = (int) wc_get_product_id_by_sku( $ref );
				if ( $id ) {
					return $id;
				}
				$num = ctype_digit( $ref ) ? (int) $ref : 0;
			}
			if ( ! $num ) {
				return 0;
			}
			$orig = self::by_original_id( $num );
			if ( $orig ) {
				return $orig;
			}
			$p = wc_get_product( $num );
			return ( $p && 'trash' !== $p->get_status() ) ? $num : 0;
		}

		/**
		 * The product imported with this original ID, or 0.
		 *
		 * @param int $num Original ID.
		 * @return int
		 */
		private static function by_original_id( $num ) {
			global $wpdb;
			return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_type IN ( 'product', 'product_variation' ) AND p.post_status <> 'trash' ORDER BY pm.post_id DESC LIMIT 1",
					self::ORIGINAL_ID,
					(string) $num
				)
			);
		}

		/**
		 * Parent product id of a variation row (0 when not in the store).
		 *
		 * @param array $values Parsed values.
		 * @return int
		 */
		protected function parent_id( $values ) {
			$id = ! empty( $values['parent'] ) ? $this->ref_id( $values['parent'] ) : 0;
			$p  = $id ? wc_get_product( $id ) : null;
			return ( $p && ! $p->is_type( 'variation' ) ) ? $id : 0;
		}

		/**
		 * Ids for products named in a cell; a name that is a row further down the file is linked when that row is
		 * saved.
		 *
		 * @param array  $refs  References.
		 * @param string $field Field.
		 * @return array
		 */
		private function link_ids( $refs, $field ) {
			$ids = array();
			foreach ( (array) $refs as $ref ) {
				$id = $this->ref_id( $ref );
				if ( $id ) {
					$ids[] = $id;
				} elseif ( $this->in_file( $ref, false ) > (int) ( isset( $this->opts['row'] ) ? $this->opts['row'] : 0 ) ) {
					$this->waiting[] = array( $field, (string) $ref );
				}
			}
			return array_values( array_unique( $ids ) );
		}

		/**
		 * Stores the links this product waits for (products further down the file).
		 *
		 * @param int $id Product id.
		 */
		private function remember_waiting( $id ) {
			$key = $this->waiting_key();
			if ( ! $this->waiting || '' === $key ) {
				return;
			}
			$all = get_transient( $key );
			$all = is_array( $all ) ? $all : array();
			foreach ( $this->waiting as $w ) {
				$all[ strtolower( $w[1] ) ][] = array( (int) $id, $w[0] );
			}
			set_transient( $key, $all, 2 * DAY_IN_SECONDS );
		}

		/**
		 * Links a product just saved to the products earlier in the file that named it.
		 *
		 * @param WC_Product $p Product.
		 */
		private function link_waiting( $p ) {
			$key = $this->waiting_key();
			$sku = strtolower( (string) $p->get_sku( 'edit' ) );
			if ( '' === $key || '' === $sku ) {
				return;
			}
			$all = get_transient( $key );
			if ( ! is_array( $all ) || empty( $all[ $sku ] ) ) {
				return;
			}
			foreach ( $all[ $sku ] as $w ) {
				$q = wc_get_product( $w[0] );
				if ( ! $q ) {
					continue;
				}
				if ( 'grouped_products' === $w[1] && $q->is_type( 'grouped' ) ) {
					$q->set_children( array_unique( array_merge( $q->get_children( 'edit' ), array( $p->get_id() ) ) ) );
				} elseif ( 'upsell_ids' === $w[1] ) {
					$q->set_upsell_ids( array_unique( array_merge( $q->get_upsell_ids( 'edit' ), array( $p->get_id() ) ) ) );
				} elseif ( 'cross_sell_ids' === $w[1] ) {
					$q->set_cross_sell_ids( array_unique( array_merge( $q->get_cross_sell_ids( 'edit' ), array( $p->get_id() ) ) ) );
				}
				$q->save();
			}
			unset( $all[ $sku ] );
			set_transient( $key, $all, 2 * DAY_IN_SECONDS );
		}

		/**
		 * Transient of the links waiting in this file.
		 *
		 * @return string
		 */
		private function waiting_key() {
			return ( ! empty( $this->opts['token'] ) && empty( $this->opts['dry'] ) ) ? 'pex_wait_' . $this->opts['token'] : '';
		}

		/**
		 * Row number of the file where a SKU or ID appears (another row than this one), or 0.
		 *
		 * @param string $ref     SKU, "id:123", 123 or "name:Product name".
		 * @param bool   $earlier Only rows above this one.
		 * @return int
		 */
		private function in_file( $ref, $earlier ) {
			static $index = array();
			$rows = isset( $this->opts['rows'] ) ? (array) $this->opts['rows'] : array();
			$map  = isset( $this->opts['map'] ) ? (array) $this->opts['map'] : array();
			$me   = isset( $this->opts['row'] ) ? (int) $this->opts['row'] : 0;
			$ref  = strtolower( trim( (string) $ref ) );
			if ( '' === $ref || ! $rows ) {
				return 0;
			}
			$key = ( isset( $this->opts['token'] ) ? $this->opts['token'] : '' ) . '|' . ( isset( $map['sku'] ) ? $map['sku'] : '' ) . '|' . ( isset( $map['id'] ) ? $map['id'] : '' ) . '|' . ( isset( $map['name'] ) ? $map['name'] : '' );
			if ( ! isset( $index[ $key ] ) ) {
				$index[ $key ] = array();
				foreach ( $rows as $n => $row ) {
					if ( (int) $n < 2 ) {
						continue;
					}
					foreach ( array( 'sku' => '', 'id' => 'id:', 'name' => 'name:' ) as $field => $prefix ) {
						$v = isset( $map[ $field ], $row[ $map[ $field ] ] ) ? strtolower( trim( (string) $row[ $map[ $field ] ] ) ) : '';
						if ( '' !== $v ) {
							$index[ $key ][ $prefix . $v ][] = (int) $n;
						}
					}
				}
			}
			$look = preg_match( '/^id:\s*(\d+)$/', $ref, $m ) ? array( 'id:' . $m[1] ) : ( ctype_digit( $ref ) ? array( $ref, 'id:' . $ref ) : array( $ref ) );
			if ( 0 === strpos( $ref, 'name:' ) ) {
				$look = array( 'name:' . trim( substr( $ref, 5 ) ) );
			}
			foreach ( $look as $l ) {
				foreach ( isset( $index[ $key ][ $l ] ) ? $index[ $key ][ $l ] : array() as $n ) {
					if ( $n !== $me && ( ! $earlier || $n < $me ) ) {
						return $n;
					}
				}
			}
			return 0;
		}

		/**
		 * The attribute values a variation row picks: attribute key => term slug (global attributes) or value text.
		 *
		 * @param array      $values Parsed values.
		 * @param WC_Product $parent Parent product.
		 * @return array
		 */
		private function variation_pairs( $values, $parent ) {
			$pairs = array();
			for ( $n = 1; $n <= self::attribute_count(); $n++ ) {
				$name = isset( $values[ "attribute_{$n}_name" ] ) ? trim( (string) $values[ "attribute_{$n}_name" ] ) : '';
				if ( '' === $name ) {
					continue;
				}
				$att   = $this->attribute_of( $parent, $name );
				$value = ! empty( $values[ "attribute_{$n}_values" ] ) ? trim( (string) reset( $values[ "attribute_{$n}_values" ] ) ) : '';
				if ( $att['taxonomy'] && '' !== $value ) {
					$t     = get_term_by( 'name', $value, $att['taxonomy'] );
					$t     = $t ? $t : get_term_by( 'slug', sanitize_title( $value ), $att['taxonomy'] );
					$value = $t ? $t->slug : sanitize_title( $value );
				}
				$pairs[ $att['key'] ] = $value;
			}
			return $pairs;
		}

		/**
		 * Whether a variation's attributes are the ones a row picks.
		 *
		 * @param array $pairs From variation_pairs().
		 * @param array $attrs Variation attributes (key => value, '' for any).
		 * @return bool
		 */
		private function same_pairs( $pairs, $attrs ) {
			foreach ( $attrs as $k => $v ) {
				if ( '' !== (string) $v && ! array_key_exists( $k, $pairs ) ) {
					return false;
				}
			}
			foreach ( $pairs as $k => $v ) {
				if ( ! isset( $attrs[ $k ] ) || strtolower( (string) $attrs[ $k ] ) !== strtolower( (string) $v ) ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * The attribute a name means on a product: the product's own attribute with that name, else the store's
		 * global attribute with that name, else a custom attribute of the product.
		 *
		 * @param WC_Product|null $p    Product.
		 * @param string          $name Attribute name.
		 * @return array key, taxonomy, id, label
		 */
		private function attribute_of( $p, $name ) {
			if ( $p ) {
				foreach ( $p->get_attributes( 'edit' ) as $key => $a ) {
					$label = $a->is_taxonomy() ? wc_attribute_label( $a->get_name() ) : $a->get_name();
					if ( 0 === strcasecmp( $label, $name ) || ( $a->is_taxonomy() && 0 === strcasecmp( $a->get_name(), wc_attribute_taxonomy_name( wc_sanitize_taxonomy_name( $name ) ) ) ) ) {
						return array(
							'key'      => $key,
							'taxonomy' => $a->is_taxonomy() ? $a->get_name() : '',
							'id'       => $a->get_id(),
							'label'    => $label,
						);
					}
				}
			}
			return $this->attribute( $name, null );
		}

		/**
		 * The store's attribute for a name: the global attribute with that name or slug (created when $global is true),
		 * else a custom attribute.
		 *
		 * @param string    $name   Attribute name.
		 * @param bool|null $global True: global (created when missing), false: custom, null: global when it exists.
		 * @return array key, taxonomy, id, label
		 */
		private function attribute( $name, $global ) {
			$label = trim( (string) $name );
			$slug  = wc_sanitize_taxonomy_name( $label );
			$id    = 0;
			if ( false !== $global ) {
				foreach ( wc_get_attribute_taxonomies() as $a ) {
					if ( 0 === strcasecmp( $a->attribute_label, $label ) || $a->attribute_name === $slug ) {
						$id    = (int) $a->attribute_id;
						$slug  = $a->attribute_name;
						$label = $a->attribute_label;
						break;
					}
				}
				if ( ! $id && true === $global && empty( $this->opts['dry'] ) ) {
					$made = wc_create_attribute(
						array(
							'name'         => $label,
							'slug'         => $slug,
							'type'         => 'select',
							'order_by'     => 'menu_order',
							'has_archives' => false,
						)
					);
					if ( is_wp_error( $made ) ) {
						/* translators: 1: attribute name, 2: reason */
						$this->notes[] = sprintf( __( 'Attribute %1$s was added to this product only: %2$s', 'woo-product-excel-importer' ), $label, $made->get_error_message() );
					} else {
						$id = (int) $made;
					}
				}
			}
			if ( ! $id ) {
				return array(
					'key'      => sanitize_title( $label ),
					'taxonomy' => '',
					'id'       => 0,
					'label'    => $label,
				);
			}
			$taxonomy = wc_attribute_taxonomy_name( $slug );
			if ( ! taxonomy_exists( $taxonomy ) ) {
				// A global attribute made during this request is registered as WooCommerce does on the next one.
				register_taxonomy(
					$taxonomy,
					array( 'product' ),
					array(
						'hierarchical' => false,
						'show_ui'      => false,
						'query_var'    => true,
						'rewrite'      => false,
					)
				);
			}
			return array(
				'key'      => $taxonomy,
				'taxonomy' => $taxonomy,
				'id'       => $id,
				'label'    => $label,
			);
		}

		/**
		 * Term ids of a global attribute for value names (missing values are added).
		 *
		 * @param string $taxonomy Attribute taxonomy.
		 * @param array  $names    Value names.
		 * @return array
		 */
		private function attribute_term_ids( $taxonomy, $names ) {
			$ids = array();
			foreach ( (array) $names as $name ) {
				$t = get_term_by( 'name', $name, $taxonomy );
				$t = $t ? $t : get_term_by( 'slug', sanitize_title( $name ), $taxonomy );
				if ( $t ) {
					$ids[] = (int) $t->term_id;
					continue;
				}
				$made = wp_insert_term( $name, $taxonomy );
				if ( ! is_wp_error( $made ) ) {
					$ids[] = (int) $made['term_id'];
				}
			}
			return array_values( array_unique( $ids ) );
		}

		/**
		 * Writes the row's attributes to a product (not a variation). Attributes the row does not name stay as they
		 * are; an empty values cell in overwrite mode removes the attribute.
		 *
		 * @param WC_Product $p Product.
		 */
		private function product_attributes( $p ) {
			$attrs    = $p->get_attributes( 'edit' );
			$defaults = $p->get_default_attributes( 'edit' );
			for ( $n = 1; $n <= self::attribute_count(); $n++ ) {
				$name = isset( $this->values[ "attribute_{$n}_name" ] ) ? trim( (string) $this->values[ "attribute_{$n}_name" ] ) : '';
				if ( '' === $name ) {
					continue;
				}
				$global = array_key_exists( "attribute_{$n}_global", $this->values ) && null !== $this->values[ "attribute_{$n}_global" ] ? (bool) $this->values[ "attribute_{$n}_global" ] : null;
				$have   = $this->attribute_of( $p, $name );
				$att    = ( null === $global || (bool) $have['taxonomy'] === $global ) && isset( $attrs[ $have['key'] ] ) ? $have : $this->attribute( $name, $global );
				if ( $att['key'] !== $have['key'] && isset( $attrs[ $have['key'] ] ) ) {
					unset( $attrs[ $have['key'] ] ); // Custom attribute replaced by the global one, or the other way round.
				}
				$key = $att['key'];
				if ( array_key_exists( "attribute_{$n}_values", $this->values ) && null === $this->values[ "attribute_{$n}_values" ] ) {
					unset( $attrs[ $key ], $defaults[ $key ] );
					continue;
				}
				if ( isset( $attrs[ $key ] ) ) {
					$obj = clone $attrs[ $key ]; // A copy: WooCommerce saves attributes only when it gets new objects.
				} else {
					$obj = new WC_Product_Attribute();
					$obj->set_id( $att['id'] );
					$obj->set_name( $att['taxonomy'] ? $att['taxonomy'] : $att['label'] );
					$obj->set_position( count( $attrs ) );
					$obj->set_visible( true );
					$obj->set_variation( false );
				}
				if ( ! empty( $this->values[ "attribute_{$n}_values" ] ) ) {
					$vals = (array) $this->values[ "attribute_{$n}_values" ];
					$obj->set_options( $att['taxonomy'] ? $this->attribute_term_ids( $att['taxonomy'], $vals ) : array_map( 'strval', $vals ) );
				}
				if ( isset( $this->values[ "attribute_{$n}_visible" ] ) ) {
					$obj->set_visible( (bool) $this->values[ "attribute_{$n}_visible" ] );
				}
				$attrs[ $key ] = $obj;
				if ( array_key_exists( "attribute_{$n}_default", $this->values ) ) {
					$default = trim( (string) $this->values[ "attribute_{$n}_default" ] );
					if ( '' === $default ) {
						unset( $defaults[ $key ] );
					} elseif ( $att['taxonomy'] ) {
						$ids = $this->attribute_term_ids( $att['taxonomy'], array( $default ) );
						$t   = $ids ? get_term( $ids[0], $att['taxonomy'] ) : null;
						if ( $t && ! is_wp_error( $t ) ) {
							$defaults[ $key ] = $t->slug;
						}
					} else {
						$defaults[ $key ] = $default;
					}
				}
			}
			$p->set_attributes( $attrs );
			$p->set_default_attributes( $defaults );
		}

		/**
		 * Writes the row's attribute values to a variation, and adds them to the parent's attributes (used for
		 * variations) when the parent does not have them yet.
		 *
		 * @param WC_Product_Variation $v      Variation.
		 * @param WC_Product_Variable  $parent Parent.
		 */
		private function variation_attributes( $v, $parent ) {
			$pairs   = $v->get_attributes( 'edit' );
			$attrs   = $parent->get_attributes( 'edit' );
			$changed = false;
			for ( $n = 1; $n <= self::attribute_count(); $n++ ) {
				$name = isset( $this->values[ "attribute_{$n}_name" ] ) ? trim( (string) $this->values[ "attribute_{$n}_name" ] ) : '';
				if ( '' === $name ) {
					continue;
				}
				$att   = $this->attribute_of( $parent, $name );
				$key   = $att['key'];
				$value = ! empty( $this->values[ "attribute_{$n}_values" ] ) ? trim( (string) reset( $this->values[ "attribute_{$n}_values" ] ) ) : '';
				if ( ! isset( $attrs[ $key ] ) ) {
					$obj = new WC_Product_Attribute();
					$obj->set_id( $att['id'] );
					$obj->set_name( $att['taxonomy'] ? $att['taxonomy'] : $att['label'] );
					$obj->set_position( count( $attrs ) );
					$obj->set_visible( true );
					$obj->set_options( array() );
					$attrs[ $key ] = $obj;
					$changed       = true;
				}
				$obj           = clone $attrs[ $key ]; // A copy: WooCommerce saves attributes only when it gets new objects.
				$attrs[ $key ] = $obj;
				if ( ! $obj->get_variation() ) {
					$obj->set_variation( true );
					$changed = true;
				}
				if ( '' !== $value ) {
					if ( $att['taxonomy'] ) {
						$ids   = $this->attribute_term_ids( $att['taxonomy'], array( $value ) );
						$t     = $ids ? get_term( $ids[0], $att['taxonomy'] ) : null;
						$value = $t && ! is_wp_error( $t ) ? $t->slug : sanitize_title( $value );
						if ( $ids && ! in_array( $ids[0], $obj->get_options(), true ) ) {
							$obj->set_options( array_merge( $obj->get_options(), array( $ids[0] ) ) );
							$changed = true;
						}
					} elseif ( ! in_array( strtolower( $value ), array_map( 'strtolower', $obj->get_options() ), true ) ) {
						$obj->set_options( array_merge( $obj->get_options(), array( $value ) ) );
						$changed = true;
					}
				}
				$pairs[ $key ] = $value;
			}
			if ( $changed ) {
				$parent->set_attributes( $attrs );
				$parent->save();
			}
			$v->set_attributes( $pairs );
		}

		/**
		 * Attributes of a product in order, or of a variation (its values), as the import columns read them.
		 *
		 * @param WC_Product $p Product.
		 * @return array List of key, tax, name, values, visible, global, default.
		 */
		private function attribute_list( $p ) {
			$out = array();
			if ( $p->is_type( 'variation' ) ) {
				$parent = wc_get_product( $p->get_parent_id( 'edit' ) );
				$labels = array();
				foreach ( $parent ? $parent->get_attributes( 'edit' ) : array() as $key => $a ) {
					$labels[ $key ] = $a->is_taxonomy() ? wc_attribute_label( $a->get_name() ) : $a->get_name();
				}
				foreach ( $p->get_attributes( 'edit' ) as $key => $value ) {
					$tax  = taxonomy_exists( $key ) ? $key : '';
					$name = (string) $value;
					if ( $tax && '' !== $name ) {
						$t    = get_term_by( 'slug', $name, $tax );
						$name = $t ? $t->name : $name;
					}
					$out[] = array(
						'key'     => $key,
						'tax'     => $tax,
						'name'    => isset( $labels[ $key ] ) ? $labels[ $key ] : ( $tax ? wc_attribute_label( $tax ) : $key ),
						'values'  => '' === $name ? array() : array( $name ),
						'visible' => null,
						'global'  => null,
						'default' => '',
					);
				}
				return $out;
			}
			$defaults = $p->get_default_attributes( 'edit' );
			$attrs    = $p->get_attributes( 'edit' );
			uasort(
				$attrs,
				function ( $a, $b ) {
					return $a->get_position() - $b->get_position();
				}
			);
			foreach ( $attrs as $key => $a ) {
				$tax     = $a->is_taxonomy() ? $a->get_name() : '';
				$values  = array();
				foreach ( $a->get_options() as $option ) {
					if ( $tax ) {
						$t = get_term( (int) $option, $tax );
						if ( $t && ! is_wp_error( $t ) ) {
							$values[] = $t->name;
						}
					} else {
						$values[] = (string) $option;
					}
				}
				$default = isset( $defaults[ $key ] ) ? (string) $defaults[ $key ] : '';
				if ( $tax && '' !== $default ) {
					$t       = get_term_by( 'slug', $default, $tax );
					$default = $t ? $t->name : $default;
				}
				$out[] = array(
					'key'     => $key,
					'tax'     => $tax,
					'name'    => $tax ? wc_attribute_label( $tax ) : $a->get_name(),
					'values'  => $values,
					'visible' => (bool) $a->get_visible(),
					'global'  => (bool) $tax,
					'default' => $default,
				);
			}
			return $out;
		}

		/**
		 * A part of an attribute for the change list: the attribute the row names (else the one at that position).
		 *
		 * @param WC_Product $p    Product.
		 * @param int        $n    Attribute number.
		 * @param string     $part name, values, visible, global or default.
		 * @return mixed
		 */
		private function attribute_value( $p, $n, $part ) {
			$list  = $this->attribute_list( $p );
			$name  = isset( $this->values[ "attribute_{$n}_name" ] ) ? trim( (string) $this->values[ "attribute_{$n}_name" ] ) : '';
			$found = null;
			if ( '' !== $name ) {
				$want = wc_attribute_taxonomy_name( wc_sanitize_taxonomy_name( $name ) );
				foreach ( $list as $a ) {
					if ( 0 === strcasecmp( $a['name'], $name ) || ( $a['tax'] && $a['tax'] === $want ) ) {
						$found = $a;
						break;
					}
				}
			} elseif ( isset( $list[ $n - 1 ] ) ) {
				$found = $list[ $n - 1 ];
			}
			if ( ! $found ) {
				return 'values' === $part ? array() : ( in_array( $part, array( 'visible', 'global' ), true ) ? null : '' );
			}
			return $found[ $part ];
		}

		/**
		 * Attachment id of an image reference that is already in the media library: an attachment id, the web address
		 * of a file in this site's uploads, or a web address an earlier import downloaded. 0 when it is not.
		 *
		 * @param string $ref Reference.
		 * @return int
		 */
		private function known_image( $ref ) {
			global $wpdb;
			$ref = trim( (string) $ref );
			if ( '' === $ref ) {
				return 0;
			}
			if ( ctype_digit( $ref ) ) {
				return wp_attachment_is_image( (int) $ref ) ? (int) $ref : 0;
			}
			$id = attachment_url_to_postid( $ref );
			if ( $id ) {
				return (int) $id;
			}
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s ORDER BY post_id DESC LIMIT 1", self::IMAGE_SOURCE, $ref ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return ( $id && 'attachment' === get_post_type( $id ) ) ? $id : 0;
		}

		/**
		 * Attachment id for an image reference; a web address is downloaded once and remembered on the attachment
		 * (the meta key WooCommerce's importer uses, so its images are reused too).
		 *
		 * @param string $ref     Reference.
		 * @param int    $post_id Product the image belongs to.
		 * @return int|WP_Error
		 */
		private function image_id( $ref, $post_id ) {
			$ref = trim( (string) $ref );
			$id  = $this->known_image( $ref );
			if ( $id ) {
				return $id;
			}
			if ( ctype_digit( $ref ) ) {
				/* translators: %s: attachment id */
				return new WP_Error( 'pex_image', sprintf( __( 'Image %s is not in your media library.', 'woo-product-excel-importer' ), $ref ) );
			}
			$url = esc_url_raw( $ref, array( 'http', 'https' ) );
			if ( '' === $url ) {
				/* translators: %s: cell value */
				return new WP_Error( 'pex_image', sprintf( __( '%s is not the web address of an image.', 'woo-product-excel-importer' ), $ref ) );
			}
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$tmp = download_url( $url, 30 );
			if ( is_wp_error( $tmp ) ) {
				/* translators: 1: web address, 2: reason */
				return new WP_Error( 'pex_image', sprintf( __( 'Image %1$s could not be downloaded: %2$s', 'woo-product-excel-importer' ), $url, $tmp->get_error_message() ) );
			}
			$name = sanitize_file_name( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
			if ( ! preg_match( '/\.(jpe?g|png|gif|webp|avif|bmp|ico|tiff?)$/i', $name ) ) {
				$mime = wp_get_image_mime( $tmp );
				$exts = $mime ? wp_get_default_extension_for_mime_type( $mime ) : '';
				$name = 'image-' . substr( md5( $url ), 0, 10 ) . '.' . ( $exts ? $exts : 'jpg' );
			}
			$id = media_handle_sideload(
				array(
					'name'     => $name,
					'tmp_name' => $tmp,
				),
				(int) $post_id
			);
			if ( is_wp_error( $id ) || ! wp_attachment_is_image( $id ) ) {
				if ( file_exists( $tmp ) ) {
					wp_delete_file( $tmp );
				}
				if ( ! is_wp_error( $id ) ) {
					wp_delete_attachment( $id, true );
				}
				/* translators: 1: web address, 2: reason */
				return new WP_Error( 'pex_image', sprintf( __( 'Image %1$s could not be saved: %2$s', 'woo-product-excel-importer' ), $url, is_wp_error( $id ) ? $id->get_error_message() : __( 'the file is not an image', 'woo-product-excel-importer' ) ) );
			}
			update_post_meta( $id, self::IMAGE_SOURCE, $url );
			return (int) $id;
		}

		/**
		 * Attachment ids for references; ones that fail become notes and false.
		 *
		 * @param array $refs    References.
		 * @param int   $post_id Product.
		 * @return array
		 */
		private function image_ids( $refs, $post_id ) {
			$out = array();
			foreach ( (array) $refs as $ref ) {
				$id = $this->image_id( $ref, $post_id );
				if ( is_wp_error( $id ) ) {
					$this->notes[] = $id->get_error_message();
					$out[]         = false;
				} else {
					$out[] = $id;
				}
			}
			return $out;
		}

		/**
		 * Sets the main image and the gallery from the row ("Images": the first is the main image). An image that
		 * cannot be downloaded leaves the current one in place.
		 *
		 * @param WC_Product $p Product (saved).
		 */
		private function save_images( $p ) {
			$main    = null;
			$gallery = null;
			if ( array_key_exists( 'images', $this->pending ) ) {
				$ids     = null === $this->pending['images'] ? array() : $this->image_ids( $this->pending['images'], $p->get_id() );
				$first   = $ids ? array_shift( $ids ) : 0;
				$main    = false === $first ? null : (int) $first;
				$gallery = array_values( array_filter( $ids ) );
			}
			if ( array_key_exists( 'image', $this->pending ) ) {
				$ids  = null === $this->pending['image'] ? array( 0 ) : $this->image_ids( array_slice( (array) $this->pending['image'], 0, 1 ), $p->get_id() );
				$main = ( ! $ids || false === $ids[0] ) ? $main : (int) $ids[0];
			}
			if ( array_key_exists( 'gallery', $this->pending ) ) {
				$gallery = null === $this->pending['gallery'] ? array() : array_values( array_filter( $this->image_ids( $this->pending['gallery'], $p->get_id() ) ) );
			}
			if ( null !== $main ) {
				$p->set_image_id( $main );
			}
			if ( null !== $gallery && ! $p->is_type( 'variation' ) ) {
				$p->set_gallery_image_ids( $gallery );
			}
		}

		/**
		 * Products and variations to export: every product that is not in the trash (filters: status, type,
		 * category), each variable product followed by its variations in WooCommerce's order.
		 *
		 * @param array $args status, type, category (term IDs, with their children).
		 * @return int[]
		 */
		public function record_ids( $args = array() ) {
			global $wpdb;
			$types = array( 'simple', 'variable', 'grouped', 'external' );
			$query = array(
				'post_type'        => 'product',
				'post_status'      => ! empty( $args['status'] ) ? array_values( array_intersect( (array) $args['status'], self::STATUSES ) ) : self::STATUSES,
				'numberposts'      => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- an exact lookup by key; translation and query filters must not change it.
			);
			$tax   = array();
			if ( ! empty( $args['type'] ) ) {
				$tax[] = array(
					'taxonomy' => 'product_type',
					'field'    => 'slug',
					'terms'    => array_values( array_intersect( (array) $args['type'], $types ) ),
				);
			}
			if ( ! empty( $args['category'] ) ) {
				$tax[] = array(
					'taxonomy'         => 'product_cat',
					'field'            => 'term_id',
					'terms'            => array_map( 'intval', (array) $args['category'] ),
					'include_children' => true,
				);
			}
			if ( $tax ) {
				$query['tax_query'] = $tax; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			}
			if ( ! $query['post_status'] ) {
				return array();
			}
			$parents  = array_map( 'intval', get_posts( $query ) );
			$variable = $parents ? array_map(
				'intval',
				get_posts(
					array(
						'post_type'        => 'product',
						'post_status'      => 'any',
						'post__in'         => $parents,
						'numberposts'      => -1,
						'fields'           => 'ids',
						'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- an exact lookup by key; translation and query filters must not change it.
						'tax_query'        => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
							array(
								'taxonomy' => 'product_type',
								'field'    => 'slug',
								'terms'    => 'variable',
							),
						),
					)
				)
			) : array();
			$children = array();
			foreach ( array_chunk( $variable, 500 ) as $chunk ) {
				$rows = $wpdb->get_results( "SELECT ID, post_parent FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_status IN ( 'publish', 'private' ) AND post_parent IN ( " . implode( ',', array_map( 'intval', $chunk ) ) . ' ) ORDER BY menu_order ASC, ID ASC' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- integers only.
				foreach ( $rows as $r ) {
					$children[ (int) $r->post_parent ][] = (int) $r->ID;
				}
			}
			$out = array();
			foreach ( $parents as $id ) {
				$out[] = $id;
				if ( isset( $children[ $id ] ) ) {
					$out = array_merge( $out, $children[ $id ] );
				}
			}
			return $out;
		}

		/**
		 * A product or variation of the types the import knows, or null.
		 *
		 * @param int $id Id.
		 */
		public function record( $id ) {
			$p = wc_get_product( (int) $id );
			return ( $p && in_array( $p->get_type(), array( 'simple', 'variable', 'grouped', 'external', 'variation' ), true ) ) ? $p : null;
		}

		/**
		 * "Images" is not exported: the main image and the gallery have their own columns.
		 *
		 * @return array
		 */
		public function export_skip() {
			return array( 'images' );
		}

		/**
		 * Attribute groups no exported product uses are left out.
		 *
		 * @return array
		 */
		public function export_optional() {
			$out = array();
			for ( $n = 1; $n <= self::attribute_count(); $n++ ) {
				$out[] = array( "attribute_{$n}_name", "attribute_{$n}_values", "attribute_{$n}_visible", "attribute_{$n}_global", "attribute_{$n}_default" );
			}
			return $out;
		}

		/**
		 * A field as the export writes it: category paths, products by SKU (or "id:123"), image web addresses,
		 * attributes by position.
		 *
		 * @param WC_Product $p     Product or variation.
		 * @param string     $field Field.
		 * @return string
		 */
		public function export_value( $p, $field ) {
			$variation = $p->is_type( 'variation' );
			if ( preg_match( '/^attribute_(\d+)_(name|values|visible|global|default)$/', $field, $m ) ) {
				$list = $this->attribute_list( $p );
				$a    = isset( $list[ (int) $m[1] - 1 ] ) ? $list[ (int) $m[1] - 1 ] : null;
				return $a ? self::format( $a[ $m[2] ] ) : '';
			}
			if ( $variation && 'name' !== $field && in_array( $field, self::NOT_FOR_VARIATIONS, true ) ) {
				return '';
			}
			switch ( $field ) {
				case 'parent':
					return $variation ? $this->ref_of( $p->get_parent_id( 'edit' ) ) : '';
				case 'categories':
				case 'tags':
					$tax   = 'categories' === $field ? 'product_cat' : 'product_tag';
					$paths = array();
					foreach ( 'categories' === $field ? $p->get_category_ids( 'edit' ) : $p->get_tag_ids( 'edit' ) as $id ) {
						$t = get_term( $id, $tax );
						if ( ! $t || is_wp_error( $t ) ) {
							continue;
						}
						$names = array( $t->name );
						foreach ( get_ancestors( $t->term_id, $tax, 'taxonomy' ) as $up ) {
							$u = get_term( $up, $tax );
							if ( $u && ! is_wp_error( $u ) ) {
								array_unshift( $names, $u->name );
							}
						}
						$paths[] = implode( ' > ', $names );
					}
					return self::join( $paths );
				case 'upsell_ids':
				case 'cross_sell_ids':
				case 'grouped_products':
					$ids = 'grouped_products' === $field ? ( $p->is_type( 'grouped' ) ? $p->get_children( 'edit' ) : array() ) : ( 'upsell_ids' === $field ? $p->get_upsell_ids( 'edit' ) : $p->get_cross_sell_ids( 'edit' ) );
					return self::join( array_filter( array_map( array( $this, 'ref_of' ), $ids ) ) );
				case 'stock_quantity':
					return $p->get_manage_stock( 'edit' ) ? self::format( $p->get_stock_quantity( 'edit' ) ) : '';
				case 'slug':
					return urldecode( (string) $p->get_slug( 'edit' ) ); // Readable; the import encodes it again.
			}
			return parent::export_value( $p, $field );
		}

		/**
		 * A product as the export names it: its SKU, else "id:123".
		 *
		 * @param int $id Product id.
		 * @return string
		 */
		private function ref_of( $id ) {
			$q = $id ? wc_get_product( $id ) : null;
			if ( ! $q ) {
				return '';
			}
			$sku = (string) $q->get_sku( 'edit' );
			return '' !== $sku ? $sku : 'id:' . $q->get_id();
		}
	}

endif;
