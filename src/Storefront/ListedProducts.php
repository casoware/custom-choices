<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

/**
 * The products of the list that a page shows, so that the first question about one can be answered for all of them.
 */
final class ListedProducts {
	/** Products that are looked at together. */
	private const BATCH = 100;

	/** @var array<int, true> Posts that WordPress loaded in groups. */
	private array $loaded = array();

	public function register(): void {
		add_filter( 'update_post_metadata_cache', array( $this, 'remember' ), 10, 2 );
	}

	/**
	 * WordPress loads the metadata of a list in one go, whoever shows the list: shop, shortcode, block or REST route. This
	 * filter is the one place that sees all of them. It only takes a note, and changes nothing.
	 */
	public function remember( mixed $check, mixed $ids ): mixed {
		if ( is_array( $ids ) && count( $ids ) > 1 ) {
			$this->loaded = array_slice( array_fill_keys( array_map( intval( ... ), $ids ), true ) + $this->loaded, 0, self::BATCH, true );
		}

		return $check;
	}

	/**
	 * The hosts to look up together with one that is asked about.
	 *
	 * @param int    $id   Product or variation.
	 * @param string $kept Group of the object cache that has an answer for each host that was looked up already.
	 * @return array<int, array{int, int|null}> Product and variation by the ID of what is sold.
	 */
	public function with( int $id, int $parent_id, string $kept ): array {
		$hosts = array( $id => 0 === $parent_id ? array( $id, null ) : array( $parent_id, $id ) );

		foreach ( array_keys( $this->loaded ) as $other ) {
			if ( false === wp_cache_get( $other, $kept ) ) {
				// The page of a variable product asks about each of its variations.
				$hosts += match ( get_post_type( $other ) ) {
					'product'           => array( $other => array( $other, null ) ),
					'product_variation' => array( $other => array( (int) wp_get_post_parent_id( $other ), $other ) ),
					default             => array(),
				};
			}
		}

		return $hosts;
	}
}
