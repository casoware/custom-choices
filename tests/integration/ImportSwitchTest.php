<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Admin\ImportActions;
use Casoware\CustomChoices\Admin\ImportForm;
use Casoware\CustomChoices\Admin\ImportMany;
use Casoware\CustomChoices\Cart\GroupState;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Import\Decision;
use Casoware\CustomChoices\Import\DocumentBuilder;
use Casoware\CustomChoices\Import\HostRecord;
use Casoware\CustomChoices\Import\HostState;
use Casoware\CustomChoices\Import\Importer;
use Casoware\CustomChoices\Import\ImportRefused;
use Casoware\CustomChoices\Import\PlannedHost;
use Casoware\CustomChoices\Import\Problem;
use Casoware\CustomChoices\Import\Records;
use Casoware\CustomChoices\Import\Switchover;
use Casoware\CustomChoices\Naming;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\StorageFailure;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product_Attribute;
use WC_Product_Variable;
use WC_Product_Variation;

/** One product goes from its old dropdowns to its definition and back. */
#[Group( 'Q13' )]
final class ImportSwitchTest extends StoreTestCase {
	use PlacesOrders;

	private const DESK = array( 'pa_mount' => 'desk' );

	private Importer $importer;

	private string $original;

	protected function setUp(): void {
		parent::setUp();
		$legacy = Vectors::get( 'V21' )->legacy;
		ImportStore::put_all( $legacy );

		// Bytes that a careless copy would change: spaces at the end and an emoji.
		$this->original = str_replace( 's:17:"Mounting hardware"', 's:19:"Mounting 🔩 kit  "', (string) ImportStore::raw( 800, ImportStore::LEGACY ) );
		ImportStore::put( 800, $this->original );
		$this->act_as( 'manager' );
		$this->importer = ImportStore::prepare( 800 );
	}

	public function test_exactly_one_side_sells_the_options_at_every_step(): void {
		$row = $this->row();
		$this->assertTrue( $this->importer->activate( 800 ) );

		$this->assertSame( HostState::ACTIVE, $this->status_of( 800 ) );
		$this->assertSame( array( null, $this->original ), array( ImportStore::raw( 800, ImportStore::LEGACY ), ImportStore::raw( 800, ImportStore::BACKUP ) ) );
		$this->assertSame( '', get_post_meta( 800, ImportStore::LEGACY, true ) );
		$this->assertSame( array( true ), LiveCart::quotes()->need_configuration( array( array( 800, null ) ) ) );
		$this->assertFalse( $this->importer->activate( 800 ), 'The second time there is nothing to do.' );
		$this->assertSame( 1, DefinitionStore::open()->find( DocumentBuilder::key( 800 ) )->published_revision );

		$this->assertTrue( $this->importer->roll_back( 800 ) );
		$this->assertSame( HostState::APPLIED, $this->status_of( 800 ) );
		$this->assertSame( array( $this->original, null ), array( ImportStore::raw( 800, ImportStore::LEGACY ), ImportStore::raw( 800, ImportStore::BACKUP ) ) );
		$this->assertSame( $row, $this->row(), 'It is the same row of the table, and nothing in it has changed.' );
		$this->assertSame( array( false ), LiveCart::quotes()->need_configuration( array( array( 800, null ) ) ) );
		$this->assertFalse( $this->importer->roll_back( 800 ) );

		// Somebody resumes the definition by hand. It is for no product, so the old dropdowns stay the only ones.
		$stored = DefinitionStore::open()->find( DocumentBuilder::key( 800 ) );
		$this->assertSame( DefinitionStatus::Paused, $stored->status );
		DefinitionStore::open()->resume( $stored->key, $stored->lock_version );
		$this->assertSame( array( false ), LiveCart::quotes()->need_configuration( array( array( 800, null ) ) ) );

		$this->assertTrue( $this->importer->activate( 800 ), 'The approval is still good, because nothing has changed.' );
		$this->assertSame( array( true ), LiveCart::quotes()->need_configuration( array( array( 800, null ) ) ) );
		$this->assertTrue( $this->importer->roll_back( 800 ) );

		$this->assertTrue( $this->importer->activate( 800 ), 'That the definition is paused is no obstacle.' );
		$this->assertSame( array( true ), LiveCart::quotes()->need_configuration( array( array( 800, null ) ) ) );
		$this->assertTrue( $this->importer->roll_back( 800 ) );
		$this->assertSame( $row, $this->row() );

		$events = array_column( $this->importer->states( array( 800 ) )[800]->record->history, 'event' );
		$this->assertSame( array( 'decided', 'approved', 'applied', 'activated', 'rolled_back', 'activated', 'rolled_back', 'activated', 'rolled_back' ), $events );
	}

	/**
	 * A published product with variations that has one attribute of its own.
	 *
	 * @param array<string, string> $prices By value of the attribute.
	 * @return list<int> Its ID and those of its variations.
	 */
	private function family( string $name, string $attribute, array $prices, string $mode ): array {
		$made = new WC_Product_Attribute();
		$made->set_name( $attribute );
		$made->set_options( array_map( strval( ... ), array_keys( $prices ) ) );
		$made->set_variation( true );
		$product = new WC_Product_Variable();
		$product->set_name( $name );
		$product->set_sku( strtoupper( $name ) );
		$product->set_status( 'publish' );
		$product->set_attributes( array( $made ) );
		$product->update_meta_data( '_cwchoice_sales_mode', $mode );
		$ids = array( $product->save() );

		foreach ( $prices as $value => $price ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $ids[0] );
			$variation->set_attributes( array( strtolower( $attribute ) => (string) $value ) );
			$variation->set_regular_price( $price );
			$ids[] = $variation->save();
		}

		return $ids;
	}

	public function test_an_option_can_be_a_variation(): void {
		$field              = '27';
		list( $host, $one ) = $this->family(
			'Cable',
			'Length',
			array(
				'1 m' => '20.00',
				'2 m' => '30.00',
			),
			'retail'
		);
		list( $kit, $part ) = $this->family(
			'Assembly',
			'Ends',
			array(
				'Stripped' => '6.99',
				'Plain'    => '3.99',
			),
			'component_only'
		);
		ImportStore::put(
			$host,
			array(
				ImportStore::group(
					array(
						'fieldId'   => $field,
						'required'  => true,
						'default'   => '',
						'priceType' => 'quantity_based',
						'options'   => array( array( 'Bare', '', 1 ), array( 'Stripped', '5.00', 1 ) ),
					)
				),
			)
		);
		$this->importer->decide( $host, array( $field => array( Decision::base( 'Bare' ), Decision::part( 'Stripped', $kit, $part, 'loose' ) ) ) );
		$plan    = fn(): PlannedHost => $this->importer->plan( array( $host ) )->host( $host );
		$approve = function () use ( $host, $plan ): void {
			$this->importer->approve( array( $host => $plan()->digest ) );
			$this->importer->apply( array( $host ) );
		};

		$this->assertSame( array(), $plan()->problems );
		$this->assertSame( array( array( 2000, 4000 ), array( 2500, 5000 ), array( 3000, 6000 ), array( 3500, 7000 ) ), array_column( $plan()->prices->selections, 'new' ) );
		$this->assertSame( array(), $plan()->prices->differences );
		$approve();

		// The definition names the variation by its attributes, so another value is another product.
		$this->change_ends( $part, 'Plain' );
		$this->refused( fn() => $this->importer->activate( $host ), 'source_changed', 'changed_since_approval' );
		$this->change_ends( $part, '' );
		$this->refused( fn() => $this->importer->activate( $host ), 'source_changed', 'changed_since_approval' );
		$this->change_ends( $part, 'Stripped' );

		$family = wc_get_product( $kit );
		$family->set_status( 'draft' );
		$family->save();
		$this->refused( fn() => $this->importer->activate( $host ), 'product_unavailable', 'product_not_ready', $part );
		$family->set_status( 'publish' );
		$family->save();

		$group = $plan()->source->groups[0];
		$this->assertTrue( $this->importer->activate( $host ), 'The approval is still the one of these attributes.' );
		$this->be_customer();
		$chosen = array( DocumentBuilder::node_id( $group ) => DocumentBuilder::option_id( $group, $group->options[1] ) );
		LiveCart::add( Selection::of( $host, $one, array( 'length' => '1 m' ), 1, DocumentBuilder::key( $host ) . '@1', $chosen, array(), array() )->canonical_json() );
		$this->next_request();
		$rows = array_values( LiveCart::rows() )[0];
		$this->assertSame( array( array( $one, 2000 ), array( $part, 500 ) ), array_map( null, array_column( $rows, 1 ), array_column( $rows, 3 ) ) );
	}

	public function test_two_dropdowns_can_each_add_a_product(): void {
		list( $host, $one ) = $this->family( 'Cable', 'Length', array( '1 m' => '20.00' ), 'retail' );
		list( $kit, $sync ) = $this->family( 'Assembly', 'Ends', array( 'Stripped' => '6.99' ), 'component_only' );
		$row                = static fn( string $id, string $name, string $paid, string $price ): array => ImportStore::group(
			array(
				'fieldId'   => $id,
				'required'  => true,
				'default'   => '',
				'priceType' => 'quantity_based',
				'options'   => array( array( 'None', '', 1 ), array( $paid, $price, 1 ) ),
			),
			array( 'name' => $name )
		);
		ImportStore::put( $host, array( $row( '27', 'Clip', 'Add a clip', '10.00' ), $row( '28', 'Sync', 'Stripped', '5.00' ) ) );
		$this->importer->decide(
			$host,
			array(
				'27' => array( Decision::base( 'None' ), Decision::part( 'Add a clip', 810, null, 'loose' ) ),
				'28' => array( Decision::base( 'None' ), Decision::part( 'Stripped', $kit, $sync, 'installed' ) ),
			)
		);
		$plan = $this->importer->plan( array( $host ) )->host( $host );
		$this->assertSame( array(), $plan->problems );
		$this->assertSame( array( 2000, 2500, 3000, 3500 ), array_map( static fn( array $selection ): ?int => $selection['new'][0], $plan->prices->selections ) );
		$this->assertSame( 'part', $plan->document->nodes[0]->options[1]->bindings[0]->role, 'As it was when only one dropdown could have a product.' );
		$this->assertTrue( Naming::is_made_up( $plan->document->nodes[1]->options[1]->bindings[0]->role ) );

		$this->importer->approve( array( $host => $plan->digest ) );
		$this->importer->apply( array( $host ) );
		$this->assertTrue( $this->importer->activate( $host ) );
		$this->be_customer();
		$chosen = array();

		foreach ( $plan->source->groups as $group ) {
			$chosen[ DocumentBuilder::node_id( $group ) ] = DocumentBuilder::option_id( $group, $group->options[1] );
		}

		LiveCart::add( Selection::of( $host, $one, array( 'length' => '1 m' ), 1, DocumentBuilder::key( $host ) . '@1', $chosen, array(), array() )->canonical_json() );
		$this->next_request();
		$rows = array_values( LiveCart::rows() )[0];
		$this->assertSame( array( array( $one, 2000 ), array( 810, 1000 ), array( $sync, 500 ) ), array_map( null, array_column( $rows, 1 ), array_column( $rows, 3 ) ) );
	}

	public function test_the_shopper_chooses_what_a_variation_leaves_open(): void {
		list( $host, $one )         = $this->family( 'Cable', 'Length', array( '1 m' => '20.00' ), 'retail' );
		list( $kit, $part, $spare ) = $this->family(
			'Assembly',
			'Ends',
			array(
				'Stripped' => '6.99',
				'Plain'    => '3.99',
			),
			'component_only'
		);
		$this->change_ends( $part, '' );
		$this->change_ends( $spare, 'Stripped' );
		$variation = new WC_Product_Variation( $part );
		$variation->set_sku( 'ANY-ENDS' );
		$variation->set_manage_stock( true );
		$variation->set_stock_quantity( 5 );
		$variation->save();
		$group = array(
			'fieldId'   => '27',
			'required'  => true,
			'default'   => '',
			'priceType' => 'quantity_based',
			'options'   => array( array( 'None', '', 1 ), array( 'Ends', '5.00', 1 ) ),
		);
		ImportStore::put( $host, array( ImportStore::group( $group ) ) );
		$this->importer->decide( $host, array( '27' => array( Decision::base( 'None' ), Decision::part( 'Ends', $kit, $part, 'loose' ) ) ) );
		$plan   = fn(): PlannedHost => $this->importer->plan( array( $host ) )->host( $host );
		$prices = static fn( PlannedHost $planned ): array => array_map( static fn( array $selection ): array => array( $selection['open'], $selection['new'][0] ), $planned->prices->selections );

		// Another variation comes first for one of the values, so nobody can buy this one with it.
		wp_update_post(
			array(
				'ID'         => $part,
				'menu_order' => 2,
			)
		);
		wp_cache_flush();
		$this->assertSame( array( array( 'open_value_taken', 'Stripped', $spare, false ) ), array_map( static fn( Problem $problem ): array => array( $problem->reason, $problem->property, $problem->number, $problem->is_blocking ), $plan()->problems ) );
		$this->assertSame( array( array( array(), 2000 ), array( array( array( 'ends' => 'Plain' ) ), 2500 ) ), $prices( $plan() ) );

		wp_delete_post( $spare, true );
		WC_Product_Variable::sync( $kit );
		wp_cache_flush();
		$this->assertSame( array(), $plan()->problems );
		$this->assertSame( array( array( array(), 2000 ), array( array( array( 'ends' => 'Stripped' ) ), 2500 ), array( array( array( 'ends' => 'Plain' ) ), 2500 ) ), $prices( $plan() ) );
		$source = $plan()->source->groups[0];
		$this->importer->approve( array( $host => $plan()->digest ) );
		$this->importer->apply( array( $host ) );
		$this->assertTrue( $this->importer->activate( $host ) );

		$this->be_customer();
		LiveCart::add( Selection::of( $host, $one, array( 'length' => '1 m' ), 2, DocumentBuilder::key( $host ) . '@1', array( DocumentBuilder::node_id( $source ) => DocumentBuilder::option_id( $source, $source->options[1] ) ), array( 'part' => array( 'ends' => 'Plain' ) ), array() )->canonical_json() );
		$this->next_request();
		$rows = array_values( LiveCart::rows() )[0];
		$this->assertSame( array( array( $one, 4000 ), array( $part, 1000 ) ), array_map( null, array_column( $rows, 1 ), array_column( $rows, 3 ) ) );

		$order = $this->place( 'classic checkout' );
		$item  = array_values( $order->get_items() )[1];
		$this->assertInstanceOf( WC_Order_Item_Product::class, $item );
		$this->assertSame( array( $part, 'ANY-ENDS', 'Plain', '10' ), array( $item->get_variation_id(), $item->get_product()->get_sku(), $item->get_meta( 'ends' ), $item->get_total() ) );
		$this->assertSame( 3, wc_get_product( $part )->get_stock_quantity() );
	}

	public function test_the_shopper_chooses_one_of_the_ticked_variations(): void {
		$prices                         = array(
			'Stripped' => '6.99',
			'Plain'    => '3.99',
			'Tinned'   => '1.00',
		);
		list( $host, $one )             = $this->family( 'Cable', 'Length', array( '1 m' => '20.00' ), 'retail' );
		list( $kit, $stripped, $plain ) = $this->family( 'Assembly', 'Ends', $prices, 'component_only' );
		$variation                      = new WC_Product_Variation( $plain );
		$variation->set_sku( 'PLAIN-ENDS' );
		$variation->set_manage_stock( true );
		$variation->set_stock_quantity( 5 );
		$variation->save();
		$group = array(
			'fieldId'   => '27',
			'required'  => true,
			'default'   => '',
			'priceType' => 'quantity_based',
			'options'   => array( array( 'None', '', 1 ), array( 'With ends', '5.00', 1 ) ),
		);
		ImportStore::put( $host, array( ImportStore::group( $group ) ) );
		$this->importer->decide( $host, array( '27' => array( Decision::base( 'None' ), Decision::one_of( 'With ends', $kit, array( $stripped, $plain ), 'loose' ) ) ) );
		$plan   = $this->importer->plan( array( $host ) )->host( $host );
		$source = $plan->source->groups[0];
		$this->assertSame( array(), $plan->problems );
		$this->assertSame( array( array( array(), 2000 ), array( array( $stripped ), 2500 ), array( array( $plain ), 2500 ) ), array_map( static fn( array $selection ): array => array( $selection['variations'], $selection['new'][0] ), $plan->prices->selections ) );
		$this->importer->approve( array( $host => $plan->digest ) );
		$this->importer->apply( array( $host ) );
		$this->assertTrue( $this->importer->activate( $host ) );

		$this->be_customer();
		$add = static function ( array $more ) use ( $host, $one, $source ): void {
			LiveCart::add( Selection::of( $host, $one, array( 'length' => '1 m' ), 2, DocumentBuilder::key( $host ) . '@1', array( DocumentBuilder::node_id( $source ) => DocumentBuilder::option_id( $source, $source->options[1] ) ) + $more, array(), array() )->canonical_json() );
		};
		// WooCommerce does this at the end of the request that saved the variations.
		WC_Product_Variable::sync( $host );
		$this->assertStringContainsString( '25.00', wp_strip_all_tags( wc_get_product( $host )->get_price_html() ), 'The price with the dearest choice is known before anybody chooses.' );

		try {
			$add( array() );
			$this->fail( 'Nobody has chosen the ends.' );
		} catch ( RuntimeException $refused ) {
			$this->assertStringContainsString( '"required"', $refused->getMessage() );
		}

		$add( array( DocumentBuilder::next_id( $source, $source->options[1] ) => DocumentBuilder::next_option_id( $source, $source->options[1], $plain ) ) );
		$this->next_request();
		$rows = array_values( LiveCart::rows() )[0];
		$this->assertSame( array( array( $one, 4000 ), array( $plain, 1000 ) ), array_map( null, array_column( $rows, 1 ), array_column( $rows, 3 ) ) );

		$item = array_values( $this->place( 'Store API' )->get_items() )[1];
		$this->assertInstanceOf( WC_Order_Item_Product::class, $item );
		$this->assertSame( array( $plain, 'PLAIN-ENDS', '10' ), array( $item->get_variation_id(), $item->get_product()->get_sku(), $item->get_total() ) );
		$this->assertSame( 3, wc_get_product( $plain )->get_stock_quantity() );
	}

	/** Somebody can build a product unpublished: its status never changes here, and publishing it needs no second step. */
	#[TestWith( array( 'draft' ) )]
	#[TestWith( array( 'private' ) )]
	public function test_a_product_that_is_not_published_goes_live_like_any_other( string $status ): void {
		$as      = static fn( string $status ): mixed => wp_update_post(
			array(
				'ID'          => 800,
				'post_status' => $status,
			)
		);
		$sku     = static fn( string $sku ): mixed => update_post_meta( 800, '_sku', $sku );
		$prepare = function (): void {
			$this->importer->approve( array( 800 => $this->importer->plan( array( 800 ) )->host( 800 )->digest ) );
			$this->importer->apply( array( 800 ) );
		};
		$known   = get_post_meta( 800, '_sku', true );
		$chosen  = static fn( int $revision ): string => ImportStore::selection( 800, 1, $revision, 1, 801, self::DESK );
		$asked   = static fn(): array => LiveCart::quotes()->quote( $chosen( 1 ) )->plan->controls ?? array();

		$as( $status );
		$sku( '' );
		$prepare();
		$this->refused( fn() => $this->importer->activate( 800 ), 'missing_sku', 'product_not_ready', 801 );
		$this->assertSame( $this->original, ImportStore::raw( 800, ImportStore::LEGACY ) );

		$sku( $known );
		$prepare();
		$as( 'publish' );
		$as( $status );
		$this->assertTrue( $this->importer->activate( 800 ), 'Its status is nothing that was approved.' );
		$this->assertSame( array( $status, null, true ), array( get_post_status( 800 ), ImportStore::raw( 800, ImportStore::LEGACY ), array() !== $asked() ) );
		$this->be_customer();
		$this->assertSame( array(), $asked(), 'Nobody else learns that it has options.' );

		$this->be_manager();
		$this->assertTrue( $this->importer->roll_back( 800 ) );
		$this->assertSame( array( $status, $this->original, array( false ) ), array( get_post_status( 800 ), ImportStore::raw( 800, ImportStore::LEGACY ), LiveCart::quotes()->need_configuration( array( array( 800, null ) ) ) ) );

		$this->importer->activate( 800 );
		$as( 'publish' );
		$this->be_customer();
		LiveCart::add( $chosen( (int) $this->stored()->published_revision ) );
		$this->next_request();
		$this->assertSame( array( 3000, 400 ), array_column( array_values( LiveCart::rows() )[0], 3 ) );
		$this->place( 'Store API' );

		$this->be_manager();
		$this->assertTrue( $this->importer->roll_back( 800 ) );
		$this->assertSame( array( 'publish', $this->original ), array( get_post_status( 800 ), ImportStore::raw( 800, ImportStore::LEGACY ) ) );
	}

	public function test_several_products_go_live_and_come_back_each_by_itself(): void {
		$parts = array();
		$hosts = array();
		$ones  = array();

		foreach ( array( 'First', 'Middle', 'Last' ) as $name ) {
			list( $host, $one ) = $this->family( $name, 'Length', array( '1 m' => '20.00' ), 'retail' );
			list( $kit, $part ) = $this->family( "$name part", 'Kind', array( 'A' => '7.00' ), 'component_only' );
			$hosts[]            = $host;
			$ones[ $host ]      = $one;
			$parts[ $host ]     = array( $kit, $part );
			ImportStore::put(
				$host,
				array(
					ImportStore::group(
						array(
							'fieldId'   => '27',
							'required'  => true,
							'default'   => '',
							'priceType' => 'quantity_based',
							'options'   => array( array( 'With it', '5.00', 1 ) ),
						)
					),
				)
			);
			$this->importer->decide( $host, array( '27' => array( Decision::part( 'With it', $kit, $part, 'loose' ) ) ) );
		}

		list( $first, $middle, $last ) = $hosts;
		$raw                           = array_map( static fn( int $id ): ?string => ImportStore::raw( $id, ImportStore::LEGACY ), $hosts );
		$many                          = new ImportMany( $this->importer );
		$states                        = fn(): array => array_map( $this->status_of( ... ), $hosts );
		$done                          = static fn(): array => array_column( ImportMany::kept()[1], 'is_done' );
		$plans                         = $this->importer->plan( $hosts )->hosts;
		$seen                          = array_column( $plans, 'digest', 'id' );
		$many->run( ImportMany::BOTH, $hosts, $hosts, $seen );
		$this->assertSame( array( HostState::APPLIED, HostState::APPLIED, HostState::APPLIED ), $states() );

		wp_update_post(
			array(
				'ID'          => $parts[ $middle ][0],
				'post_status' => 'draft',
			)
		);
		$this->assertSame( 'warning', $many->run( ImportMany::GO_LIVE, $hosts, $hosts )[0] );
		$this->assertSame( array( true, false, true ), $done() );
		$this->assertSame( $hosts, ImportMany::kept()[0], 'All of them are still ticked.' );
		$this->assertStringContainsString( 'Middle part is still a draft', ImportMany::kept()[1][ $middle ]['text'] );
		$this->assertSame( array( HostState::ACTIVE, HostState::APPLIED, HostState::ACTIVE ), $states() );
		$this->assertSame( $raw[1], ImportStore::raw( $middle, ImportStore::LEGACY ) );

		$this->be_customer();

		foreach ( array_column( $plans, 'source', 'id' ) as $host => $source ) {
			if ( $host !== $middle ) {
				$answer = array( DocumentBuilder::node_id( $source->groups[0] ) => DocumentBuilder::option_id( $source->groups[0], $source->groups[0]->options[0] ) );
				LiveCart::add( Selection::of( $host, $ones[ $host ], array( 'length' => '1 m' ), 1, DocumentBuilder::key( $host ) . '@1', $answer, array(), array() )->canonical_json() );
			}
		}

		$this->next_request();
		$this->assertSame( array( array( 2000, 500 ), array( 2000, 500 ) ), array_map( static fn( array $rows ): array => array_column( $rows, 3 ), array_values( LiveCart::rows() ) ) );

		$this->be_manager();
		$many->run( ImportMany::GO_BACK, array( $first, $last ), $hosts, carts: array( $first => 1 ) );
		$this->assertSame( array( true, false ), $done(), 'Nobody was asked about the open cart with the last one.' );
		$many->run( ImportMany::GO_BACK, array( $first, $last ), $hosts, carts: array( $last => 1 ) );
		$this->assertSame( array( true, true ), $done(), 'The first one is back already.' );
		$this->assertSame( $raw, array_map( static fn( int $id ): ?string => ImportStore::raw( $id, ImportStore::LEGACY ), $hosts ) );
	}

	/** @param string $value Empty for any. */
	private function change_ends( int $variation_id, string $value ): void {
		$variation = new WC_Product_Variation( $variation_id );
		$variation->set_attributes( array( 'ends' => $value ) );
		$variation->save();
		wp_cache_flush();
	}

	public function test_a_changed_price_reaches_the_shopper_and_explains_no_other_difference(): void {
		$field = '90000000000000027';
		$send  = function ( string $price ) use ( $field ): void {
			$options  = $this->importer->plan( array( 800 ) )->host( 800 )->source->groups[0]->options;
			$_POST    = array(
				'do'            => 'decide',
				'host'          => '800',
				'_wpnonce'      => wp_create_nonce( ImportForm::nonce( 'decide', 800 ) ),
				'seen'          => array( $field => array_map( ImportActions::seen( ... ), $options ) ),
				'use'           => array( $field => array( 'base', 'part' ) ),
				'part'          => array( $field => array( '', '#810' ) ),
				'supplied'      => array( $field => array( '', 'loose' ) ),
				'price'         => array( $field => array( '', $price ) ),
				ImportForm::END => '1',
			);
			$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification -- The test is the form.
			$this->assertNotNull( $this->capture( static fn() => do_action( 'admin_post_' . ImportForm::ACTION ) )['redirect'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- As admin-post.php does.
		};

		foreach ( array( '', '-1', '4.505', '1,234', '4.5x' ) as $bad ) {
			$send( $bad );
			$this->assertSame( array( '27:1' ), str_replace( $field, '27', array_keys( ImportActions::refused( 800 ) ) ), $bad );
		}

		$send( '4.00' );
		$this->assertSame( HostState::APPLIED, $this->status_of( 800 ), 'Nothing has changed, so the approval is still good.' );
		$send( '4.50' );
		$this->refused( fn() => $this->importer->activate( 800 ), 'stale_revision', 'not_applied' );
		$this->refused( fn() => $this->importer->apply( array( 800 ) ), 'stale_revision', 'not_approved' );

		$host = $this->importer->plan( array( 800 ) )->host( 800 );
		$this->assertSame( array( array( 400, 450 ) ), array_map( static fn( array $change ): array => array( $change['old'], $change['new'] ), $host->price_changes() ) );
		$this->assertSame( array(), $host->prices->differences );
		$this->assertGreaterThan( 0, $host->prices->changed );
		$this->importer->approve( array( 800 => $host->digest ) );
		$this->importer->apply( array( 800 ) );
		$this->importer->activate( 800 );
		$this->be_customer();
		LiveCart::add( ImportStore::selection( 800, 1, 1, 2, 801, self::DESK ) );
		$this->next_request();
		$this->assertSame( array( 6000, 900 ), array_column( array_values( LiveCart::rows() )[0], 3 ) );

		// A definition rounds each unit, and the shop rounds the line. The change of another price does not hide that.
		$this->be_manager();
		$this->importer->decide( 850, array( $field => array( Decision::base( 'Base' ), Decision::part( 'Loose', 810, null, 'loose', '4.50' ) ) ) );
		$this->assertSame( array(), $this->importer->plan( array( 850 ) )->host( 850 )->blocking() );
		update_post_meta( 850, '_price', '9.005' );
		update_post_meta( 850, '_regular_price', '9.005' );
		wp_cache_flush();
		$digest = $this->importer->plan( array( 850 ) )->host( 850 )->digest;
		$this->refused( fn() => $this->importer->approve( array( 850 => $digest ) ), 'unsupported_price_type', 'price_differs' );
	}

	public function test_carts_and_orders_from_before_and_after(): void {
		// A shopper has the lamp in the cart without any choice of the new definition.
		$this->act_as( 'customer' );
		WC()->cart->add_to_cart( 800, 1, 801, array( 'attribute_pa_mount' => 'desk' ) );
		$this->be_manager();
		$this->assertSame( 1, $this->importer->open_carts( 800 ) );
		$this->refused( fn() => $this->importer->activate( 800 ), 'cart_conflict', 'open_carts', 1 );
		$this->assertSame( $this->original, ImportStore::raw( 800, ImportStore::LEGACY ) );
		$this->assertTrue( $this->importer->activate( 800, true ) );

		// The lamp stays in the cart and cannot be paid for until the shopper has chosen.
		$this->be_customer();
		$this->assertCount( 1, WC()->cart->get_cart() );
		$this->assertSame( 'failure', $this->submit_classic_checkout( 'cod' )['result'] );
		WC()->cart->empty_cart();

		// An order, and then a cart, with the new options.
		$order = $this->buy();
		LiveCart::add( ImportStore::selection( 800, 1, 1, 2, 801, self::DESK ) );
		$this->next_request();
		$this->assertSame( array( 6000, 800 ), array_column( array_values( LiveCart::rows() )[0], 3 ) );
		$shown = $this->page( $order );
		$this->assertStringNotContainsString( 'Demo Clip', $shown, 'Shown as a choice of the lamp' );
		$this->assertStringContainsString( '34.00', $shown );

		$this->be_manager();
		$this->refused( fn() => $this->importer->roll_back( 800 ), 'cart_conflict', 'open_carts', 1 );
		$this->assertTrue( $this->importer->roll_back( 800, true ) );
		$this->assertSame( $this->original, ImportStore::raw( 800, ImportStore::LEGACY ) );

		// Nothing is charged twice: the group waits for its shopper and cannot be paid for.
		$this->be_customer();
		$groups = array_values( LiveCart::groups()->groups() );
		$this->assertCount( 1, $groups );
		$this->assertSame( GroupState::Blocked, $groups[0]->state() );
		$this->assertSame( 'failure', $this->submit_classic_checkout( 'cod' )['result'] );
		$this->assertSame( $shown, $this->page( wc_get_order( $order->get_id() ) ), 'The order reads as on its first day.' );
	}

	/** The gates of price, identity and stock for a definition that nobody wrote by hand. */
	#[DataProvider( 'channels' )]
	public function test_an_imported_definition_sells_and_gives_back_like_any_other( string $channel ): void {
		$stock = static fn(): array => array( wc_get_product( 800 )->get_stock_quantity(), wc_get_product( 810 )->get_stock_quantity() );
		$this->importer->activate( 800 );
		$this->be_customer();
		$this->assertSame( array( 5, 3 ), $stock() );

		$first  = LiveCart::add( ImportStore::selection( 800, 1, 1, 1, 801, self::DESK ) );
		$second = LiveCart::add( ImportStore::selection( 800, 0, 1, 1, 801, self::DESK ) );
		$other  = LiveCart::rows()[ $second->id ];
		$edited = ImportStore::selection( 800, 1, 1, 2, 801, self::DESK );
		$this->assertTrue( LiveCart::groups()->replace( 'request-edit', $first->id, 1, $edited, LiveCart::fingerprint( $edited, $first->id ) )->is_done() );
		$this->next_request();
		$this->assertSame( array( 6000, 800 ), array_column( LiveCart::rows()[ $first->id ], 3 ) );
		$this->assertSame( $other, LiveCart::rows()[ $second->id ] );

		$order = $this->place( $channel );
		$this->assertSame( 9800, LiveCart::minor( $order->get_subtotal() ) );
		$this->assertSame(
			array(
				800 => 3,
				810 => 2,
			),
			$this->reduced_stock( $order )
		);
		$this->assertSame( array( 2, 1 ), $stock() );

		foreach ( array( 'cancelled', 'pending', 'cancelled' ) as $status ) {
			$order->update_status( $status );
			$this->assertSame( array( 5, 3 ), $stock() );
		}
	}

	public function test_an_edited_draft_is_stored_again_after_a_new_approval(): void {
		$stored = $this->stored();
		DefinitionStore::open()->save_draft( $stored->key, $stored->lock_version, $stored->title, str_replace( 'Loose', 'Clip', $stored->draft ) );
		$this->refused( fn() => $this->importer->activate( 800 ), 'source_changed', 'draft_changed' );
		$this->assertSame( array(), $this->importer->apply( array( 800 ) ), 'The edit is not lost without a word.' );

		$this->importer->approve( array( 800 => $this->importer->plan( array( 800 ) )->host( 800 )->digest ) );
		$this->assertSame( array( 800 ), $this->importer->apply( array( 800 ) ) );
		$this->assertStringContainsString( 'Loose', $this->stored()->draft );
		$this->assertTrue( $this->importer->activate( 800 ) );
	}

	/**
	 * @return array<string, array{Closure(Importer): mixed, string, string}> What happens before the switch, code and reason.
	 */
	public static function obstacles(): array {
		return array(
			'other dropdowns'                        => array( static fn() => ImportStore::put( 800, array( ImportStore::group( Vectors::get( 'V21' )->legacy['groups'][0] ) ) ), 'source_changed', 'changed_since_approval' ),
			'one more value'                         => array( static fn() => add_post_meta( 800, ImportStore::LEGACY, array( array( 'id' => 1 ) ) ), 'source_changed', 'changed_since_approval' ),
			'an unknown scope'                       => array( static fn( Importer $importer ) => $importer->declare_scope( 'unknown' ), 'source_changed', 'changed_since_approval' ),
			'a group for all products'               => array( static fn() => self::global_group(), 'source_changed', 'changed_since_approval' ),
			'an edited draft'                        => array(
				static function (): void {
					$stored = DefinitionStore::open()->find( DocumentBuilder::key( 800 ) );
					DefinitionStore::open()->save_draft( $stored->key, $stored->lock_version, $stored->title, str_replace( 'Loose', 'Clip', $stored->draft ) );
				},
				'source_changed',
				'draft_changed',
			),
			'a definition in the trash'              => array(
				static function (): void {
					$stored = DefinitionStore::open()->find( DocumentBuilder::key( 800 ) );
					DefinitionStore::open()->trash( $stored->key, $stored->lock_version );
				},
				'stale_revision',
				'definition_trashed',
			),
			'a part that is not for sale'            => array(
				static function (): void {
					$product = wc_get_product( 810 );
					$product->set_status( 'draft' );
					$product->save();
				},
				'product_unavailable',
				'product_not_ready',
			),
			'a part that is not approved'            => array( static fn() => update_post_meta( 810, '_cwchoice_sales_mode', 'retail' ), 'not_a_component', 'product_not_ready' ),
			'another plugin that serves them anyway' => array( static fn() => add_filter( 'get_post_metadata', static fn( mixed $value, int $id, string $key ): mixed => 800 === $id && ImportStore::LEGACY === $key ? array( array( array( 'id' => 1 ) ) ) : $value, 10, 3 ), 'owner_conflict', 'still_served' ),
			'somebody undoes the row'                => array( static fn() => add_filter( 'query', static fn( string $sql ): string => str_starts_with( $sql, 'UPDATE' ) && str_contains( $sql, "SET meta_key = '_cwchoice_import_backup'" ) ? 'UPDATE ' . $GLOBALS['wpdb']->postmeta . ' SET meta_key = meta_key WHERE 1 = 0' : $sql ), StorageFailure::class, '' ),
		);
	}

	/** @param Closure(Importer): mixed $change */
	#[DataProvider( 'obstacles' )]
	public function test_a_switch_that_is_not_certain_does_not_happen( Closure $change, string $code, string $reason ): void {
		$change( $this->importer );
		$legacy     = $this->rows( ImportStore::LEGACY );
		$definition = $this->definition();

		try {
			$this->importer->activate( 800 );
			$this->fail( 'It happened.' );
		} catch ( ImportRefused $refused ) {
			$this->assertSame( array( $code, $reason ), array( $refused->problems[0]->error->value, $refused->problems[0]->reason ) );
		} catch ( StorageFailure $failure ) {
			$this->assertSame( $code, $failure::class );
		}

		$this->assertSame( array( $legacy, array() ), array( $this->rows( ImportStore::LEGACY ), $this->rows( ImportStore::BACKUP ) ) );
		$this->assertSame( $definition, $this->definition(), 'Neither the draft nor the status has changed.' );
		$this->assertNull( $this->importer->states( array( 800 ) )[800]->record->pending );
		$this->assertSame( array( false ), LiveCart::quotes()->need_configuration( array( array( 800, null ) ) ) );
	}

	public function test_a_group_for_many_products_that_applies_stops_the_switch(): void {
		self::global_group();
		$this->importer->declare_scope( 'supplied' );
		$this->importer->approve( array( 800 => $this->importer->plan( array( 800 ) )->host( 800 )->digest ) );
		$this->importer->apply( array( 800 ) );
		$this->refused( fn() => $this->importer->activate( 800 ), 'owner_conflict', 'global_group' );

		$this->importer->declare_scope( 'unknown' );
		$this->importer->approve( array( 800 => $this->importer->plan( array( 800 ) )->host( 800 )->digest ) );
		$this->importer->apply( array( 800 ) );
		$this->refused( fn() => $this->importer->activate( 800 ), 'owner_conflict', 'scope_unknown' );
	}

	public function test_what_happens_between_the_switch_and_the_way_back(): void {
		$this->importer->activate( 800 );

		// Another plugin saves its empty list. That is no owner, and makes room on the way back.
		add_post_meta( 800, ImportStore::LEGACY, array() );
		$this->assertSame( HostState::ACTIVE, $this->status_of( 800 ) );

		// It saves a dropdown: two owners, which only a person can sort out.
		$group = array( ImportStore::group( Vectors::get( 'V21' )->legacy['groups'][0] ) );
		add_post_meta( 800, ImportStore::LEGACY, $group );
		$this->assertSame( HostState::CONFLICT, $this->status_of( 800 ) );
		$this->refused( fn() => $this->importer->roll_back( 800 ), 'owner_conflict', 'dropdowns_again' );
		$this->refused( fn() => $this->importer->activate( 800 ), 'owner_conflict', 'dropdowns_again' );
		delete_post_meta( 800, ImportStore::LEGACY, $group );

		// The backup is not what was put aside.
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->postmeta, array( 'meta_value' => 'a:0:{}' ), array( 'meta_key' => ImportStore::BACKUP ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		$this->refused( fn() => $this->importer->roll_back( 800 ), 'source_changed', 'backup_changed' );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->postmeta, array( 'meta_value' => $this->original ), array( 'meta_key' => ImportStore::BACKUP ) ); // phpcs:ignore WordPress.DB.SlowDBQuery

		// The definition is for another product too, and has unpublished work.
		$definitions = DefinitionStore::open();
		$stored      = $this->stored();
		$draft       = json_decode( $stored->draft );

		$draft->targets->include[] = (object) array( 'productId' => 850 );
		$stored                    = $definitions->save_draft( $stored->key, $stored->lock_version, $stored->title, (string) wp_json_encode( $draft ) );
		$stored                    = $definitions->publish( $stored->key, $stored->lock_version, 1 );
		$this->refused( fn() => $this->importer->roll_back( 800 ), 'owner_conflict', 'other_products' );
		$definitions->rollback( $stored->key, $stored->lock_version, 2, 1 );
		$stored = $this->stored();
		$definitions->save_draft( $stored->key, $stored->lock_version, 'New title', str_replace( 'Loose', 'Work in progress', $stored->draft ) );

		// The part is gone, which must not keep the shop from going back.
		wp_trash_post( 810 );
		$this->assertTrue( $this->importer->roll_back( 800 ) );
		$this->assertSame( array( $this->original ), array_column( $this->rows( ImportStore::LEGACY ), 'meta_value' ) );
		$stored = $this->stored();
		$this->assertSame( array( 'New title', DefinitionStatus::Paused, true ), array( $stored->title, $stored->status, str_contains( $stored->draft, 'Work in progress' ) ) );
	}

	public function test_a_paused_definition_and_a_removed_one_do_not_block_the_way_back(): void {
		$this->importer->activate( 800 );
		$stored = $this->stored();
		DefinitionStore::open()->pause( $stored->key, $stored->lock_version );
		$this->assertSame( HostState::PAUSED, $this->status_of( 800 ) );
		$this->refused( fn() => $this->importer->activate( 800 ), 'stale_revision', 'paused' );
		$this->assertTrue( $this->importer->roll_back( 800 ) );
		$this->assertSame( $this->original, ImportStore::raw( 800, ImportStore::LEGACY ) );
	}

	/** Whoever resumes the definition expects the choices of the other product back. */
	public function test_the_way_back_takes_nothing_from_other_products(): void {
		$this->importer->activate( 800 );
		$definitions = DefinitionStore::open();
		$stored      = $this->stored();
		$draft       = json_decode( $stored->draft );
		$targets     = static fn( string $json ): array => array_column( json_decode( $json, true )['targets']['include'], 'productId' );

		$draft->targets->include[] = (object) array( 'productId' => 850 );

		$stored = $definitions->save_draft( $stored->key, $stored->lock_version, $stored->title, (string) wp_json_encode( $draft ) );
		$stored = $definitions->publish( $stored->key, $stored->lock_version, 1 );
		$stored = $definitions->pause( $stored->key, $stored->lock_version );
		$this->refused( fn() => $this->importer->roll_back( 800 ), 'owner_conflict', 'other_products' );
		$this->assertEquals( $stored, $this->stored() );

		// In force it is for one product again, and the draft still names both.
		$stored = $definitions->rollback( $stored->key, $stored->lock_version, 2, 1 );
		$definitions->pause( $stored->key, $stored->lock_version );
		$this->assertTrue( $this->importer->roll_back( 800 ) );
		$this->assertSame( array( 850 ), $targets( $this->stored()->draft ) );
	}

	/**
	 * @return array<string, array{string, bool, bool, string, bool}> What was under way, whether the definition and the
	 *         old dropdowns are in force, where it ends, and who sells the options then.
	 */
	public static function interruptions(): array {
		return array(
			'before the switch did anything'    => array( 'activate', false, true, HostState::APPLIED, false ),
			'published and not put aside'       => array( 'activate', true, true, HostState::APPLIED, false ),
			'done, and only the note was lost'  => array( 'activate', true, false, HostState::ACTIVE, true ),
			'before the way back did anything'  => array( 'roll_back', true, false, HostState::ACTIVE, true ),
			'out of force and not brought back' => array( 'roll_back', false, false, HostState::APPLIED, false ),
			'both in force on the way back'     => array( 'roll_back', true, true, HostState::APPLIED, false ),
		);
	}

	/** A transaction rules most of these out. A connection that is lost and opened again silently does not. */
	#[DataProvider( 'interruptions' )]
	public function test_every_half_of_a_switch_is_settled( string $pending, bool $is_published, bool $has_legacy, string $status, bool $is_sold ): void {
		if ( $is_published || ! $has_legacy ) {
			$this->importer->activate( 800 );
		}

		if ( ! $is_published && ! $has_legacy ) {
			$stored = $this->stored();
			DefinitionStore::open()->pause( $stored->key, $stored->lock_version );
		}

		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->postmeta, array( 'meta_key' => $has_legacy ? ImportStore::LEGACY : ImportStore::BACKUP ), array( 'meta_value' => $this->original ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		$record = $this->importer->states( array( 800 ) )[800]->record;
		( new Records( DefinitionStore::database(), DefinitionStore::open() ) )->write( $record->with( null, array( 'pending' => $pending ) + ( $has_legacy ? array( 'active' => null ) : array() ) ) );
		$this->assertSame( HostState::UNFINISHED, $this->status_of( 800 ) );

		// As the scheduled action does it, a minute later and without a user.
		Switchover::schedule( 800 );
		$this->fix_clock( '+2 minutes' );
		wp_set_current_user( 0 );
		do_action( Switchover::SETTLE, 800 );

		$this->assertSame( $status, $this->status_of( 800 ) );
		$this->assertSame( array( $is_sold ), LiveCart::quotes()->need_configuration( array( array( 800, null ) ) ) );
		$this->assertSame( $is_sold ? array( null, $this->original ) : array( $this->original, null ), array( ImportStore::raw( 800, ImportStore::LEGACY ), ImportStore::raw( 800, ImportStore::BACKUP ) ) );

		// Again, and nothing more happens.
		$before = ImportStore::raw( 800, Records::META );
		do_action( Switchover::SETTLE, 800 );
		$this->assertSame( $before, ImportStore::raw( 800, Records::META ) );
	}

	public function test_every_switch_is_looked_at_again_later(): void {
		$this->importer->activate( 800 );
		$this->assertNotFalse( as_next_scheduled_action( Switchover::SETTLE, array( 800 ) ) );
	}

	public function test_a_copy_of_a_product_is_not_an_imported_product(): void {
		$this->importer->activate( 800 );
		require_once WC()->plugin_path() . '/includes/admin/class-wc-admin-duplicate-product.php';
		$copy = ( new \WC_Admin_Duplicate_Product() )->product_duplicate( wc_get_product( 800 ) )->get_id();

		$this->assertSame( array( null, null ), array( ImportStore::raw( $copy, ImportStore::BACKUP ), ImportStore::raw( $copy, Records::META ) ) );

		// A copy that another tool made with all metadata does not count as switched by this record either.
		$record = HostRecord::from_json( $copy, ImportStore::raw( 800, Records::META ) );
		$this->assertNull( $record->active );
	}

	public function test_a_product_of_a_file_without_old_dropdowns_can_be_switched_and_taken_back(): void {
		$text = ImportStore::raw( 850, ImportStore::LEGACY );
		delete_post_meta( 850, ImportStore::LEGACY );
		$this->importer->use_file( 'products.csv', "ID,SKU,Meta: _product_addons\n850,DEMO-MAT,\"" . str_replace( '"', '""', (string) $text ) . "\"\n" );
		$this->importer->approve( array( 850 => $this->importer->plan()->host( 850 )->digest ) );
		$this->importer->apply( array( 850 ) );

		$this->assertTrue( $this->importer->activate( 850 ) );
		$this->assertSame( HostState::ACTIVE, $this->status_of( 850 ) );
		$this->assertTrue( $this->importer->roll_back( 850 ) );
		$this->assertSame( array( HostState::APPLIED, null, null ), array( $this->status_of( 850 ), ImportStore::raw( 850, ImportStore::LEGACY ), ImportStore::raw( 850, ImportStore::BACKUP ) ) );
	}

	/** Another browser works on the store while the shopper's session waits in the database. */
	private function be_manager(): void {
		$this->next_request();
		wp_set_current_user( (int) username_exists( 'manager' ) );
	}

	private function be_customer(): void {
		wp_set_current_user( (int) username_exists( 'customer' ) );
		$this->next_request();
	}

	private function buy(): WC_Order {
		LiveCart::add( ImportStore::selection( 800, 1, 1, 1, 801, self::DESK ) );
		$this->next_request();
		$this->assertSame( 'success', $this->submit_classic_checkout( 'cod' )['result'] );
		$this->next_request();

		return $this->placed_orders()[0];
	}

	private function page( WC_Order $order ): string {
		ob_start();
		wc_get_template(
			'order/order-details.php',
			array(
				'order_id'       => $order->get_id(),
				'show_downloads' => false,
			)
		);

		return (string) ob_get_clean();
	}

	private function status_of( int $id ): string {
		return $this->importer->states( array( $id ) )[ $id ]->status();
	}

	private function stored(): \Casoware\CustomChoices\Storage\StoredDefinition {
		return DefinitionStore::open()->find( DocumentBuilder::key( 800 ) );
	}

	/** @return array<mixed> */
	private function definition(): array {
		$stored = $this->stored();

		return array( $stored->status, $stored->draft, $stored->published_revision, $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}cwchoice_revisions" ) );
	}

	/** @return array<string, string> */
	private function row(): array {
		return $this->rows( ImportStore::LEGACY )[0];
	}

	/** @return list<array<string, string>> */
	private function rows( string $key ): array {
		return $GLOBALS['wpdb']->get_results( $GLOBALS['wpdb']->prepare( "SELECT meta_id, HEX(meta_value) AS hex, meta_value FROM {$GLOBALS['wpdb']->postmeta} WHERE post_id = 800 AND meta_key = %s ORDER BY meta_id", $key ), ARRAY_A );
	}

	private function refused( Closure $work, string $code, string $reason, ?int $number = null ): void {
		try {
			$work();
			$this->fail( 'It was not refused.' );
		} catch ( ImportRefused $refused ) {
			$this->assertSame( array( $code, $reason, $number ), array( $refused->problems[0]->error->value, $refused->problems[0]->reason, $refused->problems[0]->number ) );
		}
	}

	private static function global_group(): void {
		$GLOBALS['wpdb']->insert(
			$GLOBALS['wpdb']->posts,
			array(
				'post_type'   => 'global_product_addon',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $GLOBALS['wpdb']->insert_id, '_all_products', '1' );
	}
}
