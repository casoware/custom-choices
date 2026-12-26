<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Order\Snapshot;
use Casoware\CustomChoices\Order\SnapshotRepository;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Order_Refund;

/**
 * Reads what is left of the groups of an order.
 *
 * What was returned is what the refunds of WooCommerce say, whoever made them: here, on the order screen, through the
 * REST API or by another plugin. One that was made elsewhere has to have given its units what they cost in the schedule;
 * otherwise nobody can say which units the rest of the money belongs to.
 *
 * @phpstan-type Returned array{share: Share, isExact: bool}
 */
final readonly class Accounts {
	private const TYPES = array( 'line_item', 'fee', 'shipping' );

	/** Decimals beyond those of the currency that WooCommerce can have in an amount. */
	private const EXTRA = 4;

	public function __construct(
		private SnapshotRepository $snapshots,
		private ScheduleRepository $schedules,
	) {}

	/**
	 * @return array<string, Account> By group, in the order of the items.
	 */
	public function of( WC_Order $order ): array {
		return array_map( fn( string $group ): Account => $this->account( $order, $group ), $this->groups( $order ) );
	}

	/**
	 * @return array<string, string> The groups that the order has items or open attempts of, by themselves.
	 */
	public function groups( WC_Order $order ): array {
		$groups = array_keys( $this->snapshots->items( $order ) );
		$groups = array_combine( $groups, $groups );

		foreach ( Attempts::of( $order ) as $attempt ) {
			if ( ! isset( $groups[ $attempt->group ] ) && array() !== self::attempts( $order, $attempt->group ) ) {
				$groups[ $attempt->group ] = $attempt->group;
			}
		}

		return $groups;
	}

	/** Decimals of the currency when the order was made. Null when it has no configured product. */
	public function decimals( WC_Order $order ): ?int {
		$group    = array_key_first( $this->groups( $order ) );
		$decimals = null === $group ? null : $this->snapshots->read( $order, $group )->data['decimals'] ?? Attempts::of( $order )[0]->decimals ?? null;

		return is_int( $decimals ) ? $decimals : null;
	}

	/**
	 * The refunds of an order, oldest first.
	 *
	 * @return list<WC_Order_Refund>
	 */
	public static function refunds( WC_Order $order ): array {
		$refunds = array_values( $order->get_refunds() );
		usort( $refunds, static fn( WC_Order_Refund $a, WC_Order_Refund $b ): int => $a->get_id() <=> $b->get_id() );

		return $refunds;
	}

	private function account( WC_Order $order, string $group ): Account {
		$items    = $this->snapshots->items( $order )[ $group ] ?? array();
		$snapshot = $this->snapshots->read( $order, $group );
		$attempts = self::attempts( $order, $group );
		$schedule = null === $snapshot ? null : $this->schedules->read( $order, $snapshot );

		$decimals = $schedule->decimals ?? $attempts[0]->decimals ?? wc_get_price_decimals();
		$limit    = (int) Money::parse( self::text( (float) $order->get_total( 'edit' ) - (float) $order->get_total_refunded(), $decimals ), $decimals );
		$now      = array() === $attempts ? array() : array_map( static fn( WC_Order_Item_Product $item ): Share => self::share( $item, $decimals ), $items );
		$rest     = array() === $attempts ? array() : self::rest( $order, $items, $now, $decimals );

		if ( null === $snapshot || null === $schedule ) {
			return new Account( $order, $group, null, null, $items, $limit, array( new Doubt( Cause::NotRecorded ) ), array(), attempts: $attempts, now: $now, rest: $rest );
		}

		$balance    = Balance::of( $schedule );
		$paths      = array_map( static fn( WC_Order_Item_Product $item ): int => $item->get_id(), $items );
		$doubts     = self::is_as_bought( $snapshot, $schedule, $items ) ? array() : array( new Doubt( Cause::ItemsChanged ) );
		$doubts     = $schedule->currency === $order->get_currency() ? $doubts : array( new Doubt( Cause::CurrencyChanged ) );
		$known      = array_map( static fn( WC_Order_Item $item ): int => $item->get_id(), $order->get_items( self::TYPES ) );
		$unfinished = array();
		$asked      = array_map( static fn( Attempt $attempt ): ?int => $attempt->refund_id, $attempts );

		foreach ( array() === $doubts ? self::refunds( $order ) : array() as $refund ) {
			$note  = RefundNote::of( $refund );
			$given = self::given( $refund, array_flip( $paths ), $decimals );

			if ( ! self::is_assigned( $refund, $known, $decimals ) ) {
				// A refund that was made here knows it, even when its lines are not in the order any more.
				if ( null === $note || Balance::sum( $note->shares ) !== Money::parse( self::text( (float) $refund->get_amount( 'edit' ), $decimals ), $decimals ) ) {
					$doubts[] = new Doubt( Cause::Unassigned, (string) $refund->get_id() );
					continue;
				}

				$given = $group === $note->group ? $note->shares : $given;
			}

			if ( null !== $note && $group === $note->group && ! $note->is_done && ! in_array( $refund->get_id(), $asked, true ) ) {
				$unfinished[] = $refund->get_id();
			}

			// WooCommerce fires hooks on the way, so the refund counts and not the note.
			if ( null === $note || $group !== $note->group || self::texts( $note->shares ) !== self::texts( $given ) ) {
				foreach ( $given as $path => $share ) {
					if ( ! $balance->is_scheduled( $path, $share ) ) {
						$doubts[] = new Doubt( Cause::OffSchedule, (string) $refund->get_id() );
						break;
					}
				}
			}

			$balance = $balance->less( $given );
		}

		if ( $balance->has_debt() ) {
			$doubts[] = new Doubt( Cause::Overpaid );
		}

		if ( array() === $doubts || Cause::OffSchedule === $doubts[0]->cause ) {
			array_push( $doubts, ...self::deductions( $order, $balance, $limit ) );
		}

		return new Account( $order, $group, $schedule, $balance, $items, $limit, $doubts, $unfinished, array_map( static fn( array $line ): string => $line['label'], $snapshot->lines() ), $attempts, array_map( Sold::of( ... ), $snapshot->lines() ), $now, $rest );
	}

	/**
	 * The attempts of a group that nobody has settled. One whose refund is complete was only not removed any more.
	 *
	 * @return list<Attempt>
	 */
	private static function attempts( WC_Order $order, string $group ): array {
		$attempts = array_column( array_filter( Attempts::of( $order ), static fn( Attempt $attempt ): bool => $group === $attempt->group ), null, 'id' );

		foreach ( array() === $attempts ? array() : self::refunds( $order ) as $refund ) {
			$note = RefundNote::of( $refund );
			$id   = $note->attempt ?? '';

			if ( null !== $note && isset( $attempts[ $id ] ) ) {
				$attempts[ $id ] = $attempts[ $id ]->left( $refund );

				if ( $note->is_done ) {
					unset( $attempts[ $id ] );
				}
			}
		}

		return array_values( $attempts );
	}

	/** Units and money of an item. In the item of a refund, both are below zero. */
	private static function share( WC_Order_Item_Product $item, int $decimals ): Share {
		$minor = static fn( mixed $amount ): int => (int) Money::parse( self::text( (float) $amount, $decimals ), $decimals );

		return new Share( (int) $item->get_quantity(), new Amounts( $minor( $item->get_total( 'edit' ) ), array_map( $minor, $item->get_taxes( 'edit' )['total'] ?? array() ) ) );
	}

	/**
	 * What the refunds of WooCommerce left of some items, whatever these had cost.
	 *
	 * @param array<string, WC_Order_Item_Product> $items By path.
	 * @param array<string, Share>                 $now   By path.
	 * @return array<string, Share> By path.
	 */
	private static function rest( WC_Order $order, array $items, array $now, int $decimals ): array {
		$paths = array_flip( array_map( static fn( WC_Order_Item_Product $item ): int => $item->get_id(), $items ) );

		foreach ( self::refunds( $order ) as $refund ) {
			foreach ( self::given( $refund, $paths, $decimals ) as $path => $share ) {
				$now[ $path ] = $now[ $path ]->minus( $share );
			}
		}

		return $now;
	}

	/**
	 * Whether the items of a group still are what the checkout recorded.
	 *
	 * @param array<string, WC_Order_Item_Product> $items By path.
	 */
	private static function is_as_bought( Snapshot $snapshot, Schedule $schedule, array $items ): bool {
		$lines = $snapshot->lines();

		if ( array() !== array_diff_key( $schedule->lines, $items ) || array() !== array_diff_key( $items, $schedule->lines ) ) {
			return false;
		}

		foreach ( $items as $path => $item ) {
			$charged = $lines[ $path ]['item'] ?? null;
			$minor   = static fn( mixed $amount ): ?int => '' === (string) $amount ? 0 : Money::parse( (string) $amount, $schedule->decimals );
			$taxes   = array_filter( array_map( $minor, $item->get_taxes( 'edit' )['total'] ?? array() ) );
			$bought  = array_filter( array_map( static fn( array $tax ): int => $tax['total'], $charged['taxes'] ?? array() ) );
			ksort( $taxes );
			ksort( $bought );

			if ( null === $charged || (float) $item->get_quantity() !== (float) $schedule->lines[ $path ]->units || $minor( $item->get_total( 'edit' ) ) !== $charged['total'] || $taxes !== $bought ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * What a refund returned of the lines of a group.
	 *
	 * @param array<int, string> $paths By ID of the item.
	 * @return array<string, Share> By path. Lines without units and money are left out.
	 */
	private static function given( WC_Order_Refund $refund, array $paths, int $decimals ): array {
		$given = array();

		foreach ( $refund->get_items() as $item ) {
			$path = $paths[ absint( $item->get_meta( '_refunded_item_id' ) ) ] ?? null;

			if ( null === $path || ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$share = ( new Share( 0, new Amounts( 0 ) ) )->minus( self::share( $item, $decimals ) );

			if ( ! $share->is_zero() ) {
				$given[ $path ] = isset( $given[ $path ] ) ? new Share( $given[ $path ]->units + $share->units, $given[ $path ]->amounts->plus( $share->amounts ) ) : $share;
			}
		}

		return $given;
	}

	/**
	 * Whether the items of a refund account for all of its money. Each of their amounts can be half a unit off, because
	 * WooCommerce fills its form with more decimals than the currency has.
	 *
	 * @param array<int, int> $known IDs of the items of the order.
	 */
	private static function is_assigned( WC_Order_Refund $refund, array $known, int $decimals ): bool {
		$sum   = 0.0;
		$parts = 0;

		foreach ( $refund->get_items( self::TYPES ) as $item ) {
			if ( in_array( absint( $item->get_meta( '_refunded_item_id' ) ), $known, true ) ) {
				$amounts = self::amounts( $item );
				$sum    -= array_sum( $amounts );
				$parts  += count( array_filter( $amounts ) );
			}
		}

		$rest = abs( (float) $refund->get_amount( 'edit' ) - $sum ) * 10 ** $decimals;

		return $rest < max( 1, ( $parts + 1 ) / 2 );
	}

	/**
	 * Why the money of a group can be more than what the customer can get back for it.
	 *
	 * @return list<Doubt>
	 */
	private static function deductions( WC_Order $order, Balance $balance, int $limit ): array {
		$found = array();

		foreach ( $order->get_items( self::TYPES ) as $item ) {
			if ( min( array( 0.0, ...self::amounts( $item ) ) ) < 0 ) {
				$found[] = new Doubt( Cause::Deduction, $item->get_name() );
			}
		}

		return array() === $found && $balance->gross() > $limit ? array( new Doubt( Cause::Exhausted ) ) : $found;
	}

	/**
	 * @return list<float> The amount of an item and each of its taxes.
	 */
	private static function amounts( WC_Order_Item $item ): array {
		if ( ! $item instanceof WC_Order_Item_Product && ! $item instanceof WC_Order_Item_Fee && ! $item instanceof WC_Order_Item_Shipping ) {
			return array();
		}

		return array_map( floatval( ... ), array( $item->get_total( 'edit' ), ...array_values( $item->get_taxes( 'edit' )['total'] ?? array() ) ) );
	}

	private static function text( float $amount, int $decimals ): string {
		return number_format( $amount, $decimals + self::EXTRA, '.', '' );
	}

	/**
	 * @param array<string, Share> $shares
	 * @return array<string, string> To compare; rates without money do not count.
	 */
	private static function texts( array $shares ): array {
		$texts = array_map( static fn( Share $share ): string => (string) wp_json_encode( array( $share->units, $share->amounts->net, array_filter( $share->amounts->taxes ) ) ), $shares );
		ksort( $texts );

		return $texts;
	}
}
