<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Casoware\CustomChoices\Cart\AnswerText;
use Casoware\CustomChoices\Cart\Group;
use stdClass;
use WC_Abstract_Order;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;
use WeakReference;

/**
 * The items of an order that are a choice of another one, for its customer: they have no row, and the other one has their
 * price. The order itself keeps all of its items, and staff see them, also in the emails that they get to pack from.
 */
final class ChoiceView {
	/** The item whose details are being written for a customer. */
	private ?WC_Order_Item $current = null;

	/** Whether the list of orders in the account is being written. */
	private bool $is_list = false;

	/**
	 * Alive as long as WooCommerce writes the items of an email to staff.
	 *
	 * @var WeakReference<stdClass>|null
	 */
	private ?WeakReference $staff_table = null;

	public function __construct(
		private readonly SnapshotRepository $snapshots,
		private readonly ShownItems $shown,
	) {}

	public function register(): void {
		add_filter( 'woocommerce_order_item_visible', array( $this, 'is_visible' ), 10, 2 );
		// The plain emails of WooCommerce would write the purchase note of the item before a second time.
		add_filter( 'woocommerce_email_order_items_args', array( $this, 'enter_email' ), PHP_INT_MAX );
		add_filter( 'woocommerce_email_order_items_table', array( $this, 'leave_email' ), PHP_INT_MIN );
		add_filter( 'woocommerce_order_formatted_line_subtotal', array( $this, 'subtotal' ), 10, 3 );

		// Only where a customer reads the details of an item. The same details go to staff through the REST API.
		add_action( 'woocommerce_order_item_meta_start', array( $this, 'enter' ), 10, 2 );
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( $this, 'details' ), 20, 2 );
		add_filter( 'woocommerce_display_item_meta', array( $this, 'leave' ) );

		add_action( 'woocommerce_before_account_orders', array( $this, 'enter_list' ), 10, 0 );
		add_action( 'woocommerce_after_account_orders', array( $this, 'leave_list' ), 10, 0 );
		add_filter( 'woocommerce_get_item_count', array( $this, 'count' ), 10, 3 );
		add_filter( 'woocommerce_get_item_count_refunded', array( $this, 'count_refunded' ), 10, 3 );
	}

	public function is_visible( mixed $is_visible, mixed $item ): mixed {
		return $item instanceof WC_Order_Item && ! $this->is_for_staff() && null !== $this->shown->shown_in( $item ) ? false : $is_visible;
	}

	/**
	 * Only here WooCommerce says who gets the email. One request can send several, and a template can throw, so the note
	 * lives in the arguments of the template and goes with them.
	 */
	public function enter_email( mixed $args ): mixed {
		$this->staff_table = null;

		if ( ! is_array( $args ) ) {
			return $args;
		}

		if ( ! empty( $args['sent_to_admin'] ) ) {
			$args['cwchoice_staff'] = new stdClass();
			$this->staff_table      = WeakReference::create( $args['cwchoice_staff'] );
		} elseif ( is_array( $args['items'] ?? null ) ) {
			$args['items'] = array_filter( $args['items'], fn( mixed $item ): bool => ! $item instanceof WC_Order_Item || null === $this->shown->shown_in( $item ) );
		}

		return $args;
	}

	public function leave_email( mixed $html ): mixed {
		$this->staff_table = null;

		return $html;
	}

	/** What an item costs together with its choices, written as WooCommerce writes the price of an item. */
	public function subtotal( mixed $html, mixed $item, mixed $order ): mixed {
		$choices = $item instanceof WC_Order_Item && $order instanceof WC_Order && ! $this->is_for_staff() ? $this->shown->choices( $item ) : array();

		if ( array() === $choices ) {
			return $html;
		}

		$write = static function ( bool $with_tax, WC_Order_Item ...$items ) use ( $order ): string {
			$amount = array_sum( array_map( static fn( WC_Order_Item $item ): float => (float) $order->get_line_subtotal( $item, $with_tax ), $items ) );

			return wc_price( $amount, array( 'currency' => $order->get_currency() ) + ( $with_tax ? array() : array( 'ex_tax_label' => $order->get_prices_include_tax() ) ) );
		};

		// Whoever asks can want another tax display than that of the shop. The text says which one it was.
		$with_tax = 'excl' !== get_option( 'woocommerce_tax_display_cart' );
		$with_tax = $html !== $write( $with_tax, $item ) && $html === $write( ! $with_tax, $item ) ? ! $with_tax : $with_tax;

		return $write( $with_tax, $item, ...array_values( $choices ) );
	}

	public function enter( mixed $item_id, mixed $item ): void {
		$this->current = $item instanceof WC_Order_Item && ! $this->is_for_staff() ? $item : null;
	}

	public function leave( mixed $html ): mixed {
		$this->current = null;

		return $html;
	}

	/**
	 * What else there is to say about the choices of an item: the attributes that were chosen, below the answer that they
	 * belong to, and that there is one with a private answer, because it is in the price.
	 *
	 * @param array<int|string, object> $entries By ID of the metadata, with those of OrderView.
	 * @return array<int|string, object>
	 */
	public function details( array $entries, WC_Order_Item $item ): array {
		$lines = $item === $this->current ? $this->snapshots->of_item( $item )?->lines() ?? array() : array();

		foreach ( array_intersect_key( $lines, $this->shown->choices( $item ) ) as $path => $line ) {
			$owner    = Group::owner_of( $path );
			$question = 'cwchoice-' . ( Group::HOST === $owner ? '' : "$owner/" ) . ( $line['node'] ?? '' );
			$texts    = $line['chosen'] ?? array();

			if ( ! isset( $entries[ $question ] ) ) {
				$entries[ $question ] = self::entry( $question, $line['label'], __( 'Yes', 'casoware-custom-choices' ) );
				continue;
			}

			$more = array();

			foreach ( $texts as $index => $text ) {
				$more[ "$question-$path-$index" ] = self::entry( "$question-$path-$index", $text['label'], $text['text'] );
			}

			$after   = 1 + (int) array_search( $question, array_map( strval( ... ), array_keys( $entries ) ), true );
			$entries = array_slice( $entries, 0, $after, true ) + $more + array_slice( $entries, $after, null, true );
		}

		return $entries;
	}

	public function enter_list(): void {
		$this->is_list = true;
	}

	public function leave_list(): void {
		$this->is_list = false;
	}

	/** Others count the items of an order to ship them or to charge for them. They get all of them. */
	public function count( mixed $count, mixed $type, mixed $order ): mixed {
		if ( ! $this->is_list || ! is_numeric( $count ) || ! $order instanceof WC_Order ) {
			return $count;
		}

		return $count - array_sum( array_map( static fn( WC_Order_Item_Product $item ): float => (float) $item->get_quantity(), $this->hidden( $order ) ) );
	}

	public function count_refunded( mixed $count, mixed $type, mixed $order ): mixed {
		if ( ! $this->is_list || ! is_numeric( $count ) || ! $order instanceof WC_Order ) {
			return $count;
		}

		return $count - array_sum( array_map( static fn( WC_Order_Item_Product $item ): float => abs( (float) $order->get_qty_refunded_for_item( $item->get_id() ) ), $this->hidden( $order ) ) );
	}

	private function is_for_staff(): bool {
		return null !== $this->staff_table?->get();
	}

	/**
	 * @return list<WC_Order_Item_Product>
	 */
	private function hidden( WC_Abstract_Order $order ): array {
		return array_values( array_filter( $order->get_items(), fn( WC_Order_Item $item ): bool => $item instanceof WC_Order_Item_Product && null !== $this->shown->shown_in( $item ) ) );
	}

	private static function entry( string $key, string $label, string $text ): object {
		return (object) array(
			'key'           => $key,
			'value'         => $text,
			'display_key'   => esc_html( $label ),
			'display_value' => nl2br( esc_html( AnswerText::literal( $text ) ) ),
		);
	}
}
