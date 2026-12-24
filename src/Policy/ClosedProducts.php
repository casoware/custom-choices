<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use WC_Order_Item_Product;
use WC_Product;
use WP_Block;

/**
 * How a closed product looks wherever it is still shown, to whoever sees it: no button, no link to a page that
 * customers cannot open, and no variation of an open product that cannot be bought.
 */
final class ClosedProducts {
	private const FORMS = array( 'simple', 'variable', 'grouped', 'external' );

	public function register(): void {
		add_filter( 'wc_get_template', array( $this, 'replace_form' ), 10, 2 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( $this, 'replace_block' ), PHP_INT_MAX, 3 );
		add_filter( 'woocommerce_available_variation', array( $this, 'leave_out_variation' ), PHP_INT_MAX, 3 );

		// Buttons of lists and of themes.
		add_filter( 'woocommerce_product_supports', array( $this, 'supports' ), 20, 3 );
		add_filter( 'woocommerce_product_add_to_cart_url', array( $this, 'button_url' ), 20, 2 );
		add_filter( 'woocommerce_product_add_to_cart_text', array( $this, 'button_text' ), 20, 2 );

		add_filter( 'woocommerce_cart_item_permalink', array( $this, 'cart_link' ), 20, 2 );
		add_filter( 'woocommerce_order_item_permalink', array( $this, 'order_link' ), 20, 2 );

		// Without a page there is no place for a review. WooCommerce asks buyers for one by email.
		add_filter( 'comments_open', array( $this, 'takes_reviews' ), 10, 2 );
	}

	/** The add form of WooCommerce for the current product. Only staff can get here. */
	public function replace_form( mixed $file, mixed $name ): mixed {
		$product = $GLOBALS['product'] ?? null;

		return self::is_closed( $product ) && in_array( $name, array_map( static fn( string $type ): string => "single-product/add-to-cart/$type.php", self::FORMS ), true ) ? self::notice() : $file;
	}

	public function replace_block( string $html, mixed $block, mixed $instance ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		if ( ! $instance instanceof WP_Block || ! SalesPolicy::is_closed( (int) ( $instance->context['postId'] ?? 0 ) ) ) {
			return $html;
		}

		ob_start();
		require self::notice();

		return (string) ob_get_clean();
	}

	/**
	 * WooCommerce removes an empty entry from the list and answers an AJAX request for one with nothing.
	 */
	public function leave_out_variation( mixed $data, mixed $product, mixed $variation ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		return self::is_closed( $variation ) ? false : $data;
	}

	public function supports( mixed $supports, mixed $feature, mixed $product ): mixed {
		return 'ajax_add_to_cart' === $feature && self::is_closed( $product ) ? false : $supports;
	}

	public function button_url( mixed $url, mixed $product ): mixed {
		return self::is_closed( $product ) ? $product->get_permalink() : $url;
	}

	public function button_text( mixed $text, mixed $product ): mixed {
		return self::is_closed( $product ) ? __( 'Not sold separately', 'casoware-custom-choices' ) : $text;
	}

	/**
	 * @param mixed $row Of the cart.
	 */
	public function cart_link( mixed $url, mixed $row ): mixed {
		return is_array( $row ) && self::is_closed( $row['data'] ?? null ) ? '' : $url;
	}

	public function order_link( mixed $url, mixed $item ): mixed {
		return $item instanceof WC_Order_Item_Product && SalesPolicy::is_closed( $item->get_variation_id() > 0 ? $item->get_variation_id() : $item->get_product_id() ) ? '' : $url;
	}

	public function takes_reviews( mixed $is_open, mixed $post_id ): mixed {
		return $is_open && ! SalesPolicy::is_closed( (int) $post_id );
	}

	/** @phpstan-assert-if-true WC_Product $product */
	private static function is_closed( mixed $product ): bool {
		return $product instanceof WC_Product && SalesPolicy::is_closed( $product->get_id() );
	}

	private static function notice(): string {
		return dirname( CWCHOICE_FILE ) . '/templates/not-sold-alone.php';
	}
}
