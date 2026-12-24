<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Catalog;

use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;

/**
 * The one way from a reference to a product identity, for hosts, bindings and chosen products. It never guesses:
 * a wildcard needs an actual value, and a value has to belong to exactly that variation.
 */
final readonly class IdentityResolver {
	public function __construct( private CatalogSnapshot $catalog ) {}

	/**
	 * @param string                $path  Occurrence that the issues name.
	 * @param array<string, string> $given Attributes that the shopper chose.
	 * @param array<string, string> $fixed Attributes that the merchant fixed. Another choice is refused.
	 * @return ProductIdentity|non-empty-list<Issue>
	 */
	public function resolve( string $path, int $product_id, ?int $variation_id, array $given, array $fixed = array() ): ProductIdentity|array {
		$product = $this->catalog->product( $variation_id ?? $product_id );
		$parent  = null === $variation_id ? null : $this->catalog->product( $product_id );

		if ( null === $product || ( null !== $variation_id && null === $parent ) || ProductType::Other === $product->type ) {
			return array( new Issue( IssueCode::ProductUnavailable, $path ) );
		}

		if ( ( ProductType::Variation === $product->type ) !== ( null !== $variation_id ) || $product->parent_id !== $parent?->id ) {
			return array( new Issue( IssueCode::VariationMismatch, $path ) );
		}

		if ( ! $this->catalog->is_enabled( $product ) ) {
			return array( new Issue( IssueCode::ProductUnavailable, $path ) );
		}

		$axes   = ( $parent ?? $product )->axes;
		$values = $fixed + $given;
		$issues = array();
		ksort( $axes, SORT_STRING );

		foreach ( $axes as $axis => $domain ) {
			$axis    = (string) $axis;
			$stored  = $product->attributes[ $axis ] ?? null;
			$allowed = match ( true ) {
				isset( $fixed[ $axis ] ) => array( $fixed[ $axis ] ),
				null !== $stored         => array( $stored ),
				default                  => $domain,
			};
			$value = $values[ $axis ] ?? '';

			if ( '' === $value ) {
				$issues[] = new Issue( IssueCode::MissingAttribute, $path, attribute: $axis, allowed: $allowed );
			} elseif ( ! in_array( $value, $domain, true ) || ( $given[ $axis ] ?? $value ) !== $value ) {
				$issues[] = new Issue( IssueCode::InvalidAttribute, $path, attribute: $axis, allowed: $allowed );
			}
		}

		$unknown = array_map( strval( ... ), array_keys( array_diff_key( $values, $axes ) ) );
		sort( $unknown, SORT_STRING );

		foreach ( $unknown as $axis ) {
			$issues[] = new Issue( IssueCode::InvalidAttribute, $path, attribute: $axis );
		}

		if ( array() !== $issues ) {
			return $issues;
		}

		if ( ProductType::Variable === $product->type || ( null !== $parent && ! self::is_match( $product, $parent, $values ) ) ) {
			return array( new Issue( IssueCode::VariationMismatch, $path ) );
		}

		$family = $parent->own_sku ?? '';
		$source = '' === $product->own_sku && null !== $parent ? $parent : $product;

		if ( '' === $source->own_sku || ! $source->is_sku_unique ) {
			return array( new Issue( IssueCode::MissingSku, $path ) );
		}

		ksort( $values, SORT_STRING );

		return new ProductIdentity(
			$product_id,
			$variation_id,
			$values,
			$family,
			$product->own_sku,
			'' === $product->own_sku ? 'family' : 'own',
			'' === $product->own_sku ? $family : $product->own_sku,
			$product->stock_owner_id,
			$product->quantity_mode()
		);
	}

	/**
	 * Whether the values belong to the variation and the shop would find the same one for them.
	 *
	 * @param array<string, string> $values On every axis.
	 */
	private static function is_match( Product $variation, Product $parent, array $values ): bool {
		return array() === $parent->variations ? self::covers( $variation->attributes, $values ) : self::first_match( $parent, $values ) === $variation->id;
	}

	/**
	 * The variation that the shop finds: the first one that has each value or accepts any.
	 *
	 * @param array<string, string> $values On every axis.
	 */
	public static function first_match( Product $parent, array $values ): ?int {
		foreach ( $parent->variations as $id => $attributes ) {
			if ( self::covers( $attributes, $values ) ) {
				return $id;
			}
		}

		return null;
	}

	/**
	 * @param array<string, string|null> $attributes
	 * @param array<string, string>      $values
	 */
	private static function covers( array $attributes, array $values ): bool {
		foreach ( $values as $axis => $value ) {
			if ( ( $attributes[ $axis ] ?? $value ) !== $value ) {
				return false;
			}
		}

		return true;
	}
}
