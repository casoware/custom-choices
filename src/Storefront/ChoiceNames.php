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
 * Nothing that is stored gets this name: while an order takes over the names of its items, they are those of the
 * products.
 */
final class ChoiceNames {
	/** Whether the texts of this moment are for the shopper. */
	private bool $is_active = false;

	private bool $is_paused = false;

	/** What it was before the checks. */
	private bool $was_active = false;

	public function __construct( private readonly GroupCart $groups ) {}

	public function register(): void {
		add_filter( 'woocommerce_product_get_name', array( $this, 'name' ), 10, 2 );
		add_filter( 'woocommerce_product_variation_get_name', array( $this, 'name' ), 10, 2 );
		add_filter( 'woocommerce_product_title', array( $this, 'title' ), 10, 2 );

		// Around the checks of WooCommerce on the classic cart and checkout.
		add_action( 'woocommerce_check_cart_items', array( $this, 'enter' ), PHP_INT_MIN );
		add_action( 'woocommerce_check_cart_items', array( $this, 'leave' ), PHP_INT_MAX );

		// Pages with blocks have the first answer in them, without a request.
		add_filter( 'rest_request_before_callbacks', array( $this, 'begin' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'end' ), PHP_INT_MAX );
		add_filter( 'woocommerce_hydration_dispatch_request', array( $this, 'begin_hydration' ), 10, 2 );
		add_filter( 'woocommerce_hydration_request_after_callbacks', array( $this, 'end' ), PHP_INT_MAX );

		add_filter( 'woocommerce_checkout_create_order_line_item_object', array( $this, 'pause' ), PHP_INT_MIN );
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
		if ( ! $this->is_active || $this->is_paused || null === WC()->cart ) {
			return $name;
		}

		foreach ( WC()->cart->cart_contents as $row ) {
			if ( isset( $row['cwchoice'] ) && $product === $row['data'] ) {
				$this->is_paused = true;

				try {
					$part = GroupRow::of( $this->groups, $row );
					$text = $part?->choice_text() ?? '';

					return null === $part || '' === $text ? $name : $write( $part, $text );
				} finally {
					$this->is_paused = false;
				}
			}
		}

		return $name;
	}

	public function enter(): void {
		$this->was_active = $this->is_active;
		$this->is_active  = true;
	}

	public function leave(): void {
		$this->is_active = $this->was_active;
	}

	/**
	 * @param mixed $response Of others.
	 * @param mixed $handler
	 * @param mixed $request
	 */
	public function begin( mixed $response, mixed $handler, mixed $request ): mixed {
		$this->is_active = $request instanceof WP_REST_Request && str_starts_with( $request->get_route(), '/wc/store/' );

		return $response;
	}

	/**
	 * @param mixed $response Of others.
	 * @param mixed $request
	 */
	public function begin_hydration( mixed $response, mixed $request ): mixed {
		return $this->begin( $response, null, $request );
	}

	public function end( mixed $response ): mixed {
		$this->is_active = false;

		return $response;
	}

	public function pause( mixed $item ): mixed {
		$this->is_paused = true;

		return $item;
	}

	public function resume(): void {
		$this->is_paused = false;
	}
}
