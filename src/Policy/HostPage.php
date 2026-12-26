<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use Casoware\CustomChoices\Catalog\ProductStatus;

/**
 * Whether a product has a page that the caller can open. The choices of any other one are not told to whoever asks for them.
 */
final class HostPage {
	/**
	 * It is published, without a password, and sold on its own, and so is the variation, which belongs to it. Whoever may
	 * edit a product can try it before it is published.
	 */
	public static function is_open( int $product_id, ?int $variation_id ): bool {
		foreach ( array_filter( array( $product_id, $variation_id ) ) as $id ) {
			$status = get_post_status( $id );
			$is_own = $id === $product_id && ProductStatus::is_unpublished( $status ) && current_user_can( 'edit_post', $id );

			if ( ( 'publish' !== $status && ! $is_own ) || SalesPolicy::is_closed( $id ) ) {
				return false;
			}
		}

		return 'product' === get_post_type( $product_id )
			&& ! post_password_required( $product_id )
			&& ( null === $variation_id || wp_get_post_parent_id( $variation_id ) === $product_id );
	}
}
