<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Refund\Account;
use Casoware\CustomChoices\Refund\Accounts;
use Casoware\CustomChoices\Refund\Choice;
use Casoware\CustomChoices\Refund\Receipt;
use Casoware\CustomChoices\Refund\RefundPlanner;
use Casoware\CustomChoices\Refund\RefundRefused;
use Casoware\CustomChoices\Refund\ScheduleRepository;
use Casoware\CustomChoices\Refund\Way;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Tests\Support\RefundLedger;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Refund;

/** Refunds configured products as staff do, and reads what WooCommerce stored. For a StoreTestCase that places orders. */
trait RefundsOrders {
	private function planner(): RefundPlanner {
		$snapshots = new SnapshotRepository();

		return new RefundPlanner( new Accounts( $snapshots, new ScheduleRepository( $snapshots ) ), new Leases() );
	}

	private function account( WC_Order $order, string $group ): Account {
		return $this->planner()->accounts( $this->planner()->order( $order->get_id() ) )[ $group ];
	}

	/**
	 * @param array<string, int> $units
	 */
	private static function units( string $group, array $units, bool $restocks = false ): Choice {
		return new Choice( $group, Way::Units, $units, '', $restocks );
	}

	/** Look at the preview and confirm it. */
	private function confirm( WC_Order $order, Choice $choice, bool $at_gateway = false ): Receipt {
		$preview = $this->planner()->preview( $this->planner()->order( $order->get_id() ), $choice );
		$receipt = $this->planner()->create( $order->get_id(), $choice, $preview->version, wp_generate_uuid4(), $at_gateway, 'Damaged' );
		$this->assertSame( $preview->gross(), $receipt->gross );

		return $receipt;
	}

	/**
	 * @return array{string, string} The problem and its detail.
	 */
	private function refusal_of( callable $refund ): array {
		try {
			$refund();
		} catch ( RefundRefused $refused ) {
			return array( $refused->problem->value, $refused->detail );
		}

		$this->fail( 'It was not refused.' );
	}

	/**
	 * What WooCommerce stored for a refund. Taxes of zero are left out.
	 *
	 * @return array<string, array{units: int, net: int, taxes: array<int, int>}> By path, in the order of the items.
	 */
	private function stored( WC_Order $order, string $group, int $refund_id, int $decimals = 2 ): array {
		$order  = $this->planner()->order( $order->get_id() );
		$refund = wc_get_order( $refund_id );
		$this->assertInstanceOf( WC_Order_Refund::class, $refund );
		$paths  = array_map( static fn( object $item ): int => $item->get_id(), ( new SnapshotRepository() )->items( $order )[ $group ] );
		$minor  = static fn( mixed $amount ): int => - (int) round( (float) $amount * 10 ** $decimals );
		$stored = array();
		$sum    = 0;

		foreach ( $refund->get_items() as $item ) {
			$this->assertInstanceOf( WC_Order_Item_Product::class, $item );
			$path = array_search( (int) $item->get_meta( '_refunded_item_id' ), $paths, true );
			$this->assertIsString( $path );
			$stored[ $path ] = array(
				'units' => abs( $item->get_quantity() ),
				'net'   => $minor( $item->get_total() ),
				'taxes' => array_filter( array_map( $minor, $item->get_taxes()['total'] ) ),
			);
			$sum            += $stored[ $path ]['net'] + array_sum( $stored[ $path ]['taxes'] );
		}

		$this->assertSame( $sum, -$minor( $refund->get_amount() ), 'The items of the refund add up to its amount' );

		return array_filter( $stored, static fn( array $line ): bool => 0 !== $line['units'] || 0 !== $line['net'] || array() !== $line['taxes'] );
	}

	/**
	 * What the customer paid for a group, for the calculation that shares no code with the plugin. The label is charged
	 * once and waits for the last cable.
	 */
	private function ledger( WC_Order $order, string $group ): RefundLedger {
		$paid = array();

		foreach ( ( new SnapshotRepository() )->read( $order, $group )->lines() as $path => $line ) {
			$paid[ $path ] = array(
				'units' => $line['units'],
				'net'   => $line['item']['paid']['net'],
				'taxes' => $line['item']['paid']['taxes'],
			);
		}

		return new RefundLedger( $paid, isset( $paid['setup'] ) ? array( 'setup' => 'host' ) : array() );
	}

	/**
	 * @param array<string, array{units: int, net: int, taxes: array<int, int>}> $given
	 * @return array<string, array{units: int, net: int, taxes: array<int, int>}> Like stored().
	 */
	private static function plain( array $given ): array {
		return array_map( static fn( array $line ): array => array_replace( $line, array( 'taxes' => array_filter( $line['taxes'] ) ) ), $given );
	}
}
