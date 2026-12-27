<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Fulfillment\Build;
use Casoware\CustomChoices\Fulfillment\BuildAnswer;
use Casoware\CustomChoices\Fulfillment\OrderSheet;
use Casoware\CustomChoices\Fulfillment\OrderStatuses;
use Casoware\CustomChoices\Fulfillment\PickLine;
use Casoware\CustomChoices\Fulfillment\PickList;
use Casoware\CustomChoices\Fulfillment\PickOrders;
use Casoware\CustomChoices\Fulfillment\Total;
use Casoware\CustomChoices\Fulfillment\Unlisted;
use Casoware\CustomChoices\Fulfillment\WorkOrderRevision;
use Casoware\CustomChoices\Fulfillment\WorkOrders;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_Order;
use WC_Order_Item_Product;

/** What the warehouse reads about an order: every unit once, as the order is now, and nothing left out in silence. */
final class PickListTest extends StoreTestCase {
	use PlacesOrders;
	use RefundsOrders;

	/**
	 * @param array{pick: list<array<mixed>>, build: list<array<mixed>>, answers: list<string>} $expected
	 */
	#[DataProvider( 'vectors' )]
	public function test_a_vector_on_the_pick_list( Vector $vector, string $channel, array $expected ): void {
		$this->patch_catalog( $vector->catalog );
		$key = $vector->inputs[0]->definitionRevision;
		DefinitionStore::publish( $key, get_object_vars( $vector->documents[ $key ] ) );
		$group = LiveCart::add( Json::canonical( $vector->inputs[0] ) );
		$this->next_request();

		$sheet = $this->sheet( $this->place( $channel ) );

		$this->assertSame( $expected['pick'], self::picked( $sheet ) );
		$this->assertSame( array(), $sheet->notes );
		$this->assertCount( 1, $sheet->builds );

		$build = $sheet->builds[0];
		$this->assertSame( array( $group->id, 'lamp@1', 'Demo Lamp - Desk', $vector->inputs[0]->quantity ), array( $build->id, $build->definition, $build->name, $build->quantity ) );
		$this->assertSame( $expected['build'], array_map( static fn( PickLine $part ): array => array( $part->path, $part->sku, $part->units, $part->fulfillment ), $build->parts ) );
		$this->assertSame( $expected['answers'], array_map( static fn( BuildAnswer $answer ): string => "$answer->label: $answer->text", $build->answers ) );
	}

	/**
	 * @return array<string, array{Vector, string, array<string, mixed>}>
	 */
	public static function vectors(): array {
		$lamp     = static fn( int $units ): array => array( 'DEMO-LAMP', array( 'Mount: Desk' ), $units, '', 'host' );
		$expected = array(
			'V11' => array(
				'pick'    => array( $lamp( 2 ), array( 'DEMO-CLIP', array(), 2, 'Demo Lamp - Desk', 'clip' ) ),
				'build'   => array( array( 'host', 'DEMO-LAMP', 2, null ), array( 'clip', 'DEMO-CLIP', 2, 'installed' ) ),
				'answers' => array( 'Mounting hardware: Fitted clip', 'Shade: ', 'Gift card: ' ),
			),
			// Nobody finds the fitting service on a shelf. Whoever builds the lamp has to know of it.
			'V12' => array(
				'pick'    => array( $lamp( 2 ), array( 'DEMO-CLIP', array(), 2, 'Demo Lamp - Desk', 'clip' ) ),
				'build'   => array( array( 'host', 'DEMO-LAMP', 2, null ), array( 'clip', 'DEMO-CLIP', 2, 'installed' ), array( 'fit', 'DEMO-FIT', 2, 'virtual' ) ),
				'answers' => array( 'Mounting hardware: Clip and fitting service', 'Shade: ', 'Gift card: ' ),
			),
			'V16' => array(
				'pick'    => array( $lamp( 1 ), array( 'DEMO-CLIP', array(), 1, 'Demo Lamp - Desk', 'clip' ), array( 'DEMO-SHADE', array( 'Color: Blue' ), 1, 'Demo Lamp - Desk', 'shade' ) ),
				'build'   => array( array( 'host', 'DEMO-LAMP', 1, null ), array( 'clip', 'DEMO-CLIP', 1, 'installed' ), array( 'shade', 'DEMO-SHADE', 1, 'loose' ) ),
				'answers' => array( 'Mounting hardware: Fitted clip', 'Shade: Colored shade', 'Gift card: ' ),
			),
			// It cost nothing and still has to be in the box.
			'V18' => array(
				'pick'    => array( $lamp( 1 ), array( 'DEMO-CARD', array(), 1, 'Demo Lamp - Desk', 'card' ) ),
				'build'   => array( array( 'host', 'DEMO-LAMP', 1, null ), array( 'card', 'DEMO-CARD', 1, 'loose' ) ),
				'answers' => array( 'Mounting hardware: None', 'Shade: ', 'Gift card: Include a card' ),
			),
		);
		$sets = array();

		foreach ( Vectors::for_test( 'tests/integration/PickListTest.php::test_a_vector_on_the_pick_list' ) as $name => $set ) {
			foreach ( self::CHANNELS as $channel ) {
				$sets[ "$name, $channel" ] = array( $set[0], $channel, $expected[ $set[0]->id ] );
			}
		}

		return $sets;
	}

	public function test_a_whole_order_with_two_builds_and_ordinary_items(): void {
		$order = $this->cable_and_more();
		$sheet = $this->sheet( $order );

		$this->assertSame(
			array(
				array( 'CAB-BLK', array( 'Finish: Black' ), 2, '', 'host' ),
				array( 'SLEEVE-BLK', array(), 2, 'Cab - Black', 'sleeve' ),
				array( 'ADAPTER', array(), 1, 'Cab - Black', 'offer' ),
				array( 'DEMO-LAMP', array( 'Mount: Desk' ), 1, '', 'host' ),
				array( 'DEMO-CLIP', array(), 1, 'Demo Lamp - Desk', 'clip' ),
				array( 'ADAPTER', array(), 3, '', '' ),
			),
			self::picked( $sheet )
		);
		$this->assertSame( array( (string) $order->get_order_number(), 'processing' ), array( $sheet->number, $sheet->status ) );

		// The label is printed once, however many cables there are.
		$this->assertSame(
			array(
				'host'   => 1,
				'length' => 1,
				'sleeve' => 1,
			),
			$sheet->builds[0]->each
		);
	}

	public function test_a_total_adds_what_is_the_same_and_keeps_apart_what_is_not(): void {
		$this->patch_catalog( array( 810 => array( 'stock' => 20 ) ) );
		DefinitionStore::publish( 'lamp@1' );
		$sheets = array();

		foreach ( array( 'blue', 'red', 'blue' ) as $color ) {
			$selection                    = Vectors::copy( Vectors::get( 'V16' )->inputs[0] );
			$selection->bindingAttributes = (object) array( 'shade' => (object) array( 'pa_color' => $color ) );
			LiveCart::add( Json::canonical( $selection ) );
			WC()->cart->add_to_cart( 810 );
			$this->next_request();
			$sheets[] = $this->sheet( $this->place( 'Store API' ) );
			$this->next_request();
		}

		$numbers = array_map( static fn( OrderSheet $sheet ): string => $sheet->number, $sheets );
		$this->assertEquals(
			array(
				// Two clips in every order: one in the lamp and one by itself.
				array( 'DEMO-CLIP', array(), 6, array_fill_keys( $numbers, 2 ) ),
				array( 'DEMO-LAMP', array( 'Mount: Desk' ), 3, array_fill_keys( $numbers, 1 ) ),
				// One SKU for all colors.
				array(
					'DEMO-SHADE',
					array( 'Color: Blue' ),
					2,
					array(
						$numbers[0] => 1,
						$numbers[2] => 1,
					),
				),
				array( 'DEMO-SHADE', array( 'Color: Red' ), 1, array( $numbers[1] => 1 ) ),
			),
			array_map( static fn( Total $total ): array => array( $total->line->sku, $total->line->details, $total->units, $total->orders ), Total::of( $sheets ) )
		);
	}

	/** Refunds of WooCommerce and of the plugin count alike, and both can return a part of a line. */
	public function test_refunded_units_are_not_picked(): void {
		$order = $this->cable_and_more();
		$group = $this->group( $order, 'length' );
		$this->confirm(
			$order,
			self::units(
				$group,
				array(
					'host'   => 1,
					'length' => 1,
					'sleeve' => 1,
				)
			)
		);
		$items  = $order->get_items();
		$retail = end( $items );
		$this->refund( $order, array( $retail->get_id() => array( 2, '36.00' ) ) );
		$sheet = $this->sheet( $order );

		$this->assertSame( array( 1, 1, 1, 1, 1, 1 ), array_column( self::picked( $sheet ), 2 ) );
		$this->assertSame(
			array(
				'Refunded and not on this list: Cab - Black (CAB-BLK) × 1',
				'Refunded and not on this list: Sleeve Blk (SLEEVE-BLK) × 1',
				'Refunded and not on this list: Adapter (ADAPTER) × 2',
			),
			$sheet->notes
		);
		$this->assertSame( 1, $sheet->builds[0]->quantity );
		$this->assertSame( array( 'Refunded: Cab - Black (CAB-BLK), 1 of 2', 'Refunded: Len Long (LEN-LONG), 1 of 2', 'Refunded: Sleeve Blk (SLEEVE-BLK), 1 of 2' ), $sheet->builds[0]->notes );
		$this->assertSame( array(), $sheet->builds[1]->notes );

		$this->confirm(
			$order,
			self::units(
				$group,
				array(
					'host'   => 1,
					'length' => 1,
					'sleeve' => 1,
					'offer'  => 1,
				)
			)
		);
		$sheet = $this->sheet( $order );
		$this->assertSame( array( 'DEMO-LAMP', 'DEMO-CLIP', 'ADAPTER' ), array_column( self::picked( $sheet ), 0 ) );
		$this->assertSame( array( 'Do not build this: all of it was refunded.' ), $sheet->builds[0]->notes );

		// A refund that was deleted did not happen.
		foreach ( wc_get_order( $order->get_id() )->get_refunds() as $refund ) {
			$refund->delete( true );
		}

		$this->assertSame( array( 2, 2, 1, 1, 1, 3 ), array_column( self::picked( $this->sheet( $order ) ), 2 ) );
	}

	public function test_money_without_units_changes_no_unit_and_is_said(): void {
		$order = $this->cable_and_more();
		$items = array_values( $order->get_items() );
		$this->refund( $order, array( $items[0]->get_id() => array( 0, '5.00' ) ) );
		$sheet = $this->sheet( $order );

		$this->assertSame( array( 2, 2, 1, 1, 1, 3 ), array_column( self::picked( $sheet ), 2 ) );
		$money = 'Money was refunded, but no unit. Check whether these are still wanted: Cab - Black (CAB-BLK)';
		$this->assertSame( array( $money ), $sheet->notes );
		$this->assertSame( array( array( $money ), array() ), array_column( $sheet->builds, 'notes' ) );

		// Nobody knows what this one was for.
		$refund = $this->refund( $order, array(), '7.00' );
		$note   = "Refund #$refund returned money and does not say for what. Check whether everything is still wanted.";
		$sheet  = $this->sheet( $order );
		$this->assertSame( array( $money, $note ), $sheet->notes );
		$this->assertSame( array( $note ), $sheet->builds[1]->notes );
		$this->assertSame( array( 2, 2, 1, 1, 1, 3 ), array_column( self::picked( $sheet ), 2 ) );
	}

	/** The list has the order as it is now, and says what is different from the purchase. */
	public function test_changes_by_staff_are_shown_and_said(): void {
		$order = $this->cable_and_more();
		$group = $this->group( $order, 'length' );
		$items = ( new SnapshotRepository() )->items( $order )[ $group ];
		$order->remove_item( $items['sleeve']->get_id() );
		$items['host']->set_quantity( 3 );
		$items['host']->save();
		$items['offer']->set_props(
			array(
				'product_id' => 850,
				'name'       => 'Demo Mat',
			)
		);
		$items['offer']->save();
		$order->add_product( wc_get_product( 850 ), 2 );
		$order->save();
		$sheet = $this->sheet( $order );

		$this->assertSame(
			array(
				array( 'CAB-BLK', array( 'Finish: Black' ), 3, '', 'host' ),
				array( 'DEMO-MAT', array(), 1, 'Cab - Black', 'offer' ),
				array( 'DEMO-LAMP', array( 'Mount: Desk' ), 1, '', 'host' ),
				array( 'DEMO-CLIP', array(), 1, 'Demo Lamp - Desk', 'clip' ),
				array( 'ADAPTER', array(), 3, '', '' ),
				array( 'DEMO-MAT', array(), 2, '', '' ),
			),
			self::picked( $sheet )
		);
		$notes = array(
			'Changed after the purchase: Cab - Black, bought 2, now 3',
			'No longer in this order: Sleeve Blk',
			'Changed after the purchase: Adapter was bought, now it is Demo Mat (DEMO-MAT)',
		);
		$this->assertSame( $notes, $sheet->notes );
		$this->assertSame( $notes, $sheet->builds[0]->notes );
		$this->assertSame( array(), $sheet->builds[1]->notes );
	}

	/** Nothing in the items tells that it ever was there. */
	public function test_a_build_that_was_removed_as_a_whole_is_said(): void {
		$order = $this->cable_and_more();

		foreach ( ( new SnapshotRepository() )->items( $order )[ $this->group( $order, 'length' ) ] as $item ) {
			$order->remove_item( $item->get_id() );
		}

		$order->save();
		$sheet = $this->sheet( $order );
		$this->assertSame( array( 'DEMO-LAMP', 'DEMO-CLIP', 'ADAPTER' ), array_column( self::picked( $sheet ), 0 ) );
		$this->assertSame( array( 'No longer in this order, with all its parts: Cab - Black' ), $sheet->notes );
	}

	public function test_a_build_without_its_main_product_is_still_listed(): void {
		$order = $this->cable_and_more();
		$group = $this->group( $order, 'length' );
		$items = ( new SnapshotRepository() )->items( $order )[ $group ];
		$order->remove_item( $items['host']->get_id() );
		$order->save();

		// Somebody copied an item, with all its metadata.
		$copy = new WC_Order_Item_Product();
		$copy->set_props(
			array(
				'product_id' => 601,
				'quantity'   => 1,
				'name'       => 'Sleeve Blk',
				'order_id'   => $order->get_id(),
			)
		);
		$copy->update_meta_data( '_cwchoice_group', $items['sleeve']->get_meta( '_cwchoice_group' ) );
		$copy->save();
		$sheet = $this->sheet( $order );

		$this->assertSame( array( 'SLEEVE-BLK', array(), 2, 'Cab - Black', 'sleeve' ), self::picked( $sheet )[0] );
		$this->assertContains( array( 'SLEEVE-BLK', array(), 1, 'Cab - Black', 'sleeve' ), self::picked( $sheet ) );
		$this->assertSame( array( 'Cab - Black', 0 ), array( $sheet->builds[0]->name, $sheet->builds[0]->quantity ) );
		$this->assertSame( array( 'No longer in this order: Cab - Black', 'Changed after the purchase: Sleeve Blk, bought 2, now 3' ), $sheet->notes );
	}

	/** Q06: a later change of products, definitions or settings changes nothing on paper. */
	public function test_the_sheet_stays_when_the_shop_changes(): void {
		$order  = $this->cable_and_more();
		$before = $this->sheet( $order );

		foreach ( DefinitionStore::open()->with_status( DefinitionStatus::Published ) as $stored ) {
			$nodes = json_decode( DefinitionStore::fixture( 'cable' === $stored->key ? 'cable@7' : 'lamp@1' ) )->nodes;

			foreach ( $nodes as $node ) {
				$node->label = "New $node->label";
			}

			$draft = DefinitionStore::open()->save_draft( $stored->key, $stored->lock_version, 'New', DefinitionStore::fixture( 'cable' === $stored->key ? 'cable@7' : 'lamp@1', array( 'nodes' => array_reverse( $nodes ), 'revision' => $stored->published_revision + 1 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One change.
			DefinitionStore::open()->publish( $stored->key, $draft->lock_version, $stored->published_revision );
		}

		$this->patch_catalog(
			array(
				300 => array( 'active' => 100 ),
				601 => array(
					'active'  => 100,
					'virtual' => true,
				),
			)
		);

		foreach ( array( 100, 601, 800, 810 ) as $id ) {
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => 'Renamed',
				)
			);
		}

		update_option( 'woocommerce_price_num_decimals', '0' );
		$this->assertEquals( $before, $this->sheet( $order ) );
	}

	public function test_deleted_products_stay_on_the_list(): void {
		$order = $this->cable_and_more();
		wp_delete_post( 601, true );
		wp_delete_post( 300, true );
		$picked = self::picked( $this->sheet( $order ) );

		$this->assertSame( array( 'SLEEVE-BLK', array(), 2, 'Cab - Black', 'sleeve' ), $picked[1] );
		$this->assertSame( array( 'ADAPTER', array(), 1, 'Cab - Black', 'offer' ), $picked[2] );
		// WooCommerce does not keep the SKU of an ordinary item.
		$this->assertSame( array( '', array( 'The product was deleted, and its SKU is not known.' ), 3, '', '' ), $picked[5] );
	}

	/** Never the SKU of the product that was bought beside the name of the one in its place. */
	public function test_a_product_in_the_place_of_another_stays_there_when_it_is_deleted(): void {
		$order = $this->cable_and_more();
		$items = array_merge( ...array_values( ( new SnapshotRepository() )->items( $order ) ) );
		$items['offer']->set_props(
			array(
				'product_id' => 850,
				'name'       => 'Demo Mat',
			)
		);
		$items['offer']->save();
		$items['host']->set_props(
			array(
				'product_id'   => 200,
				'variation_id' => 201,
				'name'         => 'Ends - Left',
			)
		);
		$items['host']->save();
		update_post_meta( 200, '_sku', 'ENDS' );
		$before = $this->sheet( $order );
		$this->assertSame( array( 'DEMO-MAT', 'END-L' ), array( $before->lines[2]->sku, $before->lines[3]->sku ) );

		foreach ( array( 850, 201, 601 ) as $deleted ) {
			wp_delete_post( $deleted, true );
		}

		$after = $this->sheet( $order );
		$gone  = 'The product was deleted, and its SKU is not known.';

		$this->assertSame( array( '', array( $gone ), 1, 'Cab - Black', 'offer' ), self::picked( $after )[2] );
		$this->assertSame( '', $after->lines[3]->sku );
		$this->assertContains( $gone, $after->lines[3]->details );
		$this->assertSame( 'SLEEVE-BLK', $after->lines[1]->sku, 'What was bought and not replaced keeps its SKU' );
		$this->assertSame( array( 'Changed after the purchase: Adapter was bought, now it is Demo Mat' ), $after->builds[0]->notes );
		$this->assertSame( array( 'Changed after the purchase: Demo Lamp was bought, now it is Ends - Left' ), $after->builds[1]->notes );
		$this->assertTrue( WorkOrderRevision::first( $before )->covers( $after ), 'Nothing in the order has changed' );
	}

	public function test_a_new_sku_is_said_beside_the_old_one(): void {
		$order = $this->cable_and_more();
		$this->patch_catalog( array( 601 => array( 'sku' => 'SLEEVE-NEW' ) ) );

		$this->assertSame( array( 'SLEEVE-BLK', array( 'SKU now: SLEEVE-NEW' ), 2, 'Cab - Black', 'sleeve' ), self::picked( $this->sheet( $order ) )[1] );
	}

	/** What is only shown is in no parcel of the record. */
	public function test_a_container_that_is_only_shown_is_not_picked(): void {
		$order = $this->lamp();
		$group = $this->group( $order, 'clip' );
		$this->change_record(
			$order,
			$group,
			static function ( array $data ): array {
				unset( $data['packages'][0]['contents']['host'] );
				return $data;
			}
		);

		$this->assertSame( array( array( 'DEMO-CLIP', array(), 1, 'Demo Lamp - Desk', 'clip' ) ), self::picked( $this->sheet( $order ) ) );
	}

	public function test_services_and_downloads_alone_leave_an_empty_list_with_a_reason(): void {
		$this->patch_catalog( array( 820 => array( 'salesMode' => 'both' ) ) );
		WC()->cart->add_to_cart( 820 );
		$this->next_request();
		$sheet = $this->sheet( $this->place( 'Store API' ) );

		$this->assertSame( array(), $sheet->lines );
		$this->assertSame( array( 'There is nothing to pick for this order.' ), $sheet->notes );
	}

	#[DataProvider( 'unreadable' )]
	public function test_a_record_that_cannot_be_read_leaves_the_items( ?string $json ): void {
		$order = $this->lamp( 'split' );
		$group = $this->group( $order, 'clip' );

		if ( null === $json ) {
			$order->delete_meta_data( "_cwchoice_snapshot_$group" );
		} else {
			$order->update_meta_data( "_cwchoice_snapshot_$group", $json );
		}

		$order->save();
		$sheet = $this->sheet( $order );

		$this->assertSame( array( array( 'DEMO-LAMP', array( 'Mount: Desk', 'Mounting hardware: Clip and fitting service' ), 1, '', 'host' ), array( 'DEMO-CLIP', array(), 1, 'Demo Lamp - Desk', 'clip' ) ), self::picked( $sheet ) );
		$this->assertCount( 1, $sheet->notes );
		$this->assertStringContainsString( 'The recorded choices of "Demo Lamp - Desk" cannot be read.', $sheet->notes[0] );
		$this->assertSame( array( false, 3, array() ), array( $sheet->builds[0]->is_known, count( $sheet->builds[0]->parts ), $sheet->builds[0]->answers ) );
	}

	/**
	 * @return array<string, array{string|null}>
	 */
	public static function unreadable(): array {
		return array(
			'gone'                 => array( null ),
			'no JSON'              => array( '{"schema":1,' ),
			'from a newer version' => array( '{"schema":2,"group":"x"}' ),
			'empty'                => array( '{"schema":1,"group":"x","groupRevision":1,"lines":[],"answers":[]}' ),
		);
	}

	/** Whatever is missing or replaced in a record, every item of the order is on the sheet and nothing breaks. */
	public function test_no_damage_to_a_record_breaks_a_sheet(): void {
		$order = $this->lamp( 'split' );
		$key   = '_cwchoice_snapshot_' . $this->group( $order, 'clip' );
		$data  = json_decode( (string) $order->get_meta( $key ), true );
		$whole = 0;

		foreach ( self::damaged( $data ) as $what => $damaged ) {
			$order->update_meta_data( $key, (string) wp_json_encode( $damaged ) );
			$sheet = ( new PickList( new SnapshotRepository() ) )->of( $order );

			$this->assertCount( 3, $sheet->builds[0]->parts, $what );
			$this->assertTrue( array() !== $sheet->lines || array() !== $sheet->notes, $what );
			$whole += $sheet->builds[0]->is_known ? 1 : 0;
		}

		$this->assertGreaterThan( 10, $whole, 'Some of it is not needed here' );
	}

	/**
	 * @param array<mixed> $data
	 * @return iterable<string, array<mixed>>
	 */
	private static function damaged( array $data, string $at = '' ): iterable {
		foreach ( $data as $key => $value ) {
			$rest = $data;
			unset( $rest[ $key ] );
			yield "$at/$key is gone" => $rest;

			foreach ( array( null, array(), array( array() ), 'x', 7, true ) as $other ) {
				yield "$at/$key is " . wp_json_encode( $other ) => array_replace( $data, array( $key => $other ) );
			}

			foreach ( is_array( $value ) ? self::damaged( $value, "$at/$key" ) : array() as $what => $part ) {
				yield $what => array_replace( $data, array( $key => $part ) );
			}
		}
	}

	public function test_the_build_sheet_has_everything_for_production(): void {
		$nodes = json_decode( DefinitionStore::fixture( 'cable@7' ) )->nodes;

		$nodes[0]->options[1]->code        = 'L-200';
		$nodes[0]->options[1]->instruction = 'Cut at 2.00 m';
		$nodes[2]->privacy                 = 'private';
		DefinitionStore::publish( 'cable@7', array( 'nodes' => $nodes ) );
		$this->store_size( 101 );
		LiveCart::add( Selections::cable( 1, array( 'sleeve' => false ), false ) );
		$this->next_request();
		$build = $this->sheet( $this->place( 'Store API' ) )->builds[0];

		$this->assertEquals(
			array(
				new BuildAnswer( '', 'Length', 'Long', true, array( 'L-200' ), array( 'Cut at 2.00 m' ), false, path: 'length' ),
				new BuildAnswer( '', 'Sleeve', 'No', true, array(), array(), false, path: 'sleeve' ),
				new BuildAnswer( '', 'Label text', 'BENCH', true, array(), array(), true, path: 'label' ),
			),
			$build->answers
		);
		$this->assertSame( '30 × 20 × 5 in', $build->parts[0]->size );
		$this->assertSame( 'en_US', $build->locale );
	}

	/** Labels and amounts stay as the customer read them; nothing on the sheet is a price. */
	public function test_an_order_in_another_language_and_currency(): void {
		DefinitionStore::publish( 'cable@7' );
		add_filter( 'woocommerce_currency', static fn(): string => 'JPY' );
		update_option( 'woocommerce_price_num_decimals', '0' );
		add_filter( 'locale', static fn(): string => 'de_DE' );
		add_filter( 'determine_locale', static fn(): string => 'de_DE' );
		LiveCart::add( Selections::cable( 1, array(), false ) );
		$this->next_request();
		$order = $this->place( 'Store API' );
		remove_all_filters( 'woocommerce_currency' );
		remove_all_filters( 'locale' );
		remove_all_filters( 'determine_locale' );
		update_option( 'woocommerce_price_num_decimals', '2' );
		$sheet = $this->sheet( $order );

		$this->assertSame( 'de_DE', $sheet->builds[0]->locale );
		$this->assertSame( array( 'CAB-BLK', 'SLEEVE-BLK' ), array_column( self::picked( $sheet ), 0 ) );
		$this->assertStringNotContainsString( 'JPY', (string) wp_json_encode( $sheet ) );
	}

	public function test_orders_are_found_by_the_statuses_of_the_shop(): void {
		$this->assertSame( array( 'processing', 'completed' ), OrderStatuses::chosen() );

		$ids = array();

		foreach ( array( 'processing', 'on-hold', 'completed', 'cancelled', 'processing' ) as $status ) {
			$order = wc_create_order( array( 'status' => $status ) );
			$order->add_product( wc_get_product( 850 ), 1 );
			$order->save();
			$ids[] = $order->get_id();
		}

		$orders = new PickOrders( new WorkOrders( new PickList( new SnapshotRepository() ), new Leases() ) );
		$this->assertSame( array( $ids[0], $ids[2], $ids[4] ), $orders->waiting( array() ) );
		$this->assertSame( array( $ids[0], $ids[4] ), $orders->waiting( array( 'processing' ) ) );
		$this->assertSame( array( $ids[0], $ids[2], $ids[4] ), $orders->waiting( array( 'on-hold' ) ), 'The shop did not choose this status' );
		$this->assertSame(
			array(
				'ids'   => array( $ids[2] ),
				'total' => 1,
			),
			$orders->page( array( 'completed' ), 1 )
		);

		// Orders that were asked for by number and cannot be listed are named.
		$sheets = iterator_to_array( $orders->sheets( array( $ids[0], $ids[1], 999999 ) ), false );
		$this->assertInstanceOf( OrderSheet::class, $sheets[0] );
		$this->assertInstanceOf( Unlisted::class, $sheets[1] );
		$this->assertInstanceOf( Unlisted::class, $sheets[2] );
		$this->assertSame( "Order #$ids[1] is not on the list, because its status is \"On hold\". Listed are: Processing, Completed.", $sheets[1]->text() );
		$this->assertSame( 'There is no order #999999.', $sheets[2]->text() );

		update_option( 'cwchoice_settings', array( 'fulfillment_statuses' => array( 'on-hold', 'gone' ) ) );
		$this->assertSame( array( $ids[1] ), $orders->waiting( array( 'processing' ) ) );

		foreach ( array( array(), 'processing', array( 'gone' ), array( 5 ) ) as $useless ) {
			update_option( 'cwchoice_settings', array( 'fulfillment_statuses' => $useless ) );
			$this->assertSame( array( 'processing', 'completed' ), OrderStatuses::chosen() );
		}
	}

	private function sheet( WC_Order $order ): OrderSheet {
		wp_cache_flush();

		return ( new PickList( new SnapshotRepository() ) )->of( wc_get_order( $order->get_id() ) );
	}

	/**
	 * SKU, details, units, name of the main product and role of each line.
	 *
	 * @return list<array{string, list<string>, int|float, string, string}>
	 */
	private static function picked( OrderSheet $sheet ): array {
		return array_map( static fn( PickLine $line ): array => array( $line->sku, $line->details, $line->units, $line->host, $line->role ), $sheet->lines );
	}

	/** Two cables with sleeve, label and adapter, a lamp with a clip, and three adapters. */
	private function cable_and_more(): WC_Order {
		DefinitionStore::publish( 'cable@7' );
		DefinitionStore::publish( 'lamp@1' );
		LiveCart::add( Selections::cable() );
		LiveCart::add( Selections::lamp() );
		WC()->cart->add_to_cart( 300, 3 );
		$this->next_request();

		return $this->place( 'Store API' );
	}

	private function lamp( string $mounting = 'fitted' ): WC_Order {
		DefinitionStore::publish( 'lamp@1' );
		LiveCart::add( Selections::lamp( 1, $mounting ) );
		$this->next_request();

		return $this->place( 'Store API' );
	}

	/** The group that has this path. */
	private function group( WC_Order $order, string $path ): string {
		foreach ( ( new SnapshotRepository() )->items( $order ) as $group => $items ) {
			if ( isset( $items[ $path ] ) ) {
				return (string) $group;
			}
		}

		$this->fail( "No group has $path." );
	}

	/**
	 * @param callable( array<string, mixed> ): array<string, mixed> $change
	 */
	private function change_record( WC_Order $order, string $group, callable $change ): void {
		$key = "_cwchoice_snapshot_$group";
		$order->update_meta_data( $key, Json::canonical( json_decode( (string) wp_json_encode( $change( json_decode( (string) $order->get_meta( $key ), true ) ) ) ) ) );
		$order->save();
	}

	/**
	 * With the refund of WooCommerce.
	 *
	 * @param array<int, array{int, string}> $items Units and money by ID of the item.
	 * @return int ID of the refund.
	 */
	private function refund( WC_Order $order, array $items, ?string $amount = null ): int {
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $amount ?? wc_format_decimal( array_sum( array_column( $items, 1 ) ), 2 ),
				'line_items' => array_map(
					static fn( array $item ): array => array(
						'qty'          => $item[0],
						'refund_total' => $item[1],
						'refund_tax'   => array(),
					),
					$items
				),
			)
		);

		if ( is_wp_error( $refund ) ) {
			$this->fail( $refund->get_error_message() );
		}

		return $refund->get_id();
	}

	private function store_size( int $product_id ): void {
		$product = wc_get_product( $product_id );
		$product->set_length( '30' );
		$product->set_width( '20' );
		$product->set_height( '5' );
		$product->save();
	}
}
