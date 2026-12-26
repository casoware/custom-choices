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
 *
 * Staff can change an order while its payment page is open. The form says which total it shows, and with another one it
 * comes back once, so that the next submit agrees to what it shows then. The Store API has nothing for a client to say so.
 */
final class OrderPayment {
	/** Field of the form: currency and minor units, such as "USD 14532". */
	private const FIELD = 'cwchoice_total';

	private const ROUTE = '#^/wc/store(?:/v1)?/checkout/([0-9]+)$#i';

	/** The order that a request to the Store API pays for; 0 without one. */
	private int $paid = 0;

	/** The order on the payment page. */
	private ?WC_Order $shown = null;

	/**
	 * @param Closure(WC_Order_Item): bool $is_plain Whether an item belongs to no group and staff do not know it as one without its parts.
	 */
	public function __construct( private readonly PurchaseGuard $guard, private readonly Closure $is_plain ) {}

	public function register(): void {
		add_action( 'woocommerce_before_pay_action', array( $this, 'check_classic' ) );
		add_action( 'before_woocommerce_pay_form', array( $this, 'note_shown' ) );
		add_action( 'woocommerce_pay_order_before_submit', array( $this, 'print_total' ) );

		// The Store API has one hook right before any payment, and a checkout has looked at its cart by then.
		add_filter( 'rest_request_before_callbacks', array( $this, 'note' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'check_store_api' ), 0 );
	}

	/** WooCommerce does not go on with an error among the notices. */
	public function check_classic( mixed $order ): void {
		$message = $order instanceof WC_Order ? ( $this->refuse( $order )?->getMessage() ?? self::other_total( $order ) ) : null;

		if ( null !== $message ) {
			wc_add_notice( esc_html( $message ), 'error' );
		}
	}

	public function note_shown( mixed $order ): void {
		$this->shown = $order instanceof WC_Order ? $order : null;
	}

	/** Not for an order of ordinary products alone. */
	public function print_total(): void {
		$items = array_filter( $this->shown?->get_items() ?? array(), fn( WC_Order_Item $item ): bool => ! ( $this->is_plain )( $item ) );

		if ( null !== $this->shown && array() !== $items ) {
			printf( '<input type="hidden" name="%1$s" value="%2$s" />', esc_attr( self::FIELD ), esc_attr( self::total( $this->shown ) ) );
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

	/**
	 * What to say when the form showed another total than the order has. The field comes from the shopper: it can stop the
	 * payment and changes nothing else. A theme can have a form without it.
	 */
	private static function other_total( WC_Order $order ): ?string {
		if ( ! isset( $_POST[ self::FIELD ] ) || self::total( $order ) === $_POST[ self::FIELD ] ) { // phpcs:ignore WordPress.Security -- WooCommerce has checked the nonce, and this is a comparison.
			return null;
		}

		$total = html_entity_decode( wp_strip_all_tags( wc_price( (float) $order->get_total( 'edit' ), array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' );

		/* translators: %s: total of the order. */
		return sprintf( __( 'The shop has changed this order since you opened the page: it costs %s now. You have not been charged. Please check the order below and pay again if you agree.', 'casoware-custom-choices' ), $total );
	}

	private static function total( WC_Order $order ): string {
		return $order->get_currency() . ' ' . (int) round( (float) $order->get_total( 'edit' ) * 10 ** wc_get_price_decimals() );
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
