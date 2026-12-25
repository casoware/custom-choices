<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Quote\QuoteService;
use WC_Product;
use WP_Block;

/**
 * While new configurations are paused, a product that cannot be bought without its choices has no add form. One whose
 * choices are all optional keeps the form of WooCommerce, and FormRenderer says in it that there is nothing to choose.
 * Neither has a product whose definition with its parts is paused, whatever the setting says.
 */
final readonly class PausedForms {
	private const FORMS = array( 'single-product/add-to-cart/simple.php', 'single-product/add-to-cart/variable.php' );

	public function __construct(
		private QuoteService $quotes,
		private FormRenderer $renderer,
		private Placement $placement,
	) {}

	public function register(): void {
		// After Placement, which would lead to a form on another page, and before OwnedProducts and ClosedProducts.
		add_filter( 'wc_get_template', array( $this, 'replace_form' ), 6, 2 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( $this, 'replace_block' ), 6, 3 );
		add_filter( 'woocommerce_structured_data_product_offer', array( $this, 'offer' ), 20, 2 );
	}

	/** The add form of WooCommerce for the current product. */
	public function replace_form( mixed $file, mixed $name ): mixed {
		$notice = in_array( $name, self::FORMS, true ) ? $this->notice( $GLOBALS['product'] ?? null ) : null;

		return null === $notice ? $file : dirname( CWCHOICE_FILE ) . "/templates/$notice.php";
	}

	public function replace_block( string $html, mixed $block, mixed $instance ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		$notice = $instance instanceof WP_Block ? $this->notice( wc_get_product( $instance->context['postId'] ?? 0 ) ) : null;

		if ( null === $notice ) {
			return $html;
		}

		ob_start();
		Template::render( $notice, array() );

		return (string) ob_get_clean();
	}

	/**
	 * What search engines read about a product that nobody can buy now.
	 *
	 * @param mixed $offer Of schema.org.
	 */
	public function offer( mixed $offer, mixed $product ): mixed {
		return is_array( $offer ) && null !== $this->notice( $product )
			? array( 'availability' => 'https://schema.org/OutOfStock' ) + array_diff_key( $offer, array( 'checkoutPageURLTemplate' => true ) )
			: $offer;
	}

	/** The template that takes the place of the add form. Null for a product that can be bought. */
	private function notice( mixed $product ): ?string {
		return match ( true ) {
			! $product instanceof WC_Product => null,
			$this->placement->is_on_hold( $product ) => 'on-hold',
			$this->renderer->is_paused( $product ) && true === $this->quotes->need_configuration( array( array( $product->get_id(), null ) ), is_shown: true )[0] => 'paused',
			default => null,
		};
	}
}
