<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\Utilities\NumberUtil;
use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Cart\GroupCart;
use Casoware\CustomChoices\Cart\GroupState;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Engine\MoneyShares;
use Casoware\CustomChoices\Engine\Plan;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;

/**
 * Writes the groups of the cart into the order, in the classic checkout and in the Store API.
 *
 * Both create an order again from the cart: a draft after a change, and an unpaid order when the customer tries
 * again. The items are new ones then, so the snapshots are written again each time and those of groups that are no
 * longer in the order go.
 *
 * The plan is the one that the checkout just confirmed and that the rows of the cart were charged with. When items
 * and plan do not say the same, there is no order: a receipt that names other goods or amounts than were paid is
 * worse than a checkout that has to be repeated. The cart makes sure that a row has the amount of the plan, less the
 * tax that WooCommerce takes out of it; here an item has to have the amounts of its row, after coupons too.
 */
final readonly class Recorder {
	/** What an item takes over from its row: property of the item => key of the row. */
	private const AMOUNTS = array(
		'subtotal' => 'line_subtotal',
		'total'    => 'line_total',
	);

	private const TAXES = array(
		'subtotal_tax' => 'line_subtotal_tax',
		'total_tax'    => 'line_tax',
		'taxes'        => 'line_tax_data',
	);

	public function __construct(
		private GroupCart $cart,
		private SnapshotRepository $snapshots,
	) {}

	public function register(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'mark' ), 10, 3 );

		// After other extensions have changed the order.
		add_action( 'woocommerce_checkout_create_order', array( $this, 'record_classic' ), PHP_INT_MAX );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'record_store_api' ), PHP_INT_MAX );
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
	 * @throws RouteException See record().
	 */
	public function record_classic( WC_Order $order ): void {
		$this->record( $order, self::AMOUNTS + self::TAXES );
	}

	/**
	 * The Store API calculates the taxes of the items again, from their totals and the address of the order. The rows
	 * of the cart can differ from that by a rounding step.
	 *
	 * @throws RouteException See record().
	 */
	public function record_store_api( WC_Order $order ): void {
		$this->record( $order, self::AMOUNTS );
	}

	/**
	 * @param array<string, string> $copied What the items still have from the rows of the cart, see AMOUNTS.
	 *
	 * @throws RouteException When the order is not what the customer agreed to. Both checkouts show the message.
	 */
	private function record( WC_Order $order, array $copied ): void {
		$items     = $this->snapshots->items( $order );
		$paid      = array() === $items ? array() : self::paid( $order );
		$groups    = array() === $items ? array() : $this->cart->groups();
		$snapshots = array();

		foreach ( $items as $group_id => $own ) {
			$group = $groups[ $group_id ] ?? null;

			if ( null !== $group?->assessment?->reason ) {
				throw $group->assessment->reason->denial();
			}

			$plan   = $group?->assessment?->offer?->plan;
			$totals = null === $group || null === $plan || GroupState::Ok !== $group->state() ? null : self::totals( $group, $plan, $own, $copied, $paid );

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
	 * @param array<string, WC_Order_Item_Product> $items  By path.
	 * @param array<string, string>                $copied See AMOUNTS.
	 * @param array<int, array<string, mixed>>     $paid   See paid().
	 * @return array<string, array<string, mixed>>|null By path. Null when an item is not what the plan says.
	 */
	private static function totals( Group $group, Plan $plan, array $items, array $copied, array $paid ): ?array {
		$totals   = array();
		$decimals = $plan->prices->decimals;
		$keys     = array_flip( $group->paths );

		foreach ( $plan->lines as $line ) {
			if ( $line->independent ) {
				continue;
			}

			$item = $items[ $line->path ] ?? null;
			$row  = WC()->cart->cart_contents[ $keys[ $line->path ] ?? '' ] ?? null;

			if ( null === $item || null === $row || ! self::has_amounts_of( $item, $row, $copied ) || $item->get_product_id() !== $line->product->product_id || $item->get_variation_id() !== (int) $line->product->variation_id
				|| (float) $item->get_quantity() !== (float) $line->units || ( $group->amounts[ $line->path ] ?? null ) !== $line->amount ) {
				return null;
			}

			$charged = self::charged( $item, $decimals );

			if ( null === $charged ) {
				return null;
			}

			$totals[ $line->path ] = $charged + array( 'paid' => $paid[ spl_object_id( $item ) ] ?? null );
		}

		return count( $totals ) === count( $items ) ? $totals : null;
	}

	/**
	 * Whether the amounts of an item are those that WooCommerce calculated for its row. WooCommerce rounds them once, to
	 * wc_get_rounding_precision() decimals, when it puts them into an item; so does this, and there is no other tolerance.
	 *
	 * @param array<string, mixed>  $row    Of the cart.
	 * @param array<string, string> $copied See AMOUNTS.
	 */
	private static function has_amounts_of( WC_Order_Item_Product $item, array $row, array $copied ): bool {
		$fresh = new WC_Order_Item_Product();
		$fresh->set_props( array_map( static fn( string $key ): mixed => $row[ $key ] ?? '', self::AMOUNTS + self::TAXES ) );

		foreach ( array_keys( $copied ) as $name ) {
			$amounts = array_map( static fn( WC_Order_Item_Product $of ): array => map_deep( (array) $of->{"get_$name"}( 'edit' ), 'floatval' ), array( $item, $fresh ) );

			if ( $amounts[0] !== $amounts[1] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * What each item has in the total of the order, in minor units that add up to it.
	 *
	 * WooCommerce rounds the amount and every tax of an item, or only their sum over the whole order. In the second case
	 * the units that rounding leaves over go to the items with the largest remainders.
	 *
	 * @return array<int, array{net: int, taxes: object, gross: int}> By object ID of the item. Empty when an amount is not
	 *                                                                a number, which charged() finds, too.
	 */
	private static function paid( WC_Order $order ): array {
		$decimals = wc_get_price_decimals();
		$is_late  = 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' );
		$lines    = array();

		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product && ! $item instanceof WC_Order_Item_Fee && ! $item instanceof WC_Order_Item_Shipping ) {
				continue;
			}

			$net   = (float) $item->get_total( 'edit' );
			$parts = array( 'net' => $is_late ? $net : NumberUtil::round( $net, $decimals ) );

			foreach ( $item->get_taxes( 'edit' )['total'] ?? array() as $rate => $tax ) {
				$parts[ "tax $rate" ] = $is_late ? (float) $tax : wc_round_tax_total( (float) $tax );
			}

			$lines[ spl_object_id( $item ) ] = array_map( static fn( float $amount ): string => number_format( $amount, $decimals + 4, '.', '' ), $parts );
		}

		$paid = array();

		// A number for each item, so that the same order gives the same result.
		foreach ( MoneyShares::of( array_values( $lines ), $decimals ) ?? array() as $index => $parts ) {
			$taxes = array();

			foreach ( array_diff_key( $parts, array( 'net' => true ) ) as $name => $tax ) {
				$taxes[ substr( $name, strlen( 'tax ' ) ) ] = $tax;
			}

			$paid[ array_keys( $lines )[ $index ] ] = array(
				'net'   => $parts['net'],
				'taxes' => (object) $taxes,
				'gross' => array_sum( $parts ),
			);
		}

		return $paid;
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
