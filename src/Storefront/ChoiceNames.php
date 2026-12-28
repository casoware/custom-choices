<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Cart\GroupCart;
use Casoware\CustomChoices\Quote\ChoiceText;
use Closure;
use WP_REST_Request;

/**
 * Shoppers do not see the name of a product that is only there as a choice, but WooCommerce tells it when it is out of
 * stock, and hands it to scripts. Messages name the main product with the question and the answer, and the row in the
 * answer of the Store API is called by the question and the answer alone.
 *
 * Nothing that is stored or handed on gets this name. The names are those of the products while the cart is calculated,
 * because a carrier keeps what is in a parcel and the order takes that over, while an order takes over its items, and
 * from the moment the cart is found to be in order: what follows in a checkout is the order and its payment.
 */
final class ChoiceNames {
	/** Whether the texts of this moment are for the shopper. */
	private bool $is_active = false;

	/** Whether a request to the Store API is going on. */
	private bool $is_answering = false;

	/** How many things are going on in which the products have their own names. */
	private int $paused = 0;

	public function __construct( private readonly GroupCart $groups ) {}

	public function register(): void {
		add_filter( 'woocommerce_product_get_name', array( $this, 'name' ), 10, 2 );
		add_filter( 'woocommerce_product_variation_get_name', array( $this, 'name' ), 10, 2 );
		add_filter( 'woocommerce_product_title', array( $this, 'title' ), 10, 2 );

		// Around the checks of WooCommerce on the classic cart and checkout. In the Store API they are the last ones.
		add_action( 'woocommerce_check_cart_items', array( $this, 'enter' ), PHP_INT_MIN );
		add_action( 'woocommerce_check_cart_items', array( $this, 'leave' ), PHP_INT_MAX );

		// Pages with blocks have the first answer in them, without a request.
		add_filter( 'rest_request_before_callbacks', array( $this, 'begin' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'end' ), PHP_INT_MAX );
		add_filter( 'woocommerce_hydration_dispatch_request', array( $this, 'begin_hydration' ), 10, 2 );
		add_filter( 'woocommerce_hydration_request_after_callbacks', array( $this, 'end' ), PHP_INT_MAX );
		add_filter( 'woocommerce_cart_item_permalink', array( $this, 'show' ), PHP_INT_MAX );

		add_action( 'woocommerce_before_calculate_totals', array( $this, 'pause' ), PHP_INT_MIN, 0 );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'resume' ), PHP_INT_MAX, 0 );
		add_action( 'woocommerce_before_get_rates_for_package', array( $this, 'pause' ), PHP_INT_MIN, 0 );
		add_action( 'woocommerce_after_get_rates_for_package', array( $this, 'resume' ), PHP_INT_MAX, 0 );
		add_filter( 'woocommerce_checkout_create_order_line_item_object', array( $this, 'pause_for_item' ), PHP_INT_MIN );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'resume' ), PHP_INT_MAX, 0 );
	}

	/** In a message. */
	public function name( mixed $name, mixed $product ): mixed {
		return $this->text( $name, $product, static fn( GroupRow $row, string $choice ): string => ChoiceText::with_product( $row->belongs_to(), $choice ) );
	}

	/** In a row. */
	public function title( mixed $title, mixed $product ): mixed {
		return $this->text( $title, $product, static fn( GroupRow $row, string $choice ): string => $choice );
	}

	/**
	 * @param Closure(GroupRow, string): string $write
	 */
	private function text( mixed $name, mixed $product, Closure $write ): mixed {
		if ( ! $this->is_active || $this->paused > 0 || null === WC()->cart ) {
			return $name;
		}

		foreach ( WC()->cart->cart_contents as $row ) {
			if ( isset( $row['cwchoice'] ) && $product === $row['data'] ) {
				++$this->paused;

				try {
					$part = GroupRow::of( $this->groups, $row );
					$text = $part?->choice_text() ?? '';

					return null === $part || '' === $text ? $name : $write( $part, $text );
				} finally {
					--$this->paused;
				}
			}
		}

		return $name;
	}

	public function enter(): void {
		$this->is_active = true;
	}

	public function leave(): void {
		$this->is_active = false;
	}

	/**
	 * @param mixed $response Of others.
	 * @param mixed $handler
	 * @param mixed $request
	 */
	public function begin( mixed $response, mixed $handler, mixed $request ): mixed {
		$this->is_answering = $request instanceof WP_REST_Request && str_starts_with( $request->get_route(), '/wc/store/' );
		$this->is_active    = $this->is_answering;

		// What an error has broken off before is over.
		if ( $this->is_answering ) {
			$this->paused = 0;
		}

		return $response;
	}

	/**
	 * @param mixed $response Of others.
	 * @param mixed $request
	 */
	public function begin_hydration( mixed $response, mixed $request ): mixed {
		return $this->begin( $response, null, $request );
	}

	/** The answer of the Store API asks for the link of a row right before its name. The parcels come after the rows. */
	public function show( mixed $link ): mixed {
		$this->is_active = $this->is_active || $this->is_answering;

		return $link;
	}

	public function end( mixed $response ): mixed {
		$this->is_answering = false;
		$this->is_active    = false;

		return $response;
	}

	public function pause(): void {
		++$this->paused;
	}

	public function pause_for_item( mixed $item ): mixed {
		$this->pause();

		return $item;
	}

	public function resume(): void {
		$this->paused = max( 0, $this->paused - 1 );
	}
}
