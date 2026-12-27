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
use WC_Order_Item;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WeakMap;

/**
 * Writes the groups of the cart into the order, in the classic checkout and in the Store API.
 *
 * Both create an order again from the cart: a draft after a change, and an unpaid order when the customer tries
 * again. The items are new ones then, so the snapshots are written again each time and those of groups that are no
 * longer in the order go.
 *
 * With an unchanged cart, the Store API keeps the items of an unpaid order. When staff changed them since, the customer
 * pays what staff left, as for ordinary products, and the record stays what was bought. See earlier(). The checkout shows
 * the cart all the while, so another total than that stops it, and the customer agrees on the payment page. See
 * check_total().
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

	/** Properties of an item that WooCommerce does not touch when it goes on with an order. */
	private const KEPT = array( 'product_id', 'variation_id', 'quantity', 'subtotal', 'total' );

	/** @var WeakMap<WC_Order_Item_Product, true> Items that this request made or changed. */
	private WeakMap $changed;

	/** @var WeakMap<WC_Order, bool> Orders that the Store API makes from the cart in this request, and whether they are new. */
	private WeakMap $orders;

	public function __construct(
		private GroupCart $cart,
		private SnapshotRepository $snapshots,
	) {
		$this->changed = new WeakMap();
		$this->orders  = new WeakMap();
	}

	public function register(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'mark' ), 10, 3 );
		add_action( 'woocommerce_before_order_item_object_save', array( $this, 'note_changed' ) );

		// After other extensions have changed the order.
		add_action( 'woocommerce_checkout_create_order', array( $this, 'record_classic' ), PHP_INT_MAX );
		add_action( 'woocommerce_store_api_checkout_order_created', array( $this, 'note_new' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'record_store_api' ), PHP_INT_MAX );

		// Nothing comes between this and the payment that could change the total.
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'check_total' ), PHP_INT_MAX );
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
				LineAnswers::write( $item, $group->answers( $path ) );
				return;
			}
		}

		self::refuse( 'unknown' );
	}

	/** An item forgets its changes when it is saved, and WooCommerce saves the order before it can be recorded. */
	public function note_changed( mixed $item ): void {
		if ( $item instanceof WC_Order_Item_Product && self::has_changes( $item ) ) {
			$this->changed[ $item ] = true;
		}
	}

	public function note_new( WC_Order $order ): void {
		$this->orders[ $order ] = true;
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
		$this->orders[ $order ] ??= false;
		$this->record( $order, self::AMOUNTS );
	}

	/**
	 * Stops the payment of an earlier order when its total is not the one that the customer was last shown. The checkout
	 * shows the cart. So the total has to be the one of the last attempt with a cart of this total; the two can differ by a
	 * rounding step, because WooCommerce calculates the taxes of the order anew. Without such an attempt, or when the cart
	 * costs something else now, the order has to be what the cart makes.
	 *
	 * Nothing is stored about a stop, so the next attempt is stopped as well. The customer agrees on the payment page. That
	 * one does not take an order that costs nothing, and nobody has to agree to pay nothing.
	 *
	 * @throws RouteException With the address of the payment page.
	 */
	public function check_total( WC_Order $order ): void {
		// Not set when the request pays for an order that it names. Such a client has not shown the cart.
		if ( ! isset( $this->orders[ $order ] ) || ( array() === $this->snapshots->items( $order ) && array() === $this->cart->groups() ) ) {
			return;
		}

		$total = self::minor( $order->get_total( 'edit' ) );
		$cart  = self::minor( WC()->cart->get_total( 'edit' ) );
		$shown = $this->snapshots->last_total( $order, $cart ) ?? $cart;

		if ( ! $this->orders[ $order ] && 0 !== $total && $total !== $shown ) {
			$changes  = self::changes( $order );
			$rounding = count( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) ) * max( 1, count( $order->get_taxes() ) );

			if ( array( array(), array(), array() ) !== $changes || abs( $total - $cart ) > $rounding ) {
				self::stop( $order, $shown, $total, $changes );
			}
		}

		$this->snapshots->record_total( $order, $total, $cart );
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

			$plan     = GroupState::Ok === $group?->state() ? $group->assessment?->offer?->plan : null;
			$totals   = null === $group || null === $plan ? null : self::totals( $group, $plan, $own, $copied, $paid );
			$snapshot = match ( true ) {
				null === $group || null === $plan => null,
				null === $totals                  => $this->earlier( $order, $group, $plan, $own ),
				default                           => Snapshot::of( $group, $plan, $totals, determine_locale() ),
			};

			if ( null === $snapshot ) {
				$this->let_go( $order );
				self::refuse( $group_id );
			}

			$snapshots[] = $snapshot;
		}

		$this->snapshots->replace( $order, $snapshots );
	}

	/**
	 * The record of an earlier attempt to pay, when somebody changed the items of the order after it.
	 *
	 * It takes all of this, and nothing that the request says: the items are the ones that were recorded, this request
	 * did not touch them, and the cart is still what the record was made from, with the amounts of its rows. They fitted
	 * the plan and the rows then, so whatever is different now was changed in the order. A shopper cannot do that.
	 *
	 * @param array<string, WC_Order_Item_Product> $items By path.
	 */
	private function earlier( WC_Order $order, Group $group, Plan $plan, array $items ): ?Snapshot {
		$snapshot = $this->snapshots->read( $order, $group->id );

		if ( null === $snapshot || ! $snapshot->is_of( $group, $plan ) || ! $this->snapshots->is_recorded( $order, $items ) ) {
			return null;
		}

		foreach ( $items as $item ) {
			if ( isset( $this->changed[ $item ] ) || self::has_changes( $item ) ) {
				return null;
			}
		}

		$lines = $snapshot->lines();

		foreach ( $group->paths as $key => $path ) {
			$charged = self::charged( self::item_of( WC()->cart->cart_contents[ $key ] ?? array() ), $plan->prices->decimals );

			foreach ( array_keys( self::AMOUNTS ) as $name ) {
				if ( null === $charged || ( $lines[ $path ]['item'][ $name ] ?? null ) !== $charged[ $name ] ) {
					return null;
				}
			}
		}

		return $snapshot;
	}

	private static function has_changes( WC_Order_Item_Product $item ): bool {
		return array() !== array_intersect_key( $item->get_changes(), array_flip( self::KEPT ) );
	}

	/**
	 * The next attempt makes an order of its own from the cart, as after a change of the cart. With this order it would be
	 * refused again and again, and it stays so: nobody knows any more who changed its items.
	 */
	private function let_go( WC_Order $order ): void {
		if ( 0 === $order->get_id() ) {
			return;
		}

		$this->snapshots->disown( $order );

		if ( absint( WC()->session->get( 'store_api_draft_order' ) ) === $order->get_id() ) {
			WC()->session->set( 'store_api_draft_order', 0 );
		}
	}

	/**
	 * @throws RouteException Always.
	 */
	private static function refuse( string $group_id ): never {
		wc_get_logger()->error( "The items of the group $group_id in a new order are not those of its plan. Another extension changes the cart or the order.", array( 'source' => 'casoware-custom-choices' ) );

		throw new RouteException( 'cwchoice_cart_conflict', esc_html__( 'Your cart changed while the order was created. Please check your cart and try again.', 'casoware-custom-choices' ), 409 );
	}

	/**
	 * What is different in an order from what the cart makes.
	 *
	 * @return array{list<string>, list<string>, list<string>} Names of what has another amount, of what is missing, and of
	 *                                                         what came.
	 */
	private static function changes( WC_Order $order ): array {
		$types = array( 'line_item', 'fee', 'shipping' );
		$fresh = new WC_Order();

		// It is never stored.
		WC()->checkout()->create_order_line_items( $fresh, WC()->cart );
		WC()->checkout()->create_order_fee_lines( $fresh, WC()->cart );
		WC()->checkout()->create_order_shipping_lines( $fresh, WC()->session->get( 'chosen_shipping_methods' ), WC()->shipping()->get_packages() );

		$missing = $fresh->get_items( $types );
		$added   = $order->get_items( $types );
		$changed = array();

		// First what is as it should be, so that of two equal products only the changed one is named.
		foreach ( array( true, false ) as $is_same ) {
			foreach ( $added as $id => $item ) {
				foreach ( $missing as $key => $other ) {
					if ( self::is_like( $item, $other, $is_same ) ) {
						$changed = $is_same ? $changed : array( ...$changed, $item );
						unset( $missing[ $key ], $added[ $id ] );
						break;
					}
				}
			}
		}

		return array_map( static fn( array $items ): array => array_values( array_unique( array_map( static fn( WC_Order_Item $item ): string => $item->get_name(), $items ) ) ), array( $changed, $missing, $added ) );
	}

	/** Whether two items are the same thing and, if asked, cost the same. */
	private static function is_like( WC_Order_Item $a, WC_Order_Item $b, bool $with_amounts ): bool {
		$what = static fn( WC_Order_Item $item ): array => $item instanceof WC_Order_Item_Product
			? array( $item->get_product_id( 'edit' ), $item->get_variation_id( 'edit' ) )
			: array( $item->get_type(), $item->get_name( 'edit' ) );
		$cost = static fn( WC_Order_Item $item ): array => $item instanceof WC_Order_Item_Product || $item instanceof WC_Order_Item_Fee || $item instanceof WC_Order_Item_Shipping
			? array( (float) $item->get_quantity(), NumberUtil::round( (float) $item->get_total( 'edit' ), wc_get_rounding_precision() ), $item->get_tax_class( 'edit' ), $item->get_tax_status() )
			: array();

		return $what( $a ) === $what( $b ) && ( ! $with_amounts || $cost( $a ) === $cost( $b ) );
	}

	/**
	 * @param array{list<string>, list<string>, list<string>} $changes See changes().
	 *
	 * @throws RouteException Always. The link is the only HTML in the message.
	 */
	private static function stop( WC_Order $order, int $shown, int $total, array $changes ): never {
		$url   = $order->get_checkout_payment_url();
		$price = static fn( int $amount ): string => html_entity_decode( wp_strip_all_tags( wc_price( $amount / 10 ** wc_get_price_decimals(), array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' );
		$texts = array(
			/* translators: 1: total that was shown, 2: total now. */
			sprintf( __( 'Your order was changed: it costs %2$s now, not %1$s. You have not been charged.', 'casoware-custom-choices' ), $price( $shown ), $price( $total ) ),
		);

		foreach ( array(
			/* translators: %s: names of products, fees or shipping methods. */
			__( 'Changed: %s.', 'casoware-custom-choices' ),
			/* translators: %s: names of products, fees or shipping methods. */
			__( 'Removed: %s.', 'casoware-custom-choices' ),
			/* translators: %s: names of products, fees or shipping methods. */
			__( 'Added: %s.', 'casoware-custom-choices' ),
		) as $index => $text ) {
			if ( array() !== $changes[ $index ] ) {
				$texts[] = sprintf( $text, wp_strip_all_tags( implode( ', ', $changes[ $index ] ) ) );
			}
		}

		$link = ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'See the changed order and pay for it', 'casoware-custom-choices' ) . '</a>';
		$data = array(
			'id'         => $order->get_id(),
			'paymentUrl' => $url,
			'currency'   => $order->get_currency(),
			'shownTotal' => $shown,
			'total'      => $total,
		);

		throw new RouteException( 'cwchoice_total_changed', esc_html( implode( ' ', $texts ) ) . $link, 409, array( 'order' => $data ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The link is escaped, and the rest is data.
	}

	private static function minor( mixed $amount ): int {
		return (int) round( (float) $amount * 10 ** wc_get_price_decimals() );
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
		$fresh = self::item_of( $row );

		foreach ( array_keys( $copied ) as $name ) {
			$amounts = array_map( static fn( WC_Order_Item_Product $of ): array => map_deep( (array) $of->{"get_$name"}( 'edit' ), 'floatval' ), array( $item, $fresh ) );

			if ( $amounts[0] !== $amounts[1] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * An item with the amounts that WooCommerce would give it.
	 *
	 * @param array<string, mixed> $row Of the cart.
	 */
	private static function item_of( array $row ): WC_Order_Item_Product {
		$item = new WC_Order_Item_Product();
		$item->set_props( array_map( static fn( string $key ): mixed => $row[ $key ] ?? '', self::AMOUNTS + self::TAXES ) );

		return $item;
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
