<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Engine\Catalog\IdentityResolver;
use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\CatalogSnapshot;

/**
 * What a part leaves to the shopper: every value of the attributes for which a variation takes any. A value for which
 * the shop finds another variation is not among them, because nobody can buy this one with it.
 */
final readonly class OpenChoices {
	/**
	 * @param non-empty-list<array<string, string>>    $values   One for each choice, by axis. A part that leaves nothing open has one empty one.
	 * @param array<int, list<array<string, string>>>  $others   Those that belong to another variation, by its ID.
	 * @param int                                      $possible Choices that exist, more than in the list when there are too many.
	 */
	private function __construct( public array $values, public array $others, public int $possible ) {}

	/**
	 * @param CatalogSnapshot $catalog With the parent of a variation.
	 */
	public static function of( Product $part, CatalogSnapshot $catalog ): self {
		$parent = $catalog->parent_of( $part );
		$open   = array_filter( $parent->axes ?? array(), static fn( string|int $axis ): bool => ! isset( $part->attributes[ $axis ] ), ARRAY_FILTER_USE_KEY );
		ksort( $open, SORT_STRING );

		if ( null === $parent || array() === $open ) {
			return new self( array( array() ), array(), 1 );
		}

		$axes   = array_map( strval( ... ), array_keys( $open ) );
		$fixed  = array_filter( $part->attributes, is_string( ... ) );
		$values = array();
		$others = array();
		$every  = array_map( static fn( array $chosen ): array => array_combine( $axes, $chosen ), PriceComparison::combinations( array_values( $open ) ) );

		foreach ( $every as $chosen ) {
			$found = array() === $parent->variations ? $part->id : IdentityResolver::first_match( $parent, $fixed + $chosen );

			if ( $found === $part->id ) {
				$values[] = $chosen;
			} elseif ( null !== $found ) {
				$others[ $found ][] = $chosen;
			}
		}

		// Without any that fits, the comparison has to see that nobody can buy it.
		$values = array() === $values ? array( $every[0] ?? array() ) : $values;
		$all    = (int) array_product( array_map( count( ... ), $open ) );

		return new self( $values, $others, $all > count( $every ) ? $all : count( $values ) );
	}
}
