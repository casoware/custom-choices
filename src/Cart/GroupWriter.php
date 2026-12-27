<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\Policy\ChildAddContext;
use Casoware\CustomChoices\Quote\CartRows;
use Casoware\CustomChoices\Quote\Offer;
use Casoware\CustomChoices\Quote\Rejection;
use Closure;
use RuntimeException;
use Throwable;
use WC_Cart;

/**
 * Puts the rows of a group into the cart in memory, or takes them out: all of them, or none.
 *
 * Rows are added through WC_Cart::add_to_cart(), so that WooCommerce and other extensions see and can refuse them.
 */
final class GroupWriter {
	private int $depth = 0;

	public function __construct(
		private readonly ChildAddContext $context,
		private readonly RowPrices $prices,
	) {}

	/** Whether the hooks of the cart fire because of the plugin itself. */
	public function is_writing(): bool {
		return $this->depth > 0;
	}

	/**
	 * Carry out an edit and what has to happen with it. When anything fails, the cart is as it was before.
	 *
	 * @param Closure(): void $complete Runs when all rows are in place and calculated.
	 * @throws Throwable Whatever made it fail.
	 */
	public function carry_out( WC_Cart $cart, Edit $edit, string $group_id, string $request, Closure $complete ): void {
		$rows    = $cart->cart_contents;
		$removed = $cart->removed_cart_contents;
		$coupons = $cart->applied_coupons;
		$parts   = StoredCart::parts();
		$notices = wc_get_notices();

		++$this->depth;

		try {
			self::without_side_effects( $cart, fn() => $this->write( $cart, $edit, $group_id, $request ) );

			if ( null !== $edit->removed ) {
				WC()->session->set( StoredCart::REMOVED, array() === $edit->removed ? null : $edit->removed );
			}

			$cart->calculate_totals();

			if ( ! $this->prices->is_verified( $group_id ) ) {
				// RowPrices has logged which rows, and what they should be.
				throw Rejection::because( 'commit_failed' );
			}

			$complete();
		} catch ( Throwable $error ) {
			$refusals = array_diff( array_column( wc_get_notices( 'error' ), 'notice' ), array_column( $notices['error'] ?? array(), 'notice' ) );

			$cart->set_cart_contents( $rows );
			$cart->set_removed_cart_contents( $removed );
			$cart->set_applied_coupons( $coupons );
			StoredCart::adopt( $parts );
			wc_set_notices( $notices );
			$cart->calculate_totals();

			throw array() === $refusals ? $error : new RuntimeException( $error->getMessage() . ' ' . wp_strip_all_tags( implode( ' ', $refusals ) ), 0, $error );
		} finally {
			--$this->depth;
		}
	}

	/**
	 * Give the rows of a group the amounts of a newer plan with the same lines.
	 *
	 * @param array<string, int> $amounts Minor units by path.
	 * @param array<string, mixed> $facts For the host row.
	 */
	public function restate( WC_Cart $cart, Group $group, array $amounts, int $decimals, array $facts ): void {
		foreach ( $group->paths as $key => $path ) {
			$row                  = $cart->cart_contents[ $key ];
			$row[ CartRows::KEY ] = array(
				'amount'   => $amounts[ $path ],
				'decimals' => $decimals,
			) + ( $key === $group->host_key ? $facts : array() ) + $row[ CartRows::KEY ];

			$cart->cart_contents[ $key ] = $this->prices->price( $row );
		}
	}

	/** Take rows out of the cart, as WooCommerce does it. Only the host can be brought back through its undo link. */
	public function remove( WC_Cart $cart, Group $group ): void {
		++$this->depth;

		try {
			self::without_side_effects(
				$cart,
				static function () use ( $cart, $group ): void {
					foreach ( array_keys( $group->paths ) as $key ) {
						$cart->remove_cart_item( $key );

						if ( $key !== $group->host_key ) {
							unset( $cart->removed_cart_contents[ $key ] );
						}
					}
				}
			);
		} finally {
			--$this->depth;
		}
	}

	private function write( WC_Cart $cart, Edit $edit, string $group_id, string $request ): void {
		$plan = $edit->offer?->plan;

		if ( null === $plan ) {
			if ( null !== $edit->before ) {
				$this->remove( $cart, $edit->before );
			}
			return;
		}

		$all  = $cart->cart_contents;
		$own  = array_intersect_key( $all, $edit->before->paths ?? array() );
		$old  = array_flip( $edit->before->paths ?? array() );
		$keys = array();
		$cart->set_cart_contents( array_diff_key( $all, $own ) );

		foreach ( $plan->lines as $line ) {
			if ( $line->independent ) {
				continue;
			}

			$key = $this->context->during(
				$group_id,
				$line->path,
				$line->product->product_id,
				(int) $line->product->variation_id,
				$line->units,
				static fn(): string => self::add(
					$cart,
					$line->product->product_id,
					(int) $line->product->variation_id,
					$line->product->attributes,
					$line->units,
					array(
						CartRows::KEY => array(
							'group' => $group_id,
							'path'  => $line->path,
						),
					)
				)
			);

			$row                  = $cart->cart_contents[ $key ] ?? throw new RuntimeException( "The row {$line->path} is missing." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- For the log; whoever shows it escapes it.
			$row[ CartRows::KEY ] = array(
				'group'       => $group_id,
				'path'        => $line->path,
				'version'     => $edit->version,
				'units'       => $line->units,
				'amount'      => $edit->accepted['amounts'][ $line->path ] ?? $line->amount,
				'decimals'    => $plan->prices->decimals,
				'removable'   => $line->removable,
				'fulfillment' => $line->fulfillment?->value,
			);

			// What other extensions keep in the row and do not add again by themselves.
			$row += array_diff_key( $own[ $old[ $line->path ] ?? '' ] ?? array(), array_flip( array( 'line_tax_data', 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_tax' ) ) );

			$cart->cart_contents[ $key ] = $this->prices->price( $row );
			$keys[ $line->path ]         = $key;
		}

		list( $bought, $apart ) = $this->add_independent( $cart, $edit );

		$cart->cart_contents[ $keys[ Group::HOST ] ][ CartRows::KEY ] += array(
			'selection'   => $plan->selection->canonical_json(),
			'record'      => $edit->accepted ?? $plan->record(),
			'members'     => $keys,
			'independent' => array_filter( $bought, static fn( string $path ): bool => null !== $plan->line( $path ), ARRAY_FILTER_USE_KEY ),
			'apart'       => $apart,
			'request'     => $request,
		) + ( null === $plan->packing() ? array() : array( 'packing' => $plan->packing() ) )
			// Added to the row afterwards, so it is not in its cart key.
			+ ( array() === $plan->items() ? array() : array( 'items' => $plan->items() ) );

		$this->announce_removed( $cart, array_diff_key( $own, array_flip( $keys ) ) );
		unset( $cart->removed_cart_contents[ $keys[ Group::HOST ] ] );
		$cart->set_cart_contents( self::in_place( $cart->cart_contents, array_keys( $all ), array_keys( $own ), array_values( $keys ) ) );
		self::check( $cart, $edit, $group_id, $keys );
	}

	/**
	 * Add the choices that become ordinary rows. Those that an earlier version of the group bought stay as they are.
	 *
	 * @return array{array<string, array{int, int}>, array<string, array<string, mixed>>} Product and units by path, and
	 *                                                                                    everything bought so far. See Group.
	 */
	private function add_independent( WC_Cart $cart, Edit $edit ): array {
		$bought = null === $edit->whole ? $edit->bought : array();
		$apart  = $edit->apart;

		foreach ( $edit->whole->plan->lines ?? array() as $line ) {
			if ( ! $line->independent ) {
				continue;
			}

			$id                    = $line->product->concrete_id();
			$before                = $edit->bought[ $line->path ] ?? array( 0, 0 );
			$units                 = $line->units - ( $before[0] === $id ? $before[1] : 0 );
			$bought[ $line->path ] = array( $id, $line->units );

			if ( $units > 0 ) {
				self::add( $cart, $line->product->product_id, (int) $line->product->variation_id, $line->product->attributes, $units, array() );

				$apart[ "$line->path:$id" ] = array(
					'path'        => $line->path,
					'label'       => $line->label,
					'name'        => $line->name,
					'productId'   => $line->product->product_id,
					'variationId' => $line->product->variation_id,
					'units'       => $units + ( $apart[ "$line->path:$id" ]['units'] ?? 0 ),
				);
			}
		}

		return array( $bought, $apart );
	}

	/**
	 * @param array<string, string> $attributes By axis.
	 * @param array<string, mixed>  $data
	 */
	private static function add( WC_Cart $cart, int $product_id, int $variation_id, array $attributes, int $units, array $data ): string {
		$variation = array();

		foreach ( $attributes as $axis => $value ) {
			$variation[ "attribute_$axis" ] = wp_slash( $value );
		}

		$key = $cart->add_to_cart( $product_id, $units, $variation_id, $variation, $data );

		if ( ! is_string( $key ) || '' === $key ) {
			throw new RuntimeException( "WooCommerce did not add the product $product_id." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- For the log; whoever shows it escapes it.
		}

		return $key;
	}

	/**
	 * Tell other extensions which rows an edit took away.
	 *
	 * @param array<string, array<string, mixed>> $rows
	 */
	private function announce_removed( WC_Cart $cart, array $rows ): void {
		foreach ( $rows as $key => $row ) {
			$cart->cart_contents[ $key ] = $row;
			$cart->remove_cart_item( $key );
			unset( $cart->removed_cart_contents[ $key ] );
		}
	}

	/**
	 * The host first, then its rows, where the group was before.
	 *
	 * @param array<string, array<string, mixed>> $rows
	 * @param list<string>                        $order Keys of the cart before the edit.
	 * @param list<string>                        $old   Keys of the group before the edit.
	 * @param list<string>                        $keys  Keys of the group now.
	 * @return array<string, array<string, mixed>>
	 */
	private static function in_place( array $rows, array $order, array $old, array $keys ): array {
		$first  = array() === $old ? false : array_search( $old[0], $order, true );
		$before = false === $first ? array_keys( array_diff_key( $rows, array_flip( $keys ) ) ) : array_slice( $order, 0, $first );
		$sorted = array();

		foreach ( array( ...$before, ...$keys, ...array_keys( $rows ) ) as $key ) {
			if ( isset( $rows[ $key ] ) ) {
				$sorted[ $key ] = $rows[ $key ];
			}
		}

		return $sorted;
	}

	/**
	 * Other extensions can change a row or a quantity while it is added.
	 *
	 * @param array<string, string> $keys By path.
	 */
	private static function check( WC_Cart $cart, Edit $edit, string $group_id, array $keys ): void {
		$group = GroupGraph::read( $cart->cart_contents )[ $group_id ] ?? null;

		if ( null === $group || ! $group->is_complete() || count( $group->paths ) !== count( $keys ) ) {
			throw new RuntimeException( 'The group is not complete.' );
		}

		foreach ( $keys as $path => $key ) {
			if ( null === $edit->offer || ! self::fits( $cart->cart_contents[ $key ], $edit->offer, (string) $path ) ) {
				throw new RuntimeException( "The row $path is not what the plan says." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- For the log; whoever shows it escapes it.
			}
		}
	}

	/**
	 * Whether a row holds what the plan says about its path.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function fits( array $row, Offer $offer, string $path ): bool {
		$line = $offer->plan?->line( $path );

		if ( null === $line || $row['product_id'] !== $line->product->product_id || (int) $row['variation_id'] !== (int) $line->product->variation_id || (float) $row['quantity'] !== (float) $line->units ) {
			return false;
		}

		$variation = array();

		foreach ( $line->product->attributes as $axis => $value ) {
			$variation[ "attribute_$axis" ] = $value;
		}

		ksort( $variation );
		$stored = is_array( $row['variation'] ?? null ) ? $row['variation'] : array();
		ksort( $stored );

		return $variation === $stored;
	}

	/**
	 * WooCommerce calculates all totals and stores the saved cart of the customer after every single row. A half
	 * finished group must not get there, and one calculation at the end is enough.
	 *
	 * @param Closure(): void $work
	 */
	private static function without_side_effects( WC_Cart $cart, Closure $work ): void {
		$totals    = array( $cart, 'calculate_totals' );
		$hooks     = array_filter( array( 'woocommerce_add_to_cart', 'woocommerce_cart_item_removed' ), static fn( string $hook ): bool => 20 === has_action( $hook, $totals ) );
		$not_saved = static fn(): bool => false;

		foreach ( $hooks as $hook ) {
			remove_action( $hook, $totals, 20 );
		}

		add_filter( 'woocommerce_persistent_cart_enabled', $not_saved, PHP_INT_MAX );

		try {
			$work();
		} finally {
			remove_filter( 'woocommerce_persistent_cart_enabled', $not_saved, PHP_INT_MAX );

			foreach ( $hooks as $hook ) {
				add_action( $hook, $totals, 20, 0 );
			}
		}
	}
}
