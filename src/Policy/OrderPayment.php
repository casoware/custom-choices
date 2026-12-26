<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use Closure;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;
use WP_REST_Request;

/**
 * An unpaid order is paid without its cart, so nothing of the checkout is asked again. The shopper cannot pay for one
 * from a checkout when a line of it certainly lacks a choice for its number of units.
 *
 * An order that staff or other code wrote is never refused: see Order\Completeness.
 */
final class OrderPayment {
	private const ROUTE = '#^/wc/store(?:/v1)?/checkout/([0-9]+)$#i';

	/** The order that a request to the Store API pays for; 0 without one. */
	private int $paid = 0;

	/**
	 * @param Closure(WC_Order_Item): bool $is_plain Whether an item belongs to no group and staff do not know it as one without its parts.
	 */
	public function __construct( private readonly PurchaseGuard $guard, private readonly Closure $is_plain ) {}

	public function register(): void {
		add_action( 'woocommerce_before_pay_action', array( $this, 'check_classic' ) );

		// The Store API has one hook right before any payment, and a checkout has looked at its cart by then.
		add_filter( 'rest_request_before_callbacks', array( $this, 'note' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'check_store_api' ), 0 );
	}

	/** WooCommerce does not go on with an error among the notices. */
	public function check_classic( mixed $order ): void {
		$refusal = $order instanceof WC_Order ? $this->refuse( $order ) : null;

		if ( null !== $refusal ) {
			wc_add_notice( esc_html( $refusal->getMessage() ), 'error' );
		}
	}

	public function note( mixed $response, mixed $handler, WP_REST_Request $request ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		$this->paid = 'POST' === $request->get_method() && 1 === preg_match( self::ROUTE, $request->get_route(), $found ) ? (int) $found[1] : 0;

		return $response;
	}

	/**
	 * @throws Denial When the order cannot be paid for.
	 */
	public function check_store_api( mixed $order ): void {
		$refusal = $order instanceof WC_Order && $order->get_id() === $this->paid ? $this->refuse( $order ) : null;

		if ( null !== $refusal ) {
			throw $refusal;
		}
	}

	private function refuse( WC_Order $order ): ?Denial {
		$items = in_array( $order->get_created_via(), array( 'checkout', 'store-api' ), true )
			? array_filter( $order->get_items(), fn( WC_Order_Item $item ): bool => $item instanceof WC_Order_Item_Product && $item->get_product_id() > 0 && $item->get_quantity() > 0 && ( $this->is_plain )( $item ) )
			: array();
		$names = array();

		foreach ( $this->guard->incomplete( array_map( static fn( WC_Order_Item_Product $item ): array => array( $item->get_product_id(), $item->get_variation_id(), $item->get_quantity() ), $items ) ) as $id ) {
			$names[] = $items[ $id ]->get_name();
		}

		return array() === $names ? null : Denial::because(
			'required',
			/* translators: %s: names of products. */
			sprintf( __( 'This order cannot be paid for: these products need options that have not been chosen: %s. Please order them on their page, or contact the shop.', 'casoware-custom-choices' ), implode( ', ', $names ) ),
			409
		);
	}
}
