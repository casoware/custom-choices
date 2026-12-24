<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Cart\GroupCart;
use Casoware\CustomChoices\Cart\GroupState;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Engine\Plan;
use WC_Order;
use WC_Order_Item_Product;

/**
 * Writes the groups of the cart into the order, in the classic checkout and in the Store API.
 *
 * Both create an order again from the cart: a draft after a change, and an unpaid order when the customer tries
 * again. The items are new ones then, so the snapshots are written again each time and those of groups that are no
 * longer in the order go.
 *
 * The plan is the one that the checkout just confirmed and that the rows of the cart were charged with. When items
 * and plan do not say the same, there is no order: a receipt that names other goods or amounts than were paid is
 * worse than a checkout that has to be repeated.
 */
final readonly class Recorder {
	public function __construct(
		private GroupCart $cart,
		private SnapshotRepository $snapshots,
	) {}

	public function register(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'mark' ), 10, 3 );

		// After other extensions have changed the order.
		add_action( 'woocommerce_checkout_create_order', array( $this, 'record' ), PHP_INT_MAX );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'record' ), PHP_INT_MAX );
	}

	/**
	 * @param array<string, mixed> $row Of the cart.
	 *
	 * @throws RouteException When the row claims to belong to a group and does not, so that it is not sold as an
	 *                        ordinary item. The checks before the order say more; an extension can skip them.
	 */
	public function mark( WC_Order_Item_Product $item, string $cart_key, array $row ): void {
		if ( ! array_key_exists( 'cwchoice', $row ) ) {
			return;
		}

		foreach ( $this->cart->groups() as $group ) {
			$path = $group->paths[ $cart_key ] ?? null;

			if ( null !== $path ) {
				( new ItemMeta( $group->id, $path, $group->role( $path ), $group->version ) )->write( $item );
				return;
			}
		}

		self::refuse( 'unknown' );
	}

	/**
	 * @throws RouteException When the order is not what the customer agreed to. Both checkouts show the message.
	 */
	public function record( WC_Order $order ): void {
		$items     = $this->snapshots->items( $order );
		$groups    = array() === $items ? array() : $this->cart->groups();
		$snapshots = array();

		foreach ( $items as $group_id => $own ) {
			$group = $groups[ $group_id ] ?? null;

			if ( null !== $group?->assessment?->reason ) {
				throw $group->assessment->reason->denial();
			}

			$plan   = $group?->assessment?->offer?->plan;
			$totals = null === $group || null === $plan || GroupState::Ok !== $group->state() ? null : self::totals( $group, $plan, $own );

			if ( null === $group || null === $plan || null === $totals ) {
				self::refuse( $group_id );
			}

			$snapshots[] = Snapshot::of( $group, $plan, $totals, determine_locale() );
		}

		$this->snapshots->replace( $order, $snapshots );
	}

	/**
	 * @throws RouteException Always.
	 */
	private static function refuse( string $group_id ): never {
		wc_get_logger()->error( "The items of the group $group_id in a new order are not those of its plan. Another extension changes the cart or the order.", array( 'source' => 'casoware-custom-choices' ) );

		throw new RouteException( 'cwchoice_cart_conflict', esc_html__( 'Your cart changed while the order was created. Please check your cart and try again.', 'casoware-custom-choices' ), 409 );
	}

	/**
	 * What WooCommerce charged for each line of the plan.
	 *
	 * @param array<string, WC_Order_Item_Product> $items By path.
	 * @return array<string, array<string, mixed>>|null By path. Null when an item is not what the plan says.
	 */
	private static function totals( Group $group, Plan $plan, array $items ): ?array {
		$totals   = array();
		$decimals = $plan->prices->decimals;

		foreach ( $plan->lines as $line ) {
			if ( $line->independent ) {
				continue;
			}

			$item = $items[ $line->path ] ?? null;

			if ( null === $item || $item->get_product_id() !== $line->product->product_id || $item->get_variation_id() !== (int) $line->product->variation_id
				|| (float) $item->get_quantity() !== (float) $line->units || ( $group->amounts[ $line->path ] ?? null ) !== $line->amount ) {
				return null;
			}

			$charged = self::charged( $item, $decimals );

			// With prices that include tax, the amount without it depends on where the customer lives.
			if ( null === $charged || ( ! $plan->prices->tax_included && $charged['subtotal'] !== $line->amount ) ) {
				return null;
			}

			$totals[ $line->path ] = $charged;
		}

		return count( $totals ) === count( $items ) ? $totals : null;
	}

	/**
	 * Minor units, each rounded on its own. WooCommerce keeps more decimals in the item.
	 *
	 * @return array<string, mixed>|null Null when an amount is not a number.
	 */
	private static function charged( WC_Order_Item_Product $item, int $decimals ): ?array {
		$minor = static fn( string $amount ): ?int => '' === $amount ? 0 : Money::parse( $amount, $decimals );
		$taxes = $item->get_taxes( 'edit' );
		$rates = array();
		$sums  = array(
			'subtotal'    => $minor( (string) $item->get_subtotal( 'edit' ) ),
			'subtotalTax' => $minor( (string) $item->get_subtotal_tax( 'edit' ) ),
			'total'       => $minor( (string) $item->get_total( 'edit' ) ),
			'totalTax'    => $minor( (string) $item->get_total_tax( 'edit' ) ),
		);

		foreach ( $taxes['total'] ?? array() as $rate => $amount ) {
			$rates[ $rate ] = array(
				'subtotal' => $minor( (string) ( $taxes['subtotal'][ $rate ] ?? '' ) ),
				'total'    => $minor( (string) $amount ),
			);
		}

		if ( in_array( null, array( ...array_values( $sums ), ...array_merge( ...array_map( array_values( ... ), array_values( $rates ) ) ) ), true ) ) {
			return null;
		}

		return $sums + array(
			'discount' => $sums['subtotal'] - $sums['total'],
			'taxes'    => (object) $rates,
		);
	}
}
