<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** What the status of a product says about who sees it. */
final class ProductStatus {
	/** Before everybody sees it. WooCommerce shows and sells it to those who may edit it. */
	private const UNPUBLISHED = array( 'draft', 'pending', 'private', 'future' );

	/** Whether everybody sees the product once somebody publishes it. Not so in the trash, or in a status of another plugin. */
	public static function is_unpublished( string|false $status ): bool {
		return in_array( $status, self::UNPUBLISHED, true );
	}
}
