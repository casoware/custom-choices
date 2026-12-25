<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Quote\QuoteService;
use WC_Product;
use WP_Block;
use WP_Post;

/**
 * Where the choices of a product are asked: in the add form of its page, or wherever the merchant put the block or the
 * shortcode. There is one form for each product and page.
 *
 * A form that is placed by hand is the add form of WooCommerce for that product, with its attributes, quantity and
 * button. On the product page it is left out then, and a link says where it is.
 */
final class Placement {
	private const TYPES = array( 'simple', 'variable' );

	/** @var array<int, true> Products whose form is on the page. */
	private array $claimed = array();

	/** The product whose form is being placed by hand. */
	private ?int $placing = null;

	/** Requests to an API that are being answered, also those that the page makes for its scripts. */
	private int $answering = 0;

	public function __construct( private readonly QuoteService $quotes ) {}

	public function register(): void {
		// Before ClosedProducts: what is not sold at all has no form anywhere.
		add_filter( 'wc_get_template', array( $this, 'replace_form' ), 5, 2 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( $this, 'replace_block' ), 5, 3 );

		foreach ( array(
			'rest_request_before_callbacks'          => 1,
			'rest_request_after_callbacks'           => -1,
			'woocommerce_hydration_dispatch_request' => 1,
			'woocommerce_hydration_request_after_callbacks' => -1,
		) as $hook => $step ) {
			add_filter(
				$hook,
				function ( mixed $response ) use ( $step ): mixed {
					$this->answering += $step;
					return $response;
				},
				$step > 0 ? PHP_INT_MIN : PHP_INT_MAX
			);
		}
	}

	/** Whether the choices of a product belong into the add form that is being shown. */
	public function is_here( WC_Product $product ): bool {
		$place = in_array( $product->get_type(), self::TYPES, true ) ? $this->of( $product ) : null;

		return $this->is_placing( $product->get_id() ) ? null !== $place : 'form' === $place;
	}

	public function is_placing( int $product_id ): bool {
		return $product_id === $this->placing;
	}

	/** See QuoteService::placement(). */
	public function of( WC_Product $product ): ?string {
		return $this->quotes->placement( $product->get_id(), self::variations( $product ) );
	}

	/** See QuoteService::is_on_hold(). */
	public function is_on_hold( WC_Product $product ): bool {
		return $this->quotes->is_on_hold( $product->get_id(), self::variations( $product ) );
	}

	/** Look at these products at once, before each is asked about. */
	public function prepare( WC_Product ...$products ): void {
		$variations = array();

		foreach ( $products as $product ) {
			$variations[ $product->get_id() ] = self::variations( $product );
		}

		$this->quotes->prepare_placements( $variations );
	}

	/**
	 * @return list<int>
	 */
	private static function variations( WC_Product $product ): array {
		return $product->is_type( 'variable' ) ? array_values( array_map( intval( ... ), $product->get_children() ) ) : array();
	}

	/** True for the first form of a product on the page. */
	public function claim( int $product_id ): bool {
		$is_first                     = ! isset( $this->claimed[ $product_id ] );
		$this->claimed[ $product_id ] = true;

		return $is_first;
	}

	/**
	 * The complete form of a product, for the block and the shortcode.
	 *
	 * @return string Empty when the form is on the page already. Staff get to know why there is none.
	 */
	public function show( int $product_id ): string {
		// Others run the content of a page for its description, or to answer with it. A block theme does the latter
		// before it shows a product.
		if ( $this->answering > 0 || isset( $this->claimed[ $product_id ] ) || null !== $this->placing || doing_action( 'wp_head' ) || is_feed() || is_admin() ) {
			return '';
		}

		$product = wc_get_product( $product_id );

		if ( $product instanceof WC_Product && self::is_visible( $product ) && in_array( $product->get_type(), self::TYPES, true ) && $this->is_on_hold( $product ) ) {
			ob_start();
			Template::render( 'on-hold', array() );

			return (string) ob_get_clean();
		}

		if ( ! $product instanceof WC_Product || ! self::is_visible( $product ) || ! in_array( $product->get_type(), self::TYPES, true ) || null === $this->of( $product ) ) {
			return current_user_can( 'edit_posts' )
				? '<p class="cwchoice-staff">' . esc_html(
					sprintf(
						/* translators: %d: ID of a product. */
						__( 'Only staff can see this: there is no form for the product with the ID %d. It has to be published, simple or variable, and have choices.', 'casoware-custom-choices' ),
						$product_id
					)
				) . '</p>'
				: '';
		}

		$outer         = array_intersect_key( $GLOBALS, array_flip( array( 'post', 'product' ) ) );
		$this->placing = $product_id;
		add_filter( 'woocommerce_add_to_cart_form_action', '__return_empty_string', PHP_INT_MAX );
		self::use_globals(
			array(
				'post'    => get_post( $product_id ),
				'product' => $product,
			)
		);
		ob_start();

		try {
			// The page may have no other place for what WooCommerce says after an add.
			wc_print_notices();
			do_action( 'woocommerce_' . $product->get_type() . '_add_to_cart' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- The form of WooCommerce, as on the product page.
		} finally {
			$html          = (string) ob_get_clean();
			$this->placing = null;
			remove_filter( 'woocommerce_add_to_cart_form_action', '__return_empty_string', PHP_INT_MAX );
			self::use_globals( $outer );
		}

		return '<div class="woocommerce cwchoice-place"><div class="product">' . $html . '</div></div>';
	}

	/** The add form of WooCommerce for the current product. */
	public function replace_form( mixed $file, mixed $name ): mixed {
		$product = $GLOBALS['product'] ?? null;

		return $product instanceof WC_Product && in_array( $name, array_map( static fn( string $type ): string => "single-product/add-to-cart/$type.php", self::TYPES ), true ) && $this->is_elsewhere( $product )
			? dirname( CWCHOICE_FILE ) . '/templates/native-form.php'
			: $file;
	}

	/**
	 * @param array<string, mixed> $block Parsed.
	 */
	public function replace_block( string $html, array $block, WP_Block $instance ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		$product = wc_get_product( $instance->context['postId'] ?? 0 );

		if ( ! $product instanceof WC_Product || ! $this->is_elsewhere( $product ) ) {
			return $html;
		}

		ob_start();
		self::point( $product->get_id() );

		return (string) ob_get_clean();
	}

	/** In place of an add form: where the form with the choices is. */
	public static function point( int $product_id ): void {
		$page = FormPlaces::find( $product_id );

		Template::render(
			'elsewhere',
			array(
				'id'      => FormView::id( $product_id, 'elsewhere' ),
				'form'    => FormView::id( $product_id, 'form' ),
				// When it belongs on this very page, it is further down or missing.
				'url'     => null === $page || get_queried_object_id() === $page ? '' : (string) get_permalink( $page ),
				'product' => $product_id,
				'staff'   => current_user_can( 'edit_posts' ),
			)
		);
	}

	private function is_elsewhere( WC_Product $product ): bool {
		return ! $this->is_placing( $product->get_id() ) && in_array( $product->get_type(), self::TYPES, true ) && 'manual' === $this->of( $product );
	}

	private static function is_visible( WC_Product $product ): bool {
		return ( 'publish' === $product->get_status() || current_user_can( 'edit_post', $product->get_id() ) ) && ! post_password_required( $product->get_id() );
	}

	/**
	 * Set the product that the templates of WooCommerce and of other plugins show.
	 *
	 * @param array<string, mixed> $current `post` and `product`; what is missing was not set.
	 */
	private static function use_globals( array $current ): void {
		unset( $GLOBALS['post'], $GLOBALS['product'] );

		if ( ( $current['post'] ?? null ) instanceof WP_Post ) {
			$GLOBALS['post'] = $current['post']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- For a while. The page gets its own back.
			setup_postdata( $current['post'] );
		}

		// After WooCommerce, which looks the product of a post up by itself.
		if ( isset( $current['product'] ) ) {
			$GLOBALS['product'] = $current['product']; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Of WooCommerce.
		}
	}
}
