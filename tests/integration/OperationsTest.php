<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Admin\SettingsActions;
use Casoware\CustomChoices\Catalog\Lockdown;
use Casoware\CustomChoices\Catalog\SalesModes;
use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Fulfillment\BuildAnswer;
use Casoware\CustomChoices\Fulfillment\OrderStatuses;
use Casoware\CustomChoices\Fulfillment\PickList;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Settings;
use Casoware\CustomChoices\Storage\Maintenance;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use WC_Order;
use WC_Order_Item_Product;
use WC_Privacy_Erasers;

/** What an operator can do to the whole plugin, and what it must never do to sales or data. */
final class OperationsTest extends StoreTestCase {
	use PlacesOrders;

	/** A status that was given by hand after the lockdown stays, and so does everything that is sold on its own. */
	public function test_a_lockdown_takes_components_off_sale_and_the_way_back_is_exact(): void {
		$this->act_as( 'admin' );
		wp_update_post(
			array(
				'ID'          => 602,
				'post_status' => 'private',
			)
		);
		update_post_meta( 102, SalesModes::META, 'component_only' );
		$before   = self::statuses();
		$lockdown = new Lockdown( DefinitionStore::database() );

		$step = $lockdown->lock();
		$this->assertSame( array( 10, 0 ), array( $step->changed, $step->left ) );
		$this->assertSame( array( 'draft', 'private', 'private', 'publish' ), array( get_post_status( 200 ), get_post_status( 102 ), get_post_status( 602 ), get_post_status( 300 ) ) );
		$this->assertSame( 0, $lockdown->lock()->changed );

		wp_update_post(
			array(
				'ID'          => 603,
				'post_status' => 'pending',
			)
		);
		$step = $lockdown->restore();

		$this->assertSame( array( 9, 0, array( 603 ) ), array( $step->changed, $step->left, $step->kept ) );
		$this->assertSame( $before, self::statuses() );
		$this->assertSame( 'pending', get_post_status( 603 ) );
		$this->assertSame( 0, $lockdown->restore()->changed );
	}

	public function test_only_who_may_edit_all_products_can_lock_down_and_only_who_manages_choices_can_pause(): void {
		$this->add_editor();
		get_role( 'author' )?->add_cap( 'cwchoice_manage' );
		wp_insert_user(
			array(
				'user_login' => 'author',
				'user_pass'  => 'author',
				'role'       => 'author',
			)
		);

		foreach ( array(
			'customer' => array( false, false ),
			'editor'   => array( false, false ),
			'author'   => array( true, false ),
			'manager'  => array( true, true ),
		) as $login => list( $may_pause, $may_lock ) ) {
			$this->act_as( $login );
			delete_option( Settings::OPTION );

			$this->submit_form( 'save', array( 'paused' => '1' ) );
			$this->assertSame( $may_pause, Settings::load()->is_paused, $login );

			$this->submit_form( 'lock' );
			$this->assertSame( $may_lock ? 'draft' : 'publish', get_post_status( 601 ), $login );
		}

		$this->submit_form( 'restore' );
		$this->assertSame( 'publish', get_post_status( 601 ) );

		$this->submit_form( 'save', array( 'statuses' => array( 'on-hold', 'unknown' ) ) );
		$this->assertSame( array( 'on-hold' ), OrderStatuses::chosen() );
	}

	/** Nothing new, and no word about the build that the shopper has. */
	public function test_a_pause_stops_new_products_and_leaves_the_cart(): void {
		DefinitionStore::publish( 'cable@7' );
		$group = LiveCart::add( Selections::cable() );
		( new Settings( is_paused: true ) )->save();
		$this->next_request();

		$this->assertFalse( LiveCart::quotes()->quote( Selections::cable() )->is_valid() );
		$changed = LiveCart::groups()->quantity( wp_generate_uuid4(), $group->id, 1, 3 );
		$this->assertNull( $changed->rejection );
		$this->next_request();
		$this->assertCount( 1, ( new SnapshotRepository() )->items( $this->place( 'Store API' ) ) );
	}

	/** Amounts, items and stock are what a business has to keep. */
	public function test_an_erasure_takes_private_answers_and_nothing_else(): void {
		$order  = $this->order_with_private_text();
		$before = self::kept( $order );
		$group  = (string) array_key_first( ( new SnapshotRepository() )->all( $order ) );

		$exporter = apply_filters( 'wp_privacy_personal_data_exporters', array() )['casoware-custom-choices']['callback'];
		$this->assertContains( 'BENCH', array_column( $exporter( 'alex@shop.test', 1 )['data'][0]['data'], 'value' ) );

		update_option( 'woocommerce_erasure_request_removes_order_data', 'yes' );
		WC_Privacy_Erasers::order_data_eraser( 'alex@shop.test', 1 );
		wp_cache_flush();
		$order    = wc_get_order( $order->get_id() );
		$snapshot = ( new SnapshotRepository() )->read( $order, $group );

		$this->assertStringNotContainsString( 'BENCH', (string) $snapshot?->to_json() );
		$this->assertSame( array( 'length', 'sleeve' ), array_column( (array) $snapshot?->public_answers(), 'path' ) );
		$this->assertSame( $before, self::kept( $order ) );
		$this->assertCount( 1, array_filter( ( new PickList( new SnapshotRepository() ) )->of( $order )->builds[0]->answers, static fn( BuildAnswer $answer ): bool => $answer->is_erased ) );
	}

	public function test_a_finished_order_loses_private_answers_after_the_days_in_the_settings(): void {
		$order = $this->order_with_private_text();
		$group = (string) array_key_first( ( new SnapshotRepository() )->all( $order ) );
		( new Settings( keep_private_days: 30 ) )->save();
		$order->update_status( 'completed' );
		$order->set_date_created( Clock::now()->getTimestamp() - 29 * DAY_IN_SECONDS );
		$order->save();

		$text = function () use ( $order, $group ): string {
			do_action( Maintenance::CLEANUP );
			wp_cache_flush();

			return (string) ( new SnapshotRepository() )->read( wc_get_order( $order->get_id() ), $group )?->to_json();
		};

		$this->assertStringContainsString( 'BENCH', $text() );
		$order->set_date_created( Clock::now()->getTimestamp() - 31 * DAY_IN_SECONDS );
		$order->save();
		$this->assertStringNotContainsString( 'BENCH', $text() );
	}

	private function order_with_private_text(): WC_Order {
		$nodes             = json_decode( DefinitionStore::fixture( 'cable@7' ) )->nodes;
		$nodes[2]->privacy = 'private';
		DefinitionStore::publish( 'cable@7', array( 'nodes' => $nodes ) );
		LiveCart::add( Selections::cable() );
		$this->next_request();

		return $this->place( 'Store API' );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function kept( WC_Order $order ): array {
		$repository = new SnapshotRepository();
		$items      = array();

		foreach ( $order->get_items() as $item ) {
			self::assertInstanceOf( WC_Order_Item_Product::class, $item );
			$items[] = array( $item->get_name(), $item->get_quantity(), $item->get_total(), $item->get_total_tax(), $item->get_meta( '_reduced_stock' ) );
		}

		return array(
			'total' => $order->get_total(),
			'items' => $items,
			'rows'  => array_map( static fn( ?object $snapshot ): array => array_intersect_key( $snapshot->data ?? array(), array_flip( array( 'lines', 'subtotal', 'adjustments', 'packages' ) ) ), array_values( $repository->all( $order ) ) ),
			'stock' => array_map( static fn( int $id ): ?int => wc_get_product( $id )->get_stock_quantity(), array( 101, 300, 600, 601 ) ),
		);
	}

	/**
	 * @param array<string, string|list<string>> $fields
	 */
	private function submit_form( string $operation, array $fields = array() ): void {
		$_POST    = array( 'do' => $operation ) + $fields;
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( "cwchoice_settings-$operation" ) );
		$this->capture( ( new SettingsActions( new Lockdown( DefinitionStore::database() ) ) )->handle( ... ) );
		wp_cache_flush();
	}

	/**
	 * @return array<int, string> Of every product and variation except the one that is changed by hand.
	 */
	private static function statuses(): array {
		return array_column( DefinitionStore::database()->rows( "SELECT ID, post_status FROM %i WHERE post_type IN ( 'product', 'product_variation' ) AND ID <> 603 ORDER BY ID", $GLOBALS['wpdb']->posts ), 'post_status', 'ID' );
	}
}
