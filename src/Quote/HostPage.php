<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Policy\SalesPolicy;

/**
 * Whether a product has a page that anybody can open. The choices of any other one are not told to whoever asks for them.
 */
final class HostPage {
	/** It is published, without a password, and sold on its own, and so is the variation, which belongs to it. */
	public static function is_open( int $product_id, ?int $variation_id ): bool {
		foreach ( array_filter( array( $product_id, $variation_id ) ) as $id ) {
			if ( 'publish' !== get_post_status( $id ) || SalesPolicy::is_closed( $id ) ) {
				return false;
			}
		}

		return 'product' === get_post_type( $product_id )
			&& ! post_password_required( $product_id )
			&& ( null === $variation_id || wp_get_post_parent_id( $variation_id ) === $product_id );
	}
}
