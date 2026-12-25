<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Casoware\CustomChoices\Cart\Group;
use Closure;
use WC_Order;
use WC_Order_Factory;
use WC_Order_Item;
use WC_Order_Item_Product;
use WeakMap;

/**
 * Tells staff when an order that somebody writes from elsewhere has a product without the parts that it needs, or a
 * configured product whose lines do not fit together any more. Such an order is never refused: a marketplace or an
 * import would lose it.
 *
 * It looks at an order when it is saved, and only at lines that came or changed since. A checkout is judged before it
 * gets here. The order screen of WooCommerce refuses such changes, see Admin\OrderLines.
 */
final class Completeness {
	/** Metadata of an item whose parts nobody has chosen: `yes`. */
	public const LACKS_PARTS = '_cwchoice_lacks_parts';

	/** Metadata of the order: the units that were noted, by group, so that nobody reads the same note twice. */
	private const NOTED = '_cwchoice_noted_units';

	/** @var array<int, array<int, true>> Lines that came, by order. */
	private array $added = array();

	/** @var array<int, true> Orders with a changed or deleted line of a group. */
	private array $changed = array();

	/** @var WeakMap<WC_Order_Item, true> Lines that a checkout made. */
	private WeakMap $from_cart;

	/**
	 * @param Closure(list<array{int, int|null}>): array<int, bool> $lack_parts Whether products lack a part when they are sold as they are.
	 */
	public function __construct( private readonly SnapshotRepository $snapshots, private readonly Closure $lack_parts ) {
		$this->from_cart = new WeakMap();
	}

	public function register(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'leave_out' ) );
		add_action( 'woocommerce_new_order_item', array( $this, 'note_added' ), 10, 3 );
		add_action( 'woocommerce_before_order_item_object_save', array( $this, 'note_changed' ) );
		add_action( 'woocommerce_before_delete_order_item', array( $this, 'note_deleted' ) );
		add_action( 'woocommerce_after_order_object_save', array( $this, 'check' ) );
		add_filter( 'woocommerce_hidden_order_itemmeta', static fn( mixed $keys ): array => array( ...(array) $keys, self::LACKS_PARTS ) );
	}

	public static function lacks_parts( WC_Order_Item $item ): bool {
		return 'yes' === $item->get_meta( self::LACKS_PARTS );
	}

	/** For staff, beside the item and on paper. */
	public static function text(): string {
		return __( 'Its parts are missing: nobody has made the choices of this product.', 'casoware-custom-choices' );
	}

	public function leave_out( WC_Order_Item $item ): void {
		$this->from_cart[ $item ] = true;
	}

	public function note_added( mixed $item_id, mixed $item, mixed $order_id ): void {
		if ( $item instanceof WC_Order_Item_Product && null === ItemMeta::of( $item ) && ! isset( $this->from_cart[ $item ] ) ) {
			$this->added[ (int) $order_id ][ (int) $item_id ] = true;
		}
	}

	public function note_changed( mixed $item ): void {
		if ( ! $item instanceof WC_Order_Item_Product || 0 === $item->get_id() ) {
			return;
		}

		$changes = $item->get_changes();

		if ( null !== ItemMeta::of( $item ) ) {
			if ( isset( $changes['quantity'] ) ) {
				$this->changed[ $item->get_order_id() ] = true;
			}
		} elseif ( isset( $changes['product_id'] ) || isset( $changes['variation_id'] ) ) {
			// Another product in the same line.
			$item->delete_meta_data( self::LACKS_PARTS );
			$this->added[ $item->get_order_id() ][ $item->get_id() ] = true;
		}
	}

	public function note_deleted( mixed $item_id ): void {
		// The order screen says itself what was deleted, and the build sheet what is missing.
		if ( ! doing_action( 'wp_ajax_woocommerce_remove_order_item' ) && is_array( wc_get_order_item_meta( (int) $item_id, ItemMeta::KEY ) ) ) {
			$this->changed[ (int) wc_get_order_id_by_order_item_id( (int) $item_id ) ] = true;
		}
	}

	/** After an order was stored with its items. */
	public function check( mixed $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$id         = $order->get_id();
		$added      = $this->added[ $id ] ?? array();
		$is_changed = isset( $this->changed[ $id ] );
		unset( $this->added[ $id ], $this->changed[ $id ] );

		if ( array() !== $added ) {
			// Another copy of the order can have added it.
			$items = $order->get_items();
			$this->mark( $order, array_map( static fn( int $item_id ): mixed => $items[ $item_id ] ?? WC_Order_Factory::get_order_item( $item_id ), array_keys( $added ) ) );
		}

		if ( $is_changed ) {
			$this->compare( $order );
		}
	}

	/**
	 * @param list<mixed> $items New ones.
	 */
	private function mark( WC_Order $order, array $items ): void {
		$items   = array_values( array_filter( $items, static fn( mixed $item ): bool => $item instanceof WC_Order_Item_Product && $item->get_product_id() > 0 ) );
		$answers = array() === $items ? array() : ( $this->lack_parts )( array_map( static fn( WC_Order_Item_Product $item ): array => array( $item->get_product_id(), 0 === $item->get_variation_id() ? null : $item->get_variation_id() ), $items ) );

		foreach ( array_keys( array_filter( $answers ) ) as $index ) {
			$items[ $index ]->update_meta_data( self::LACKS_PARTS, 'yes' );
			$items[ $index ]->save_meta_data();
			/* translators: %s: name of a product. */
			$order->add_order_note( sprintf( __( '"%s" was added to this order without its parts: nobody has made the choices of this product. Ask the customer for them before anybody packs it. The pick list says the same.', 'casoware-custom-choices' ), $items[ $index ]->get_name() ) );
		}
	}

	/** Every group whose units do not fit each other gets a note, once for the same units. */
	private function compare( WC_Order $order ): void {
		$noted = $order->get_meta( self::NOTED );
		$noted = is_array( $noted ) ? $noted : array();
		$now   = array();

		foreach ( array_filter( $this->snapshots->all( $order ) ) as $group => $snapshot ) {
			$lines = array_filter( $snapshot->lines(), static fn( array $line ): bool => ! $line['independent'] );
			$items = $this->snapshots->items( $order )[ $group ] ?? array();
			$units = array_map( static fn( string $path ): float => isset( $items[ $path ] ) ? (float) $items[ $path ]->get_quantity() : 0.0, array_combine( array_keys( $lines ), array_keys( $lines ) ) );

			if ( self::fit( $lines, $units ) ) {
				continue;
			}

			$now[ $group ] = $units;

			// phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- A whole number comes back from the database as another type.
			if ( ( $noted[ $group ] ?? null ) == $units ) {
				continue;
			}

			/* translators: 1: name of a product, 2: number of units. */
			$text = array_map( static fn( array $line, float $count ): string => sprintf( __( '%1$s × %2$s', 'casoware-custom-choices' ), $line['name'], wc_format_localized_decimal( (string) $count ) ), $lines, $units );
			/* translators: 1: name of the main product, 2: list of products with their numbers of units. */
			$order->add_order_note( sprintf( __( 'The lines of the configured product "%1$s" were changed and do not fit together any more. Now in the order: %2$s. Check what the customer gets; the build sheet has what was bought.', 'casoware-custom-choices' ), $lines[ Group::HOST ]['name'] ?? '', implode( ', ', $text ) ) );
		}

		// phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- As above.
		if ( $now != $noted ) {
			$order->update_meta_data( self::NOTED, $now );
			$order->save_meta_data();
		}
	}

	/**
	 * Whether the lines are what was bought, for any number of main products, none included.
	 *
	 * @param array<string, array<string, mixed>> $lines As they were bought, by path.
	 * @param array<string, float>                $units In the order now, by the same path.
	 */
	private static function fit( array $lines, array $units ): bool {
		$bought = (float) ( $lines[ Group::HOST ]['units'] ?? 0 );
		$hosts  = $units[ Group::HOST ] ?? 0.0;

		foreach ( $lines as $path => $line ) {
			$expected = match ( true ) {
				0.0 === $hosts           => 0.0,
				Group::HOST === $path    => $hosts,
				$line['perHost'] ?? true => $line['units'] * $hosts / max( 1.0, $bought ),
				default                  => (float) $line['units'],
			};

			if ( abs( $expected - $units[ $path ] ) > 0.0001 ) {
				return false;
			}
		}

		return true;
	}
}
