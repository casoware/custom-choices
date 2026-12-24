<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\ResolvedSet;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\References;

/**
 * Everything about a host that PublicationCheck and HostConflicts judge, as one short text. When it is the same as before,
 * so is what they would find. Reading it takes a small part of the time of the check.
 *
 * Stock is not in it, and of a price only whether there is one, so that a busy store does not look like a changed one.
 * What another extension decides in code, such as a filter that keeps a product from being sold, is not in it either.
 */
final readonly class HostFacts {
	/** A price. Anything else counts as it is written. */
	private const NUMBER = '^[0-9]*[.]?[0-9]+$';

	private ShopFacts $shop;

	private References $references;

	public function __construct( private Database $database, private OtherOwners $owners ) {
		$this->shop       = new ShopFacts( $database );
		$this->references = new References( $database );
	}

	/**
	 * @return array<int, string> By product, in the order of the page.
	 */
	public function of( TargetsPage $page ): array {
		$hosts = array();
		$sold  = array();

		foreach ( $page->hosts as $host ) {
			$hosts[ $host->product_id ][] = array( $host->variation_id, $host->variation_ids, self::write( $host->before ), self::write( $host->after ) );
			array_push( $sold, $host->product_id, ...( null === $host->variation_id ? array() : array( $host->variation_id ) ), ...$host->variation_ids );
		}

		if ( array() === $hosts ) {
			return array();
		}

		$ids     = array_keys( $hosts );
		$stored  = $this->stored( $ids );
		$owned   = array_fill_keys( $this->owners->charging_for( $ids ), true );
		$offered = $this->references->offering( $ids );
		$shared  = $this->shop->with_shared_sku( array_values( array_unique( $sold ) ) );
		$found   = array();

		foreach ( $hosts as $id => $of_product ) {
			$members      = array( $id, ...array_filter( array_column( $of_product, 0 ) ), ...array_merge( ...array_column( $of_product, 1 ) ) );
			$is_shared    = array_values( array_filter( $members, static fn( int $member ): bool => isset( $shared[ $member ] ) ) );
			$found[ $id ] = md5( Json::canonical( array( $of_product, $stored[ $id ] ?? array(), isset( $owned[ $id ] ), $offered[ $id ] ?? array(), $is_shared ) ) );
		}

		return $found;
	}

	/**
	 * Of the products from one to another.
	 *
	 * @param array<int, string> $facts By product.
	 * @param int                $after Not itself.
	 * @param int|null           $until Null for no end.
	 */
	public static function between( array $facts, int $after, ?int $until ): string {
		$found = array_filter( $facts, static fn( int $id ): bool => $id > $after && ( null === $until || $id <= $until ), ARRAY_FILTER_USE_KEY );

		return md5( implode( ',', array_map( static fn( int $id, string $text ): string => "$id:$text", array_keys( $found ), $found ) ) );
	}

	/**
	 * Status, SKU, sales mode, attributes, and whether there is a price: of the product, and of its enabled variations. And
	 * the type of the product.
	 *
	 * @param non-empty-list<int> $ids
	 * @return array<int, array<string, string>>
	 */
	private function stored( array $ids ): array {
		$one_of = 'IN (%d' . str_repeat( ', %d', count( $ids ) - 1 ) . ')';
		// A row for each price of its variations belongs to a product. They are the same here and count once.
		$fact   = "SUM( DISTINCT CAST( CONV( LEFT( MD5( CONCAT_WS( '|', p.ID, p.post_status, m.meta_key, IF( m.meta_key = '_price' AND m.meta_value REGEXP %s, 'yes', m.meta_value ) ) ), 13 ), 16, 10 ) AS UNSIGNED ) ) AS facts";
		$meta   = "m.post_id = p.ID AND ( m.meta_key IN ('_price', '_sku', '_product_attributes', %s) OR m.meta_key LIKE %s )";
		$values = array( Database::store_table( 'posts' ), Database::store_table( 'postmeta' ), SalesModes::META, 'attribute\_%', ...$ids );
		$found  = array();

		foreach ( $this->database->rows(
			"SELECT 'product' AS kind, p.ID AS id, $fact FROM %i p LEFT JOIN %i m ON $meta WHERE p.post_type = 'product' AND p.ID $one_of GROUP BY p.ID
			UNION ALL SELECT 'variations', p.post_parent, $fact FROM %i p LEFT JOIN %i m ON $meta WHERE p.post_type = 'product_variation' AND p.post_status = 'publish' AND p.post_parent $one_of GROUP BY p.post_parent
			UNION ALL SELECT 'type', r.object_id, MIN( r.term_taxonomy_id ) FROM %i r JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id WHERE x.taxonomy = 'product_type' AND r.object_id $one_of GROUP BY r.object_id",
			self::NUMBER,
			...$values,
			...array( self::NUMBER, ...$values ),
			...array( Database::store_table( 'term_relationships' ), Database::store_table( 'term_taxonomy' ), ...$ids )
		) as $row ) {
			$found[ (int) $row['id'] ][ (string) $row['kind'] ] = (string) $row['facts'];
		}

		return $found;
	}

	/**
	 * @return array{string, list<array{string, string}>}
	 */
	private static function write( ResolvedSet $set ): array {
		return array( $set->key(), array_map( static fn( Issue $issue ): array => array( $issue->error->value, $issue->path ), $set->issues ) );
	}
}
