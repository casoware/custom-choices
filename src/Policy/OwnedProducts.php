<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use Casoware\CustomChoices\Catalog\OwnerConflicts;
use WC_Product;
use WP_Block;

/**
 * A product with choices for whose options another plugin charges as well has no add form. The shopper would see the
 * options of both, and PurchaseGuard refuses either.
 */
final readonly class OwnedProducts {
	private const FORMS = array( 'simple', 'variable' );

	public function __construct( private OwnerConflicts $conflicts ) {}

	public function register(): void {
		// After Placement, which would lead to a form on another page, and before ClosedProducts.
		add_filter( 'wc_get_template', array( $this, 'replace_form' ), 7, 2 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( $this, 'replace_block' ), 7, 3 );
	}

	/** The add form of WooCommerce for the current product. */
	public function replace_form( mixed $file, mixed $name ): mixed {
		$product = $GLOBALS['product'] ?? null;

		return in_array( $name, array_map( static fn( string $type ): string => "single-product/add-to-cart/$type.php", self::FORMS ), true ) && $product instanceof WC_Product && $this->is_closed( $product->get_id() ) ? self::notice() : $file;
	}

	public function replace_block( string $html, mixed $block, mixed $instance ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		if ( ! $instance instanceof WP_Block || ! $this->is_closed( (int) ( $instance->context['postId'] ?? 0 ) ) ) {
			return $html;
		}

		ob_start();
		require self::notice();

		return (string) ob_get_clean();
	}

	/** Not when a variation is left for which no definition is meant: that one is sold as before. */
	private function is_closed( int $product_id ): bool {
		$is_closed = $product_id > 0 && ( $this->conflicts->among( array( $product_id ) )[ $product_id ] ?? false );

		if ( $is_closed ) {
			$this->conflicts->note( array( $product_id ) );
		}

		return $is_closed;
	}

	private static function notice(): string {
		return dirname( CWCHOICE_FILE ) . '/templates/two-owners.php';
	}
}
