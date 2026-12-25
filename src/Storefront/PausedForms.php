<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Quote\QuoteService;
use WC_Product;
use WP_Block;

/**
 * While new configurations are paused, a product that cannot be bought without its choices has no add form. One whose
 * choices are all optional keeps the form of WooCommerce, and FormRenderer says in it that there is nothing to choose.
 */
final readonly class PausedForms {
	private const FORMS = array( 'single-product/add-to-cart/simple.php', 'single-product/add-to-cart/variable.php' );

	public function __construct(
		private QuoteService $quotes,
		private FormRenderer $renderer,
	) {}

	public function register(): void {
		// After Placement, which would lead to a form on another page, and before OwnedProducts and ClosedProducts.
		add_filter( 'wc_get_template', array( $this, 'replace_form' ), 6, 2 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( $this, 'replace_block' ), 6, 3 );
	}

	/** The add form of WooCommerce for the current product. */
	public function replace_form( mixed $file, mixed $name ): mixed {
		return in_array( $name, self::FORMS, true ) && $this->is_closed( $GLOBALS['product'] ?? null ) ? dirname( CWCHOICE_FILE ) . '/templates/paused.php' : $file;
	}

	public function replace_block( string $html, mixed $block, mixed $instance ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		if ( ! $instance instanceof WP_Block || ! $this->is_closed( wc_get_product( $instance->context['postId'] ?? 0 ) ) ) {
			return $html;
		}

		ob_start();
		Template::render( 'paused', array() );

		return (string) ob_get_clean();
	}

	private function is_closed( mixed $product ): bool {
		return $product instanceof WC_Product && $this->renderer->is_paused( $product )
			&& true === $this->quotes->need_configuration( array( array( $product->get_id(), null ) ), is_shown: true )[0];
	}
}
