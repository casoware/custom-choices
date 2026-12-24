<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use Casoware\CustomChoices\Catalog\SalesModes;
use WC_Cache_Helper;
use WC_Product;
use WC_Product_Variation;

/**
 * What has to happen when the sales policy of a product changes, whoever changes it.
 *
 * WooCommerce also has a visibility of its own. A closed product is always hidden there, because feeds that run on a
 * schedule see the whole catalog and look only at that. A product that is opened again stays hidden until somebody
 * chooses where it is shown.
 */
final class ModeChange {
	public function register(): void {
		// Later than extensions that set metadata here.
		add_action( 'woocommerce_before_product_object_save', array( $this, 'hide' ), PHP_INT_MAX );

		foreach ( array( 'added', 'updated', 'deleted' ) as $change ) {
			add_action( "{$change}_post_meta", array( $this, 'apply' ), 10, 3 );
		}
	}

	/** Before a product is stored. The visibility of a variation is the one of its parent. */
	public function hide( mixed $product ): void {
		if ( $product instanceof WC_Product && ! $product instanceof WC_Product_Variation && SalesModes::is_closing( $product->get_meta( SalesModes::META ) ) ) {
			$product->set_catalog_visibility( 'hidden' );
		}
	}

	/** After the value was written, by a product or by code that writes metadata directly. */
	public function apply( mixed $meta_ids, mixed $product_id, mixed $key ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		if ( SalesModes::META !== $key ) {
			return;
		}

		$product_id = (int) $product_id;

		if ( 'product' === get_post_type( $product_id ) && SalesPolicy::is_closed( $product_id ) ) {
			wp_set_object_terms( $product_id, array( 'exclude-from-search', 'exclude-from-catalog' ), 'product_visibility', true );
		}

		// Page caches and search indexes listen to clean_post_cache().
		foreach ( array_filter( array( $product_id, (int) wp_get_post_parent_id( $product_id ) ) ) as $id ) {
			wc_delete_product_transients( $id );
			clean_post_cache( $id );
		}

		WC_Cache_Helper::get_transient_version( 'product_query', true );
		wp_cache_set_comments_last_changed();
	}
}
