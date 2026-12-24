<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Engine;

use Casoware\CustomChoices\Engine\Catalog\Backorders;
use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use Casoware\CustomChoices\Engine\Catalog\StockPool;
use Casoware\CustomChoices\Engine\Catalog\StockStatus;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\Plan\ControlView;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Engine\Validation\NodeKinds;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Casoware\CustomChoices\Tests\Unit\Support\RatingType;
use Casoware\CustomChoices\Tests\Unit\Support\Workbench;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which problems are reported and in which order, and what rules, sales policies and stock do that no vector covers.
 */
final class EvaluatorTest extends TestCase {
	private const NO_CHOICES = '{"op": "replace", "path": "/choices", "value": []}';

	/**
	 * Every problem of the earlier phases is repaired in the next step.
	 */
	public function test_the_first_phase_with_problems_reports_all_of_them(): void {
		$stale   = '{"op": "replace", "path": "/definitionRevision", "value": "cable@6"}';
		$ghost   = '{"op": "add", "path": "/answers/ghost", "value": "x"}';
		$no_end  = '{"op": "replace", "path": "/answers", "value": {"sleeve": true, "label": "much too long for a label"}}';
		$twenty  = '{"op": "replace", "path": "/choices/0/units", "value": 20}';
		$catalog = array(
			300 => array(
				'status' => 'outofstock',
				'stock'  => 0,
			),
			600 => array( 'salesMode' => 'retail' ),
			601 => array( 'stock' => 1 ),
			602 => array( 'active' => null ),
		);
		$codes   = static fn( string ...$selection ): array => Workbench::codes( Workbench::plan( 'C01', selection: '[' . implode( ',', $selection ) . ']', catalog: $catalog ) );

		$this->assertSame( array( 'unknown_node answers/ghost' ), $codes( $no_end, $ghost, $twenty ) );
		$this->assertSame( array( 'stale_revision definitionRevision' ), $codes( $stale, $no_end, $ghost, $twenty ) );
		$this->assertSame( array( 'required length', 'too_long label' ), $codes( $no_end, $twenty ) );
		$this->assertSame( array( 'quantity_range offer' ), $codes( $twenty ) );
		$this->assertSame( array( 'not_a_component length', 'missing_price setup', 'insufficient_stock sleeve', 'insufficient_stock offer' ), $codes() );
	}

	public function test_a_stale_revision_names_the_one_in_force(): void {
		$plan = Workbench::plan( 'C01', selection: '[{"op": "replace", "path": "/definitionRevision", "value": "cable@6"}]' );

		$this->assertSame( array( 'cable@7' ), $plan->issues[0]->allowed );
	}

	/**
	 * @param list<string> $codes
	 */
	#[DataProvider( 'conditions' )]
	public function test_conditions_and_effects( string $rule, array $codes, string $selection = '[]', ?PriceContext $prices = null ): void {
		$plan = Workbench::plan( 'C01', '[{"op": "add", "path": "/rules/-", "value": {"id": "test", "reason": "Because.", ' . $rule . '}}]', $selection, prices: $prices );

		$this->assertSame( $codes, Workbench::codes( $plan ) );
	}

	/**
	 * @return array<string, array{string, list<string>, 2?: string, 3?: PriceContext}>
	 */
	public static function conditions(): array {
		$refused = array( 'inactive_answer label' );
		$hide    = '"then": [{"hide": {"field": "label"}}]';
		$when    = static fn( string $condition ): string => "\"when\": $condition, $hide";
		$none    = '[{"op": "replace", "path": "/answers", "value": {"length": "long", "label": "BENCH"}}]';
		$roles   = static fn( string ...$roles ): PriceContext => new PriceContext( 'USD', 2, roles: array_values( $roles ) );

		return array(
			'an equal answer'                     => array( $when( '{"eq": [{"field": "length"}, "long"]}' ), $refused ),
			'another answer'                      => array( $when( '{"eq": [{"field": "length"}, "standard"]}' ), array() ),
			'not equal'                           => array( $when( '{"ne": [{"field": "length"}, "standard"]}' ), $refused ),
			'a missing answer is not unequal'     => array( $when( '{"ne": [{"field": "sleeve"}, true]}' ), array(), $none ),
			'a missing answer is only unset'      => array( $when( '{"isUnset": {"field": "sleeve"}}' ), $refused, $none ),
			'off is an answer'                    => array( $when( '{"eq": [{"field": "sleeve"}, false]}' ), $refused, '[{"op": "replace", "path": "/answers/sleeve", "value": false}]' ),
			'all'                                 => array( $when( '{"all": [{"isSet": {"field": "sleeve"}}, {"gte": [{"host": "quantity"}, 3]}]}' ), array() ),
			'any'                                 => array( $when( '{"any": [{"isUnset": {"field": "sleeve"}}, {"gte": [{"host": "quantity"}, 2]}]}' ), $refused ),
			'an attribute of the host'            => array( $when( '{"eq": [{"attribute": "pa_finish"}, "black"]}' ), $refused ),
			'the number of chosen products'       => array( $when( '{"gt": [{"count": "offer"}, 0]}' ), $refused ),
			'a role of the customer'              => array( $when( '{"eq": [{"customer": "role"}, "wholesale"]}' ), $refused, '[]', $roles( 'customer', 'wholesale' ) ),
			'a role that the customer lacks'      => array( $when( '{"ne": [{"customer": "role"}, "wholesale"]}' ), array(), '[]', $roles( 'customer', 'wholesale' ) ),
			'the last day of a period'            => array( $when( '{"between": {"from": "2026-12-01", "to": "2026-12-24"}}' ), $refused ),
			'the day after a period'              => array( $when( '{"between": {"from": "2026-12-01", "to": "2026-12-23"}}' ), array() ),
			'a disabled control'                  => array( '"when": {"isSet": {"field": "length"}}, "then": [{"disable": {"field": "sleeve"}}]', array( 'inactive_answer sleeve' ) ),
			'a hidden slot'                       => array( '"when": {"isSet": {"field": "length"}}, "then": [{"hide": {"slot": "offer"}}]', array( 'inactive_answer offer' ) ),
			'a required control'                  => array( '"when": {"isSet": {"field": "length"}}, "then": [{"require": {"field": "sleeve"}}]', array( 'required sleeve' ), $none ),
			'a required slot'                     => array( '"when": {"isSet": {"field": "length"}}, "then": [{"require": {"slot": "offer"}}]', array( 'required offer' ), '[' . self::NO_CHOICES . ']' ),
			'an excluded product'                 => array( '"when": {"isSet": {"field": "length"}}, "then": [{"exclude": {"slot": "offer", "products": [300]}}]', array( 'incompatible_choice offer' ) ),
			'narrower units'                      => array( '"when": {"isSet": {"field": "length"}}, "then": [{"units": {"slot": "offer", "max": 1}}]', array( 'quantity_range offer' ), '[{"op": "replace", "path": "/choices/0/units", "value": 2}]' ),
			'units cannot be made wider'          => array( '"when": {"isSet": {"field": "length"}}, "then": [{"units": {"slot": "offer", "max": 9}}]', array( 'quantity_range offer' ), '[{"op": "replace", "path": "/choices/0/units", "value": 3}]' ),
			'prohibition wins over permission'    => array( '"when": {"isSet": {"field": "length"}}, "then": [{"allowOnly": {"slot": "offer", "products": [300]}}, {"exclude": {"slot": "offer", "products": [300]}}]', array( 'incompatible_choice offer' ) ),
			'required without anything to choose' => array( '"when": {"isSet": {"field": "length"}}, "then": [{"require": {"slot": "offer"}}, {"exclude": {"slot": "offer", "products": [300]}}]', array( 'no_valid_choice offer' ), '[' . self::NO_CHOICES . ']' ),
		);
	}

	/**
	 * A hidden answer cannot make another rule hold, whatever the order of the rules.
	 */
	public function test_rules_follow_their_dependencies(): void {
		$rules = array(
			'{"id": "b", "when": {"eq": [{"field": "sleeve"}, true]}, "then": [{"require": {"field": "label"}}]}',
			'{"id": "a", "when": {"eq": [{"field": "length"}, "standard"]}, "then": [{"hide": {"field": "sleeve"}}]}',
		);

		foreach ( array( $rules, array_reverse( $rules ) ) as $order ) {
			$plan = Workbench::plan( 'C01', '[{"op": "replace", "path": "/rules", "value": [' . implode( ',', $order ) . ']}]', '[{"op": "replace", "path": "/answers", "value": {"length": "standard", "sleeve": true}}]' );
			$this->assertSame( array( 'inactive_answer sleeve' ), Workbench::codes( $plan ) );
			$this->assertFalse( self::controls( $plan->controls )['label']->required );
		}
	}

	public function test_the_form_gets_its_controls_and_reasons_with_or_without_problems(): void {
		$rule = '[{"op": "add", "path": "/rules/-", "value": {"id": "r", "reason": "Not in this length.", "when": {"eq": [{"field": "length"}, "long"]}, "then": [{"disable": {"field": "sleeve"}}, {"hide": {"field": "label"}}, {"exclude": {"slot": "offer", "products": [300]}}]}}]';
		$plan = Workbench::plan( 'C01', $rule );
		$form = self::controls( $plan->controls );

		$this->assertFalse( $plan->is_valid() );
		$this->assertSame( array( 'length', 'sleeve', 'label', 'offer' ), array_keys( $form ) );
		$this->assertSame( array( true, false, 'Not in this length.' ), array( $form['sleeve']->visible, $form['sleeve']->enabled, $form['sleeve']->reason ) );
		$this->assertSame( array( false, array() ), array( $form['label']->visible, $form['label']->details ) );
		$this->assertStringNotContainsString( 'Label text', (string) json_encode( $plan->form() ) );
		$this->assertStringContainsString( 'Not in this length.', (string) json_encode( $form['offer']->to_array() ) );
	}

	/** The server can say why an answer is gone; the shopper's form does not learn that something is hidden. */
	public function test_the_reason_for_what_a_rule_hides_stays_on_the_server(): void {
		$rule  = static fn( string $id, string $reason, string $then ): string => '{"op": "add", "path": "/rules/-", "value": {"id": "' . $id . '", "reason": "' . $reason . '", "when": {"isSet": {"host": "quantity"}}, "then": [' . $then . ']}}';
		$rules = array(
			$rule( 'a', 'First reason.', '{"hide": {"field": "sleeve"}}, {"hide": {"field": "color", "option": "red"}}, {"hide": {"field": "color", "option": "old"}}' ),
			$rule( 'b', 'Second reason.', '{"hide": {"field": "sleeve"}}, {"disable": {"field": "sleeve"}}, {"hide": {"field": "color", "option": "red"}}, {"hide": {"field": "gone"}}, {"disable": {"field": "color", "option": "blue"}}' ),
		);
		$color = '"kind": "field", "type": "radio", "label": "Color", "options": [{"id": "red", "label": "Red", "outcome": "none"}, {"id": "blue", "label": "Blue", "outcome": "none"}, {"id": "old", "label": "Old", "outcome": "none", "visible": false}]';
		$nodes = '{"op": "add", "path": "/nodes/-", "value": {"id": "color", ' . $color . '}}, {"op": "add", "path": "/nodes/-", "value": {"id": "gone", "visible": false, ' . $color . '}}';
		$only  = '[{"op": "replace", "path": "/answers", "value": {"length": "long"}}]';
		$plan  = Workbench::plan( 'C01', "[$nodes, " . implode( ', ', $rules ) . ']', $only );
		$form  = self::controls( $plan->controls );

		$this->assertSame( array(), Workbench::codes( $plan ) );
		$this->assertSame( array( false, 'First reason.' ), array( $form['sleeve']->visible, $form['sleeve']->reason ) );
		$this->assertSame( array( 'red' => 'First reason.' ), $form['color']->hidden_options );
		$this->assertSame( array( false, '', array() ), array( $form['gone']->visible, $form['gone']->reason, $form['gone']->hidden_options ) );
		$this->assertStringNotContainsString( 'First reason.', $plan->canonical_json() );
		$this->assertSame( array( 'path', 'node', 'kind', 'type', 'visible' ), array_keys( $form['sleeve']->to_array() ) );
		$this->assertStringContainsString( 'Second reason.', (string) json_encode( $plan->form() ), 'A disabled option says why.' );

		$form = self::controls( Workbench::plan( 'C01', "[$nodes, " . implode( ', ', array_reverse( $rules ) ) . ']', $only )->controls );
		$this->assertSame( array( 'Second reason.', array( 'red' => 'Second reason.' ) ), array( $form['sleeve']->reason, $form['color']->hidden_options ) );
	}

	public function test_the_form_gets_colors_and_pictures(): void {
		$nodes = '[
			{"op": "add", "path": "/nodes/-", "value": {"id": "photo", "kind": "display", "type": "image", "label": "The cable, coiled", "imageId": 41}},
			{"op": "add", "path": "/nodes/-", "value": {"id": "title", "kind": "display", "type": "heading", "label": "Colors", "content": "Pick one"}},
			{"op": "add", "path": "/nodes/-", "value": {"id": "jacket", "kind": "field", "type": "swatch", "label": "Jacket", "options": [
				{"id": "copper", "label": "Copper", "outcome": "none", "color": "#c08040"}, {"id": "braid", "label": "Braid", "outcome": "none", "imageId": 42},
				{"id": "both", "label": "Both", "outcome": "none", "color": "#000000", "imageId": 43}, {"id": "plain", "label": "Plain", "outcome": "none"}]}}]';
		$plan  = Workbench::plan( 'C01', $nodes );
		$form  = self::controls( $plan->controls );

		$this->assertSame( array(), Workbench::codes( $plan ) );
		$this->assertSame(
			array(
				'content' => '',
				'imageId' => 41,
			),
			$form['photo']->details
		);
		$this->assertSame( array( 'content' => 'Pick one' ), $form['title']->details );
		$this->assertSame( array( '#c08040', null, '#000000', null ), array_column( $form['jacket']->details['options'], 'color' ) );
		$this->assertSame( array( null, 42, 43, null ), array_column( $form['jacket']->details['options'], 'imageId' ) );
	}

	/**
	 * Policy modes on the host and on a component.
	 */
	#[DataProvider( 'policies' )]
	public function test_sales_policies( SalesMode $mode, string $host, string $component ): void {
		$codes = static fn( int $id ): string => Workbench::codes( Workbench::plan( 'C05', products: array( $id => array( 'sales_mode' => $mode ) ) ) )[0] ?? '';

		$this->assertSame( $host, $codes( 100 ) );
		$this->assertSame( $component, Workbench::codes( Workbench::plan( 'C01', products: array( 300 => array( 'sales_mode' => $mode ) ) ) )[0] ?? '' );
	}

	/**
	 * @return array<string, array{SalesMode, string, string}>
	 */
	public static function policies(): array {
		return array(
			'retail'         => array( SalesMode::Retail, '', 'not_a_component offer' ),
			'component only' => array( SalesMode::ComponentOnly, 'component_only host', '' ),
			'both'           => array( SalesMode::Both, '', '' ),
			'disabled'       => array( SalesMode::Disabled, 'not_for_sale host', 'not_a_component offer' ),
		);
	}

	public function test_unpublished_and_unpurchasable_products_are_unavailable(): void {
		$codes = static fn( int $id, string $property ): array => Workbench::codes( Workbench::plan( 'C01', products: array( $id => array( $property => false ) ) ) );

		$this->assertSame( array( 'product_unavailable offer' ), $codes( 300, 'published' ) );
		$this->assertSame( array( 'product_unavailable offer' ), $codes( 300, 'purchasable' ) );
		$this->assertSame( array( 'product_unavailable host' ), $codes( 101, 'purchasable' ) );
		$this->assertSame( array( 'product_unavailable host' ), $codes( 100, 'published' ), 'A variation needs its parent' );
	}

	/** Two products with one SKU: neither is what the SKU says, and the family SKU does not repair it. */
	public function test_a_sku_that_is_used_twice_names_nothing(): void {
		$shared = array( 'is_sku_unique' => false );

		$this->assertSame( array( 'missing_sku offer' ), Workbench::codes( Workbench::plan( 'C01', products: array( 300 => $shared ) ) ) );
		$this->assertSame( array( 'missing_sku host' ), Workbench::codes( Workbench::plan( 'C01', products: array( 101 => $shared + array( 'own_sku' => 'TWICE' ) ) ) ) );
		$this->assertSame( array(), Workbench::codes( Workbench::plan( 'C01', products: array( 100 => $shared ) ) ), 'A variation with its own SKU does not use the one of its family' );
		$this->assertSame( array( 'missing_sku host' ), Workbench::codes( Workbench::plan( 'C01', products: array( 100 => $shared, 101 => array( 'own_sku' => '' ) ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short.
	}

	/**
	 * @param list<string>          $codes
	 * @param array<string, mixed>  $product
	 */
	#[DataProvider( 'stock' )]
	public function test_stock_of_the_adapter( array $codes, ?StockPool $pool = null, array $product = array(), int $demand = 0, int $units = 0, ?int $remaining = null, bool $backordered = false ): void {
		$plan = Workbench::plan( 'C01', products: array( 300 => $product ), pools: null === $pool ? array() : array( 300 => $pool ), demand: array( 300 => $demand ), units: array( 300 => $units ) );

		$this->assertSame( $codes, Workbench::codes( $plan ) );
		$this->assertSame( $remaining, $plan->issues[0]->remaining ?? null );
		$this->assertSame( $backordered, $plan->line( 'offer' )->backordered ?? false );
	}

	/**
	 * @return array<string, array<int|string, mixed>>
	 */
	public static function stock(): array {
		$tracked = static fn( int $quantity, Backorders $backorders = Backorders::No ): StockPool => new StockPool( 300, $quantity, $backorders );
		$manual  = static fn( StockStatus $status ): array => array(
			'stock_owner_id' => null,
			'stock_status'   => $status,
		);

		return array(
			'the last unit'                        => array(
				array(),
				$tracked( 4 ),
				'demand' => 3,
			),
			'the cart has the last unit'           => array(
				array( 'insufficient_stock offer' ),
				$tracked( 3 ),
				'demand'    => 3,
				'remaining' => 0,
			),
			'the balance is below zero'            => array(
				array( 'insufficient_stock offer' ),
				$tracked( -2 ),
				'remaining' => 0,
			),
			'backorders are allowed'               => array( array(), $tracked( 0, Backorders::Yes ) ),
			'backorders are allowed with a notice' => array(
				array(),
				$tracked( 0, Backorders::Notify ),
				'backordered' => true,
			),
			'nothing is on backorder yet'          => array( array(), $tracked( 1, Backorders::Notify ) ),
			'called sold out with a balance'       => array( array( 'out_of_stock offer' ), $tracked( 8 ), array( 'stock_status' => StockStatus::OutOfStock ) ),
			'untracked and sold out'               => array( array( 'out_of_stock offer' ), null, $manual( StockStatus::OutOfStock ) ),
			'untracked ignores the balance'        => array( array(), $tracked( 0 ), $manual( StockStatus::InStock ) ),
			'untracked on backorder'               => array(
				array(),
				null,
				$manual( StockStatus::OnBackorder ),
				'backordered' => true,
			),
			'sold individually'                    => array( array(), null, array( 'sold_individually' => true ) ),
			'sold individually, in the cart'       => array(
				array( 'quantity_range offer' ),
				null,
				array( 'sold_individually' => true ),
				'units'     => 1,
				'remaining' => 0,
			),
		);
	}

	public function test_a_host_that_is_sold_individually_is_bought_once(): void {
		$this->assertSame( array( 'quantity_range host' ), Workbench::codes( Workbench::plan( 'C01', products: array( 101 => array( 'sold_individually' => true ) ) ) ) );
	}

	/**
	 * Private answers and SKUs stay on the server.
	 */
	public function test_public_data_leaves_out_what_is_private(): void {
		$plan   = Workbench::plan( 'C01', '[{"op": "add", "path": "/nodes/2/privacy", "value": "private"}]' );
		$public = (string) json_encode( array( $plan->quote(), $plan->public_answers() ) );

		$this->assertTrue( $plan->is_valid() );
		$this->assertStringNotContainsString( 'BENCH', $public );
		$this->assertStringContainsString( 'BENCH', $plan->canonical_json() );
		$this->assertStringContainsString( 'BENCH', (string) json_encode( Workbench::plan( 'C01' )->public_answers() ) );

		foreach ( array( 'CAB-BLK', 'ADAPTER', 'elsewhere', 'available"' ) as $internal ) {
			$this->assertStringNotContainsString( $internal, $public );
		}

		$form = static fn( bool $is_published ): string => (string) json_encode( Workbench::plan( 'C01', products: array( 300 => array( 'published' => $is_published ) ) )->form() );
		$this->assertStringNotContainsString( 'ADAPTER', $form( true ) );
		$this->assertStringContainsString( 'Product 300', $form( true ) );
		$this->assertStringNotContainsString( 'Product 300', $form( false ), 'A draft is nobody\'s business' );
	}

	public function test_too_many_lines_are_refused(): void {
		$binding  = '{"role": "r%d", "productId": 604, "units": {"per": "group", "count": 1}, "price": {"mode": "catalog"}, "fulfillment": "virtual"}';
		$bindings = static fn( int $count ): string => implode( ',', array_map( static fn( int $number ): string => sprintf( $binding, $number ), range( 1, $count ) ) );
		$plan     = static fn( int $count ): array => Workbench::codes( Workbench::plan( 'C01', '[{"op": "replace", "path": "/nodes/1/bindings", "value": [' . $bindings( $count ) . ']}]' ) );

		// Host, length, setup and adapter are there as well.
		$this->assertSame( array( array(), array( 'limit_exceeded' ) ), array( $plan( 96 ), $plan( 97 ) ) );
	}

	/**
	 * A kind of node that the engine does not know is asked, bills and is described like the others.
	 */
	public function test_a_new_node_type_needs_no_change_of_the_engine(): void {
		$vector = Vectors::get( 'C01' );
		$kinds  = NodeKinds::built_in()->with( new RatingType() );
		$node   = '[{"op": "add", "path": "/nodes/-", "value": {"id": "stars", "kind": "rating", "label": "Stars", "required": true, "bindings": [{"role": "stars", "productId": 604, "units": {"per": "answer", "count": 1}, "price": {"mode": "catalog"}, "fulfillment": "virtual"}]}}]';
		$plan   = static function ( ?string $answer ) use ( $vector, $kinds, $node ) {
			$input = Vectors::copy( $vector->inputs[0] );

			if ( null !== $answer ) {
				$input->answers->stars = $answer;
			}

			$definition = Definition::from_data( Vectors::patch( $vector->documents['cable@7'], json_decode( $node ) ), $kinds );
			return ( new Evaluator( $kinds ) )->evaluate( array( $definition ), Selection::from_data( $input ), Workbench::snapshot( $vector->catalog ), new PriceContext( 'USD', 2 ), new DateTimeImmutable( '2026-12-24' ) );
		};

		$this->assertSame( array( 'required stars' ), Workbench::codes( $plan( null ) ) );
		$this->assertSame( array( 'out_of_range stars' ), Workbench::codes( $plan( '6' ) ) );
		$this->assertSame( array( 3, 1200 ), array( $plan( '3' )->line( 'stars' )?->units, $plan( '3' )->line( 'stars' )?->amount ) );
		$this->assertSame( array( 'best' => 5 ), self::controls( $plan( '3' )->controls )['stars']->details );
	}

	/**
	 * @param list<ControlView> $controls
	 * @return array<string, ControlView>
	 */
	private static function controls( array $controls ): array {
		return array_column( $controls, null, 'path' );
	}
}
