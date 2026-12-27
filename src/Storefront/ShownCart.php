<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Cart\GroupCart;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The cart as shoppers see it: a part that is a choice of another row has no row of its own, and that other row has its
 * price. The cart itself stays as it is, and so does everything that WooCommerce calculates from it.
 */
final class ShownCart {
	/** How many calculations of the cart are going on. */
	private int $calculating = 0;

	public function __construct( private readonly GroupCart $groups ) {}

	public function register(): void {
		// Pages with blocks have the first answer in them, without a request.
		add_filter( 'rest_request_after_callbacks', array( $this, 'answer' ), 10, 3 );
		add_filter( 'woocommerce_hydration_request_after_callbacks', array( $this, 'answer' ), 10, 3 );

		add_filter( 'woocommerce_cart_contents_count', array( $this, 'count' ) );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'enter' ), PHP_INT_MIN, 0 );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'leave' ), PHP_INT_MAX, 0 );
	}

	/**
	 * The number next to the cart. While the cart is calculated or checked, others ask for it as well, for example to
	 * charge a fee for each item: they get the number of all units, as they do without this plugin.
	 */
	public function count( mixed $count ): mixed {
		if ( ! is_numeric( $count ) || null === WC()->cart || $this->calculating > 0 || doing_action( 'woocommerce_check_cart_items' ) || doing_action( 'woocommerce_checkout_process' ) ) {
			return $count;
		}

		foreach ( WC()->cart->get_cart() as $row ) {
			$count -= true === GroupRow::of( $this->groups, $row )?->is_choice() ? $row['quantity'] : 0;
		}

		return $count;
	}

	public function enter(): void {
		++$this->calculating;
	}

	public function leave(): void {
		$this->calculating = max( 0, $this->calculating - 1 );
	}

	/**
	 * The prices in an answer of the Store API. The amounts of a choice move to the row that shows it: its own row stays
	 * in the answer with zeros, so the rows still add up to the total of the cart.
	 *
	 * Nobody saves the price of something that comes with the product, so an item without a price has no old one either:
	 * blocks would strike it through next to the zero. This changes the answer and not the product in the cart, whose
	 * sale counts for coupons.
	 *
	 * @param mixed $response To a request to the REST API.
	 * @param mixed $handler
	 * @param mixed $request
	 */
	public function answer( mixed $response, mixed $handler, mixed $request ): mixed {
		if ( ! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || ! str_starts_with( $request->get_route(), '/wc/store/' ) || null === WC()->cart ) {
			return $response;
		}

		$data = (array) $response->get_data();

		// The checkout answers with the cart inside, and so does every refusal because of a conflict, such as too little
		// stock. Each request of a batch comes here by itself. There are routes for the rows alone and for one of them.
		$cart  = (array) ( $data['__experimentalCart'] ?? ( (array) ( $data['data'] ?? array() ) )['cart'] ?? $data );
		$items = $cart['items'] ?? ( isset( $cart['key'] ) ? array( $cart ) : $cart );

		foreach ( is_array( $items ) ? $items : array() as $item ) {
			$row   = is_array( $item ) && is_object( $item['prices'] ?? null ) && is_object( $item['totals'] ?? null ) ? WC()->cart->get_cart_item( (string) ( $item['key'] ?? '' ) ) : null;
			$about = GroupRow::of( $this->groups, $row );

			if ( null !== $about ) {
				self::price( $about, $item['prices'], $item['totals'] );
			}
		}

		return $response;
	}

	private static function price( GroupRow $about, object $prices, object $totals ): void {
		$price = $about->is_choice() ? null : RowPrice::of( $about );

		if ( $about->is_choice() ) {
			self::write( $prices, 0, 0 );

			foreach ( array( 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_total_tax' ) as $name ) {
				$totals->$name = '0';
			}
		} elseif ( null !== $price ) {
			self::write( $prices, $price->unit, $price->regular );

			foreach ( array_combine( array( 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_total_tax' ), RowPrice::TOTALS ) as $name => $source ) {
				$totals->$name = self::minor( $price->totals[ $source ], (int) $totals->currency_minor_unit );
			}
		} elseif ( ! $about->is_host() && 0 === (int) ( $prices->raw_prices['price'] ?? 1 ) ) {
			self::write( $prices, 0, 0 );
		}
	}

	private static function write( object $prices, float $price, float $regular ): void {
		$amounts = array(
			'price'         => $price,
			'regular_price' => $regular,
			'sale_price'    => $price,
		);

		foreach ( $amounts as $name => $amount ) {
			$prices->$name               = self::minor( $amount, (int) $prices->currency_minor_unit );
			$prices->raw_prices[ $name ] = self::minor( $amount, (int) $prices->raw_prices['precision'] );
		}
	}

	private static function minor( float $amount, int $decimals ): string {
		return number_format( $amount * 10 ** $decimals, 0, '', '' );
	}
}
