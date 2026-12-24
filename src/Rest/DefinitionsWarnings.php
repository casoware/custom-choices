<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use Casoware\CustomChoices\Catalog\PriceWarning;

/** Tells the author of a definition what taxes and coupons of the shop will do with it. */
final class DefinitionsWarnings {
	/** So many names are told. */
	private const MAX_NAMES = 5;

	/**
	 * @param list<PriceWarning> $warnings
	 * @return list<array{code: string, message: string}>
	 */
	public static function of( array $warnings ): array {
		return array_map(
			static fn( PriceWarning $warning ): array => array(
				'code'    => $warning->code,
				'message' => sprintf( self::text( $warning->code ), self::names( $warning->names ) ),
			),
			$warnings
		);
	}

	private static function text( string $code ): string {
		return match ( $code ) {
			/* translators: %s: names of products. */
			'included_tax'        => __( 'Included in the price of the main product, and therefore taxed like it, although they have another tax class: %s.', 'casoware-custom-choices' ),
			/* translators: %s: names of products. */
			'other_tax'           => __( 'Taxed at another rate than the main product: %s. The cart and the order show each rate.', 'casoware-custom-choices' ),
			/* translators: %s: coupon codes. */
			'coupon_main_only'    => __( 'These coupons lower the price of the main product, but not of the choices: %s.', 'casoware-custom-choices' ),
			/* translators: %s: coupon codes. */
			'coupon_choices_only' => __( 'These coupons lower the price of choices, but not of the main product: %s.', 'casoware-custom-choices' ),
			/* translators: %s: coupon codes. */
			'coupon_some_choices' => __( 'These coupons lower the price of the main product and of some choices, but not of all: %s.', 'casoware-custom-choices' ),
			/* translators: %s: coupon codes. */
			'coupon_each'         => __( 'These coupons take their full amount off every product they apply to, so off the main product and off choices again: %s.', 'casoware-custom-choices' ),
			/* translators: %s: coupon codes. */
			'coupon_items'        => __( 'These coupons are limited to a number of items, and each choice counts as an item: %s.', 'casoware-custom-choices' ),
			/* translators: %s: coupon codes. */
			default               => __( 'These coupons exclude a choice or products on sale, so they are refused for the whole cart once such a choice is in it: %s.', 'casoware-custom-choices' ),
		};
	}

	/**
	 * @param non-empty-list<string> $names
	 */
	private static function names( array $names ): string {
		$more = count( $names ) - self::MAX_NAMES;

		if ( $more > 0 ) {
			$names = array_slice( $names, 0, self::MAX_NAMES );
			/* translators: %d: number of further names in a list. */
			$names[] = sprintf( _n( '%d more', '%d more', $more, 'casoware-custom-choices' ), $more );
		}

		return wp_sprintf( '%l', $names );
	}
}
