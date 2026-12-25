<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Storage\Database;
use Throwable;

/**
 * Finds products and variations for staff, hidden ones and drafts included, and says whether they fit as parts.
 *
 * A page takes the same number of statements for one product as for a hundred, whatever the size of the catalog. What
 * somebody types can be in the middle of a name, so no index helps: the database looks once at every name.
 */
final readonly class ProductSearch {
	/** So many words count. */
	private const MAX_WORDS = 8;

	/** `p` is the product or variation, `v` the product of a variation; `l` and `w` have their SKUs. */
	private const FROM = "FROM %i p LEFT JOIN %i l ON l.product_id = p.ID
		LEFT JOIN %i v ON v.ID = p.post_parent AND p.post_type = 'product_variation' AND v.post_type = 'product' AND v.post_status NOT IN ('trash', 'auto-draft')
		LEFT JOIN %i w ON w.product_id = v.ID
		WHERE ( p.post_type = 'product' OR ( p.post_type = 'product_variation' AND v.ID IS NOT NULL ) ) AND p.post_status NOT IN ('trash', 'auto-draft')";

	private SnapshotBuilder $catalog;

	/**
	 * @param RequiredChoices|null $choices Tells which products have required choices of their own. Without it, nobody looks.
	 */
	public function __construct( private Database $database, private ?RequiredChoices $choices = null ) {
		$this->catalog = new SnapshotBuilder( $database );
	}

	/**
	 * The product with exactly the ID or SKU that is searched for comes first, the others by name.
	 */
	public function page( ProductQuery $query ): ProductPage {
		$offset = ( $query->page - 1 ) * $query->per_page;

		if ( array() !== $query->ids ) {
			return new ProductPage( $this->describe( array_slice( $query->ids, $offset, $query->per_page ) ), count( $query->ids ) );
		}

		$is_search = null === $query->parent;
		$tables    = array_map( Database::store_table( ... ), array( 'posts', 'wc_product_meta_lookup', 'posts', 'wc_product_meta_lookup' ) );

		list( $condition, $values ) = $is_search ? self::words( $query->search ) : array( 'v.ID = %d', array( $query->parent ) );

		$rows = $this->database->rows(
			'SELECT p.ID AS id ' . self::FROM . " AND ( $condition ) ORDER BY " . ( $is_search ? 'p.ID = %d DESC, l.sku = %s DESC, p.post_title, p.ID' : 'p.menu_order, p.ID' ) . ' LIMIT %d OFFSET %d',
			...$tables,
			...$values,
			...( $is_search ? array( self::id_in( $query->search ), $query->search ) : array() ),
			...array( $query->per_page, $offset )
		);

		return new ProductPage(
			$this->describe( array_map( intval( ... ), array_column( $rows, 'id' ) ) ),
			(int) $this->database->value( 'SELECT COUNT(*) ' . self::FROM . " AND ( $condition )", ...$tables, ...$values )
		);
	}

	/**
	 * Every word has to be somewhere in the name, the attributes or the SKU, those of the product of a variation
	 * included. A product that has all the words stands for its variations.
	 *
	 * @return array{literal-string, list<int|string>}
	 */
	private static function words( string $search ): array {
		$words = preg_split( '/[\p{Z}\s]+/u', $search, self::MAX_WORDS + 1, PREG_SPLIT_NO_EMPTY );
		$words = false === $words ? array() : array_slice( $words, 0, self::MAX_WORDS );

		if ( array() === $words ) {
			return array( "p.post_type = 'product'", array() );
		}

		$here   = '';
		$above  = '';
		$values = array( array(), array() );

		foreach ( $words as $word ) {
			$like = '%' . $GLOBALS['wpdb']->esc_like( $word ) . '%';
			// The name is HTML when it was entered by somebody who may not write any.
			$html = '%' . $GLOBALS['wpdb']->esc_like( htmlspecialchars( $word, ENT_NOQUOTES, 'UTF-8' ) ) . '%';

			$above .= ' AND ( v.post_title LIKE %s OR v.post_title LIKE %s OR w.sku LIKE %s )';
			// A long list of attributes is in the excerpt of a variation, and not in its name.
			$here .= ' AND ( p.post_title LIKE %s OR p.post_title LIKE %s OR l.sku LIKE %s OR v.post_title LIKE %s OR v.post_title LIKE %s OR w.sku LIKE %s OR ( v.ID IS NOT NULL AND p.post_excerpt LIKE %s ) )';
			array_push( $values[0], $like, $html, $like, $like, $html, $like, $like );
			array_push( $values[1], $like, $html, $like );
		}

		return array(
			"p.ID = %d OR l.sku = %s OR ( 1 = 1$here AND NOT COALESCE( 1 = 1$above, 0 ) )",
			array( self::id_in( $search ), $search, ...$values[0], ...$values[1] ),
		);
	}

	/** The ID that somebody typed, 0 for any other text. */
	private static function id_in( string $search ): int {
		return 1 === preg_match( '/^[1-9][0-9]{0,17}$/D', $search ) ? (int) $search : 0;
	}

	/**
	 * @param list<int> $ids
	 * @return list<FoundProduct> In the same order. What WooCommerce cannot read is missing.
	 */
	private function describe( array $ids ): array {
		$catalog = $this->catalog->build( $ids )->catalog;
		$found   = array_values( array_filter( array_map( $catalog->product( ... ), $ids ) ) );
		$names   = $this->term_names( $catalog, $found );
		$asking  = $this->asking( $found );

		return array_map( static fn( Product $product ): FoundProduct => self::found( $catalog, $product, $names, isset( $asking[ $product->id ] ) ), $found );
	}

	/**
	 * Those that nobody can offer or add, because they have required choices of their own, or may have some.
	 *
	 * @param list<Product> $products
	 * @return array<int, true> By ID.
	 */
	private function asking( array $products ): array {
		$hosts = array();

		foreach ( $products as $product ) {
			$hosts[ $product->id ] = null === $product->parent_id ? array( $product->id, null ) : array( $product->parent_id, $product->id );
		}

		return null === $this->choices || array() === $hosts ? array() : array_filter( $this->choices->need_configuration( $hosts, null, true ), static fn( bool|Throwable $answer ): bool => false !== $answer );
	}

	/**
	 * @param array<string, array<string, string>> $names See term_names().
	 */
	private static function found( CatalogSnapshot $catalog, Product $product, array $names, bool $is_asking ): FoundProduct {
		$family     = $catalog->parent_of( $product ) ?? $product;
		$attributes = self::attributes( $product, $family, $names );
		$settled    = $product === $family ? array() : array_map( static fn( FoundAttribute $attribute ): string => implode( $attribute->values ), array_filter( $attributes, static fn( FoundAttribute $attribute ): bool => ! $attribute->is_open ) );
		// WooCommerce leaves a long list of attributes out of the name of a variation.
		$name = $product->name === $family->name && array() !== $settled ? $product->name . ' - ' . implode( ', ', $settled ) : $product->name;

		return new FoundProduct(
			$product,
			self::plain( $name ),
			(string) get_post_status( $product->id ),
			self::is_hidden( $family->id ),
			'' === $product->own_sku ? $family->own_sku : $product->own_sku,
			SalesMode::of( $catalog->sells_standalone( $product ), $catalog->sells_as_component( $product ) ),
			null === $product->stock_owner_id ? null : $catalog->pools[ $product->stock_owner_id ] ?? null,
			$product->image_id ?? $family->image_id ?? 0,
			$attributes,
			array( ...PublicationCheck::unfit_as_part( $catalog, $product ), ...( $is_asking ? array( IssueCode::RequiredChoices ) : array() ) )
		);
	}

	/**
	 * @param array<string, array<string, string>> $names See term_names().
	 * @return list<FoundAttribute>
	 */
	private static function attributes( Product $product, Product $family, array $names ): array {
		$found = array();
		// The snapshot has read the metadata of the product already.
		$labels = (array) get_post_meta( $family->id, '_product_attributes', true );

		foreach ( $family->axes as $axis => $allowed ) {
			$axis   = (string) $axis;
			$value  = $product->attributes[ $axis ] ?? null;
			$values = null === $value ? $allowed : array( $value );
			$known  = $names[ $axis ] ?? array();
			$name   = $labels[ $axis ]['name'] ?? $axis;

			$found[] = new FoundAttribute(
				$axis,
				self::plain( wc_attribute_label( is_string( $name ) ? $name : $axis ) ),
				$value,
				array_combine( $values, array_map( static fn( string $one ): string => $known[ $one ] ?? self::plain( $one ), $values ) ),
				$product !== $family && null === $value
			);
		}

		return $found;
	}

	/**
	 * The names of the values of global attributes, in one statement for all products.
	 *
	 * @param list<Product> $products
	 * @return array<string, array<string, string>> By axis and slug.
	 */
	private function term_names( CatalogSnapshot $catalog, array $products ): array {
		$taxonomies = array();
		$slugs      = array();

		foreach ( $products as $product ) {
			foreach ( ( $catalog->parent_of( $product ) ?? $product )->axes as $axis => $values ) {
				$taxonomy = wc_sanitize_taxonomy_name( (string) $axis );

				if ( taxonomy_exists( $taxonomy ) ) {
					$taxonomies[ $taxonomy ] = (string) $axis;
					$slugs                  += array_fill_keys( $values, true );
				}
			}
		}

		if ( array() === $slugs ) {
			return array();
		}

		$found = array();
		$slugs = array_map( strval( ... ), array_keys( $slugs ) );
		$rows  = $this->database->rows(
			'SELECT x.taxonomy, t.slug, t.name FROM %i x JOIN %i t ON t.term_id = x.term_id
			WHERE x.taxonomy IN (%s' . str_repeat( ', %s', count( $taxonomies ) - 1 ) . ') AND t.slug IN (%s' . str_repeat( ', %s', count( $slugs ) - 1 ) . ')',
			Database::store_table( 'term_taxonomy' ),
			Database::store_table( 'terms' ),
			...array_map( strval( ... ), array_keys( $taxonomies ) ),
			...$slugs
		);

		foreach ( $rows as $row ) {
			$found[ $taxonomies[ $row['taxonomy'] ] ][ (string) $row['slug'] ] = self::plain( (string) $row['name'] );
		}

		return $found;
	}

	/** Whether no list of the shop shows the product. */
	private static function is_hidden( int $product_id ): bool {
		$terms = get_the_terms( $product_id, 'product_visibility' );

		return array() === array_diff( array( 'exclude-from-search', 'exclude-from-catalog' ), is_array( $terms ) ? array_column( $terms, 'slug' ) : array() );
	}

	/** Names in the store are HTML. */
	private static function plain( string $name ): string {
		return html_entity_decode( $name, ENT_QUOTES, 'UTF-8' );
	}
}
