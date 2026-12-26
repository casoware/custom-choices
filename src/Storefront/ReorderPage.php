<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Cart\EarlierBuild;
use Casoware\CustomChoices\Cart\HostForm;
use Casoware\CustomChoices\Cart\Reorders;
use Casoware\CustomChoices\Quote\QuoteLimit;
use Casoware\CustomChoices\Quote\QuoteService;
use Casoware\CustomChoices\Quote\Rejection;
use WC_Product;

/**
 * Configured products of an earlier order, above the cart. Each one is reviewed in the form of its product, which is
 * filled in with the choices of that time and shows the price of today. Only there it can be put into the cart.
 */
final readonly class ReorderPage {
	private const REVIEW = 'cwchoice_again';
	private const DROP   = 'cwchoice_again_drop';
	private const STYLE  = 'cwchoice-reorder';

	/** WooCommerce ties the nonce of a guest to the session when the action starts with its name. */
	private const ACTION = 'woocommerce-cwchoice-again';

	public function __construct(
		private Reorders $reorders,
		private QuoteService $quotes,
		private QuoteLimit $limit,
		private Reviews $reviews,
		private Placement $placement,
	) {}

	public function register(): void {
		add_action( 'wp_loaded', array( $this, 'handle' ), 15 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );

		add_action( 'woocommerce_before_cart', array( $this, 'show' ), 20 );
		add_action( 'woocommerce_cart_is_empty', array( $this, 'show' ), 5 );
		add_filter( 'render_block_woocommerce/cart', array( $this, 'show_before' ) );
	}

	public function handle(): void {
		$review = self::parameter( self::REVIEW );
		$drop   = self::parameter( self::DROP );

		if ( ( '' === $review && '' === $drop ) || null === WC()->cart ) {
			return;
		}

		wc_nocache_headers();
		$url = wc_get_cart_url();

		if ( false === wp_verify_nonce( self::parameter( '_wpnonce' ), self::ACTION ) ) {
			wc_add_notice( esc_html__( 'This page is out of date. Please try again.', 'casoware-custom-choices' ), 'error' );
		} elseif ( '' !== $drop ) {
			$this->reorders->drop( $drop );
		} else {
			$url = $this->review( $review ) ?? $url;
		}

		wp_safe_redirect( $url );
		exit;
	}

	/** Above the classic cart, also when it is empty. */
	public function show(): void {
		$builds = null === WC()->cart ? array() : $this->builds();

		if ( array() !== $builds ) {
			Template::render( 'reorder', array( 'builds' => $builds ) );
		}
	}

	/** Above the Cart block, which has no place of its own for it. */
	public function show_before( string $html ): string {
		ob_start();
		$this->show();

		return ob_get_clean() . $html;
	}

	public function enqueue(): void {
		if ( is_cart() && null !== WC()->cart && array() !== $this->reorders->all() ) {
			wp_register_style( self::STYLE, false, array(), CWCHOICE_VERSION );
			wp_add_inline_style(
				self::STYLE,
				'.cwchoice-reorder { margin-block-end: 2em; padding: 1em; border: 1px solid; border-inline-start-width: 4px; }
				.cwchoice-reorder p, .cwchoice-reorder ul { margin: 0; padding: 0; list-style: none; }
				.cwchoice-reorder__title { font-weight: 600; }
				.cwchoice-reorder li { display: flex; flex-wrap: wrap; gap: .25em 1.25em; align-items: center; margin-block-start: .75em; }
				.cwchoice-reorder li > :first-child { flex: 1 1 16em; }'
			);
			wp_enqueue_style( self::STYLE );
		}
	}

	/**
	 * @return string|null The page with the filled in form. Null when there is none; the cart then says why.
	 */
	private function review( string $id ): ?string {
		$build   = $this->reorders->build( $id );
		$product = $this->reorders->all()[ $id ]['product'] ?? 0;

		if ( null === $build || ! HostForm::is_shown( $this->quotes, $product ) ) {
			return null;
		}

		try {
			$this->limit->take( 'quote' );
		} catch ( Rejection $refusal ) {
			wc_add_notice( esc_html( implode( ' ', $refusal->messages() ) ), 'error' );
			return null;
		}

		$submission = ( new ReorderMatch( $this->quotes ) )->find( $build->selection );
		$token      = $this->reviews->keep( $submission, null, 0, again: $id, is_first: true );

		return add_query_arg( FormHandler::REVIEW, $token, $this->form_url( $product ) ) . '#' . FormView::id( $product, 'changes' );
	}

	/**
	 * @return list<array{name: string, order: string, problem: string, link: string, url: string, drop: string}>
	 */
	private function builds(): array {
		$builds = array();

		foreach ( $this->reorders->all() as $id => $reorder ) {
			$build    = $this->reorders->build( $id );
			$has_form = HostForm::is_shown( $this->quotes, $reorder['product'] );

			list( $problem, $link, $url ) = match ( true ) {
				$has_form && null !== $build                              => array( '', __( 'Review and add', 'casoware-custom-choices' ), self::link( self::REVIEW, $id ) ),
				$has_form                                                 => array( __( 'What you chose then cannot be read any more.', 'casoware-custom-choices' ), __( 'Configure again', 'casoware-custom-choices' ), $this->form_url( $reorder['product'] ) ),
				HostForm::is_plain( $this->quotes, $reorder['product'] ) => array( __( 'This product no longer has the choices that you made.', 'casoware-custom-choices' ), __( 'View product', 'casoware-custom-choices' ), (string) get_permalink( $reorder['product'] ) ),
				default                                                   => array( __( 'This product is not available at the moment.', 'casoware-custom-choices' ), '', '' ),
			};
			$apart = $has_form ? array() : self::apart( $build );

			$builds[] = array(
				'name'    => $reorder['name'],
				'order'   => $build->order ?? '',
				/* translators: %s: list of products with their numbers of units. */
				'problem' => array() === $apart ? $problem : $problem . ' ' . sprintf( __( 'Ordered together with it, and not added to your cart either: %s', 'casoware-custom-choices' ), implode( ', ', $apart ) ),
				'link'    => $link,
				'url'     => $url,
				'drop'    => self::link( self::DROP, $id ),
			);
		}

		return $builds;
	}

	/**
	 * Accessories that were chosen in the form and bought as items of their own. Order again leaves them to the review,
	 * so without one somebody has to say that they are missing.
	 *
	 * @return list<string>
	 */
	private static function apart( ?EarlierBuild $build ): array {
		$apart = array_filter( $build->lines ?? array(), static fn( array $line ): bool => $line['independent'] );

		/* translators: 1: name of a product, 2: number of units. */
		return array_values( array_map( static fn( array $line ): string => sprintf( __( '%1$s × %2$s', 'casoware-custom-choices' ), $line['name'], number_format_i18n( $line['units'] ) ), $apart ) );
	}

	private function form_url( int $product_id ): string {
		$product = wc_get_product( $product_id );

		return FormPlaces::url( $product_id, false === $product ? null : $this->placement->of( $product ) );
	}

	private static function link( string $what, string $id ): string {
		return add_query_arg(
			array(
				$what      => $id,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			wc_get_cart_url()
		);
	}

	private static function parameter( string $name ): string {
		return is_string( $_GET[ $name ] ?? null ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- handle() checks it first.
	}
}
