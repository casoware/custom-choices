<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\Policy\Denial;
use Casoware\CustomChoices\Quote\CartRows;
use Casoware\CustomChoices\Quote\Rejection;
use WC_Cart;

/**
 * What happens to a group when a shopper uses the controls that WooCommerce has for a row.
 *
 * Removing the host removes the group, its quantity is the quantity of the group, and a product that the shopper did
 * not have to choose can go alone. Every other change of a row is undone at once: the Store API answers with the
 * reason, the classic cart shows it.
 */
final class NativeEdits {
	/** @var array<string, array<string, mixed>> The cart before the removal that is going on. */
	private array $before = array();

	/** Whether WooCommerce is about to say that an item was removed, although it was put back. */
	private bool $is_kept = false;

	public function __construct(
		private readonly GroupCart $groups,
		private readonly GroupWriter $writer,
	) {}

	public function register(): void {
		add_filter( 'woocommerce_cart_item_is_purchasable', array( $this, 'keep_closed' ), PHP_INT_MAX, 3 );
		add_filter( 'woocommerce_update_cart_validation', array( $this, 'skip_vanished' ), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( $this, 'change_quantity' ), 10, 4 );
		add_action( 'woocommerce_remove_cart_item', array( $this, 'keep' ), 10, 2 );
		add_action( 'woocommerce_cart_item_removed', array( $this, 'remove' ), 10, 2 );
		add_action( 'woocommerce_cart_item_restored', array( $this, 'restore' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_removed_notice_type', array( $this, 'silence' ), PHP_INT_MAX );
	}

	/**
	 * When a cart is loaded, WooCommerce drops the rows of products that cannot be bought now, for good. Of a group,
	 * the rest would stay. The evaluation asks the same about every product and closes the checkout, until the product
	 * is back or the shopper removes the group.
	 *
	 * @param mixed $row Of the cart.
	 */
	public function keep_closed( mixed $is_purchasable, mixed $key, mixed $row ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		return is_array( $row ) && null !== CartRows::group_of( $row ) ? true : $is_purchasable;
	}

	/**
	 * The form of the classic cart goes through the rows that it started with. A change of one can have taken others
	 * away, and WooCommerce would make up a row without a product for them.
	 */
	public function skip_vanished( mixed $passed, string $key ): mixed {
		return isset( WC()->cart->cart_contents[ $key ] ) ? $passed : false;
	}

	/**
	 * @throws Denial In the Store API, when the group stays as it was.
	 */
	public function change_quantity( string $key, int|float $quantity, int|float $old_quantity, WC_Cart $cart ): void {
		$group = $this->group( $cart, $key );

		if ( null === $group || (float) $quantity === (float) $old_quantity ) {
			return;
		}

		$cart->cart_contents[ $key ]['quantity'] = $old_quantity;

		if ( $key !== $group->host_key || (float) (int) $quantity !== (float) $quantity ) {
			$this->refuse( $cart, Rejection::because( 'linked_item', $group->paths[ $key ] ) );
			return;
		}

		$outcome = $this->groups->quantity( wp_generate_uuid4(), $group->id, $group->version, (int) $quantity );

		if ( ! $outcome->is_done() ) {
			$this->refuse( $cart, $outcome->rejection );
		}
	}

	public function keep( string $key, WC_Cart $cart ): void {
		$this->is_kept = false;
		$this->before  = null === $this->group( $cart, $key ) ? array() : $cart->cart_contents;
	}

	/**
	 * @throws Denial In the Store API, when the row stays.
	 */
	public function remove( string $key, WC_Cart $cart ): void {
		$before = $this->before;
		$row    = $cart->removed_cart_contents[ $key ] ?? null;

		if ( array() === $before || $this->writer->is_writing() || null === $row ) {
			return;
		}

		$this->before = array();
		$group        = GroupGraph::read( $before )[ CartRows::group_of( $before[ $key ] ) ];

		// Without a host the shopper has no other way to get rid of what is left.
		if ( null === $group->host_key || $key === $group->host_key ) {
			$cart->set_cart_contents( $before );
			$this->writer->remove( $cart, $group );
			$this->groups->forget( $group );
			return;
		}

		$cart->set_cart_contents( $before );
		unset( $cart->removed_cart_contents[ $key ] );
		$outcome = $this->groups->drop( wp_generate_uuid4(), $group->id, $group->version, $group->paths[ $key ] );

		if ( $outcome->is_done() ) {
			// WooCommerce offers to undo the removal.
			$cart->removed_cart_contents[ $key ] = $row;
		} else {
			$this->refuse( $cart, $outcome->rejection );
			$this->is_kept = true;
		}
	}

	/**
	 * WooCommerce tells about every removal, with a link to undo it, and does not look whether the item is gone. It
	 * asks for the kind of this message right before it adds it, and leaves out a message without a text.
	 */
	public function silence( mixed $type ): mixed {
		if ( $this->is_kept && is_string( $type ) ) {
			$this->is_kept = false;
			$drop          = static function () use ( &$drop, $type ): string {
				remove_filter( "woocommerce_add_$type", $drop, PHP_INT_MAX );
				return '';
			};
			add_filter( "woocommerce_add_$type", $drop, PHP_INT_MAX );
		}

		return $type;
	}

	/**
	 * WooCommerce brought back one row. It goes again, and the whole state before the removal is evaluated.
	 *
	 * @throws Denial In the Store API, when it cannot come back.
	 */
	public function restore( string $key, WC_Cart $cart ): void {
		$group = $this->group( $cart, $key );

		if ( null === $group ) {
			return;
		}

		unset( $cart->cart_contents[ $key ] );
		$outcome = $this->groups->undo( wp_generate_uuid4(), $group->id );

		if ( ! $outcome->is_done() ) {
			$this->refuse( $cart, $outcome->rejection );
		}
	}

	/** The group of a row that somebody else is changing. */
	private function group( WC_Cart $cart, string $key ): ?Group {
		$id = $this->writer->is_writing() || ! isset( $cart->cart_contents[ $key ] ) ? null : CartRows::group_of( $cart->cart_contents[ $key ] );

		return null === $id ? null : GroupGraph::read( $cart->cart_contents )[ $id ];
	}

	/**
	 * @throws Denial In the Store API.
	 */
	private function refuse( WC_Cart $cart, Rejection $reason ): void {
		if ( 'store-api' === $cart->cart_context ) {
			throw $reason->denial();
		}

		wc_add_notice( esc_html( implode( ' ', $reason->messages() ) ), 'error' );
	}
}
