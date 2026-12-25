<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

/** What the form says about a box that the shopper fills. */
final class KitText {
	/**
	 * How much is in the box, such as "4 of 6".
	 *
	 * @return string With %s for the number of items, which the script writes, too.
	 */
	public static function count( int $min, int $max ): string {
		if ( $min > 0 && $min < $max ) {
			/* translators: %s: number of items in the box. */
			return __( '%s chosen', 'casoware-custom-choices' );
		}

		/* translators: 1: number of items in the box, 2: number of items that fill it. */
		return sprintf( __( '%1$s of %2$s', 'casoware-custom-choices' ), '%s', number_format_i18n( $max ) );
	}
}
