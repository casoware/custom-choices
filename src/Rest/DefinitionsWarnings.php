<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use Casoware\CustomChoices\Catalog\Warning;

/** Tells the author of a definition what the shop will do with it that is easily overlooked. */
final class DefinitionsWarnings {
	/** So many names are told. */
	private const MAX_NAMES = 5;

	/**
	 * @param list<Warning> $warnings
	 * @return list<array{code: string, message: string}>
	 */
	public static function of( array $warnings ): array {
		return array_map(
			static fn( Warning $warning ): array => array(
				'code'    => $warning->code,
				'message' => sprintf( self::text( $warning->code, array() !== $warning->parts ), self::names( $warning->names ), self::names( $warning->parts ) ),
			),
			$warnings
		);
	}

	private static function text( string $code, bool $has_parts ): string {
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
			/* translators: %s: names of products. */
			'no_weight'            => __( 'Carriers get a weight of 0 for %s. Enter the weight of the product.', 'casoware-custom-choices' ),
			/* translators: %s: names of products. */
			'no_weight_with_parts' => __( 'Carriers get a weight of 0 for %s, whatever is in it. Enter the weight of the product. Or choose the package "Assembled in one package" and the weight "Packaging and installed parts" under Settings, Shipping.', 'casoware-custom-choices' ),
			'no_weight_packed'     => $has_parts
				/* translators: 1: names of products, 2: names of parts of these products. */
				? __( 'Carriers can get a weight of 0 for %1$s, because it weighs as much as its packaging and the installed parts. Enter the weight of %2$s, or that of the packaging under Settings, Shipping.', 'casoware-custom-choices' )
				/* translators: %s: names of products. */
				: __( 'Carriers can get a weight of 0 for %s, because it weighs as much as its packaging and the installed parts, and it can be without any. Enter the weight of the packaging under Settings, Shipping.', 'casoware-custom-choices' ),
			/* translators: %s: names of products. */
			'options_left_out'     => __( 'Another plugin has options for %s. Here nobody is asked for them, not even for required ones, and they are not charged.', 'casoware-custom-choices' ),
			/* translators: %s: coupon codes. */
			default               => __( 'These coupons exclude a choice or products on sale, so they are refused for the whole cart once such a choice is in it: %s.', 'casoware-custom-choices' ),
		};
	}

	/**
	 * @param list<string> $names As the shop stores them, which is HTML for a product.
	 */
	private static function names( array $names ): string {
		$more = count( $names ) - self::MAX_NAMES;

		if ( $more > 0 ) {
			$names = array_slice( $names, 0, self::MAX_NAMES );
			/* translators: %d: number of further names in a list. */
			$names[] = sprintf( _n( '%d more', '%d more', $more, 'casoware-custom-choices' ), $more );
		}

		return html_entity_decode( (string) wp_sprintf( '%l', $names ), ENT_QUOTES, 'UTF-8' );
	}
}
